<?php
/**
 * Copyright © Dazoot Software S.R.L. All rights reserved.
 *
 * @author Newsman by Dazoot <support@newsman.com>
 * @copyright Copyright © Dazoot Software S.R.L. All rights reserved.
 * @license https://opensource.org/licenses/AFL-3.0 Academic Free License version 3.0
 *
 * @website https://www.newsman.ro/
 */

namespace PrestaShop\Module\Newsmanv8\Export\Retriever;

use PrestaShop\Module\Newsmanv8\Config;
use PrestaShop\Module\Newsmanv8\Export\Order\StatusMapper;
use PrestaShop\Module\Newsmanv8\Logger;
use PrestaShop\Module\Newsmanv8\Service\Context\Remarketing\SaveOrders as SaveOrdersContext;
use PrestaShop\Module\Newsmanv8\Service\Remarketing\SaveOrders;
use PrestaShop\PrestaShop\Core\Domain\Shop\ValueObject\ShopConstraint;

if (!defined('_PS_VERSION_')) {
    exit;
}

class SendOrders extends BaseOrders implements RetrieverInterface
{
    public const DEFAULT_PAGE_SIZE = 200;

    /**
     * Orders sent to NewsMAN in one remarketing.saveOrders call
     */
    public const BATCH_SIZE = 1000;

    /**
     * Orders read from the database at a time (the orders of a call are read in pages, to keep memory low)
     */
    public const READ_PAGE_SIZE = 200;

    /**
     * Calls to remarketing.saveOrders allowed in RATE_LIMIT_SECONDS, for each NewsMAN account.
     * NewsMAN allows 30 calls a minute to remarketing.saveOrders and remarketing.saveOrdersFromXML together.
     */
    public const RATE_LIMIT_CALLS = 20;

    /**
     * Window of the rate limit, in seconds
     */
    public const RATE_LIMIT_SECONDS = 60;

    /**
     * Error code of NewsMAN when a call is refused for its rate limit
     */
    public const RATE_LIMIT_API_ERROR_CODE = 15;

    /**
     * Calls of one batch refused for the rate limit before the export stops
     */
    public const RATE_LIMIT_MAX_ATTEMPTS = 3;

    protected StatusMapper $statusMapper;
    protected SaveOrders $saveOrdersService;

    public function __construct(Config $config, Logger $logger, StatusMapper $statusMapper, SaveOrders $saveOrdersService)
    {
        parent::__construct($config, $logger);
        $this->statusMapper = $statusMapper;
        $this->saveOrdersService = $saveOrdersService;
    }

    /**
     * @param array<string, mixed> $data
     *
     * @return array<mixed>
     */
    /**
     * @param array<int> $shopIds
     */
    public function process(array $data = [], array $shopIds = []): array
    {
        $data['default_page_size'] = self::DEFAULT_PAGE_SIZE;
        $parameters = $this->processListParameters($data, $shopIds);

        $this->logger->info(sprintf('Send orders, shop IDs [%s]', implode(',', $shopIds) ?: 'default'));

        $shopConstraint = Config::shopConstraint($shopIds[0] ?? null);
        $start = isset($parameters['start']) ? (int) $parameters['start'] : 0;
        $limit = isset($parameters['limit']) ? (int) $parameters['limit'] : self::DEFAULT_PAGE_SIZE;
        $end = $start + max(1, $limit);
        $pageSize = $this->getReadPageSize();
        $batchSize = $this->getBatchSize();

        $pending = [];
        $countRead = 0;
        $countOrders = 0;
        $count = 0;
        $stopped = false;
        $apiResults = [];
        $offset = $start;

        // The orders are read a page at a time and sent in batches of $batchSize orders per call.
        while ($offset < $end && !$stopped) {
            $pageParameters = $parameters;
            $pageParameters['start'] = $offset;
            $pageParameters['limit'] = min($pageSize, $end - $offset);
            $orders = $this->getOrders($pageParameters, $shopIds);
            $orders = is_array($orders) ? $orders : [];
            $read = count($orders);
            $countRead += $read;
            $offset += $pageParameters['limit'];

            $allOrderProducts = $this->getOrdersProducts(array_column($orders, 'id_order'));
            foreach ($orders as $order) {
                try {
                    $orderId = $order['id_order'];
                    $orderProducts = isset($allOrderProducts[$orderId]) ? $allOrderProducts[$orderId] : [];
                    $pending[] = $this->processOrder($order, $orderProducts, $shopIds);
                    ++$countOrders;
                } catch (\Exception $e) {
                    $this->logger->logException($e);
                }
            }
            unset($orders, $allOrderProducts);

            $readAll = $read < $pageParameters['limit'] || $offset >= $end;
            $pendingCount = count($pending);
            while ($pendingCount > 0 && ($pendingCount >= $batchSize || $readAll)) {
                $batch = array_splice($pending, 0, $batchSize);
                $pendingCount = count($pending);
                $outcome = $this->sendBatch($batch, $shopConstraint);
                if ('sent' === $outcome['status']) {
                    $apiResults[] = $outcome['result'];
                    $count += count($batch);
                } elseif ('stopped' === $outcome['status']) {
                    $stopped = true;
                    break;
                }
            }

            if ($readAll) {
                break;
            }
        }

        if (0 === $countRead) {
            return [];
        }

        $status = sprintf('Sent to NewsMAN %d orders out of a total of %d.', $count, $countOrders);
        if ($stopped) {
            $status .= ' The rate limit of NewsMAN was reached: the export stopped, call it again later to send the remaining orders.';
        }

        return [
            'status' => $status,
            'results' => $apiResults,
        ];
    }

    /**
     * Send one batch of orders to remarketing.saveOrders, within the NewsMAN rate limit.
     * The export waits for the rate limit: it runs in a request from NewsMAN or from a cron, never in a customer's page.
     *
     * @param array<int, array<string, mixed>> $batch
     *
     * @return array<string, mixed> Key status: sent (with key result), failed or stopped (refused for the rate limit too many times)
     */
    protected function sendBatch(array $batch, ?ShopConstraint $shopConstraint): array
    {
        $attempt = 0;
        while (true) {
            $wait = $this->getRateLimitWait($shopConstraint);
            if ($wait > 0) {
                $this->logger->notice(sprintf('Rate limit of remarketing.saveOrders reached: waiting %d seconds', $wait));
                $this->waitSeconds($wait);
            }
            $this->recordRateLimitCall($shopConstraint);

            try {
                $context = new SaveOrdersContext();
                $context->setListId($this->config->getListId($shopConstraint))
                    ->setOrders($batch);

                return [
                    'status' => 'sent',
                    'result' => $this->saveOrdersService->executeForShop($context, $shopConstraint),
                ];
            } catch (\Exception $e) {
                if (self::RATE_LIMIT_API_ERROR_CODE !== (int) $e->getCode()) {
                    $this->logger->logException($e);

                    return ['status' => 'failed'];
                }

                $this->blockRateLimit($shopConstraint);
                ++$attempt;
                if ($attempt >= self::RATE_LIMIT_MAX_ATTEMPTS) {
                    $this->logger->error(sprintf('remarketing.saveOrders was refused by the rate limit of NewsMAN too many times: %d orders were not sent', count($batch)));

                    return ['status' => 'stopped'];
                }
            }
        }
    }

    /**
     * Seconds to wait before the next call to remarketing.saveOrders
     */
    public function getRateLimitWait(?ShopConstraint $shopConstraint = null): int
    {
        $state = $this->getRateLimitState($shopConstraint);
        $now = time();
        if (!empty($state['blocked_until']) && (int) $state['blocked_until'] > $now) {
            return (int) $state['blocked_until'] - $now;
        }

        $calls = $this->getRecentCalls($state);
        if (count($calls) < self::RATE_LIMIT_CALLS) {
            return 0;
        }
        sort($calls);
        $oldest = $calls[count($calls) - self::RATE_LIMIT_CALLS];

        return max(1, $oldest + self::RATE_LIMIT_SECONDS - $now);
    }

    /**
     * Wait, with time added to the PHP time limit
     */
    protected function waitSeconds(int $seconds): void
    {
        ignore_user_abort(true);
        if (function_exists('set_time_limit')) {
            @set_time_limit($seconds + 300);
        }
        sleep($seconds);
    }

    protected function recordRateLimitCall(?ShopConstraint $shopConstraint): void
    {
        $state = $this->getRateLimitState($shopConstraint);
        $state['calls'] = $this->getRecentCalls($state);
        $state['calls'][] = time();
        $this->saveRateLimitState($state, $shopConstraint);
    }

    /**
     * After a refusal for the rate limit, no call is made for a whole window
     */
    protected function blockRateLimit(?ShopConstraint $shopConstraint): void
    {
        $state = $this->getRateLimitState($shopConstraint);
        $state['blocked_until'] = time() + self::RATE_LIMIT_SECONDS;
        $this->saveRateLimitState($state, $shopConstraint);
    }

    /**
     * Calls of the current window
     *
     * @param array<string, mixed> $state
     *
     * @return array<int, int>
     */
    protected function getRecentCalls(array $state): array
    {
        $since = time() - self::RATE_LIMIT_SECONDS;
        $calls = [];
        if (!empty($state['calls']) && is_array($state['calls'])) {
            foreach ($state['calls'] as $call) {
                if ((int) $call > $since) {
                    $calls[] = (int) $call;
                }
            }
        }

        return $calls;
    }

    /**
     * Rate limit state of the NewsMAN account of the shop, shared by the exports of all shops of that account
     *
     * @return array<string, mixed>
     */
    protected function getRateLimitState(?ShopConstraint $shopConstraint): array
    {
        $file = $this->getRateLimitFile($shopConstraint);
        if (!is_file($file)) {
            return [];
        }
        $state = json_decode((string) @file_get_contents($file), true);

        return is_array($state) ? $state : [];
    }

    /**
     * @param array<string, mixed> $state
     */
    protected function saveRateLimitState(array $state, ?ShopConstraint $shopConstraint): void
    {
        $file = $this->getRateLimitFile($shopConstraint);
        $dir = dirname($file);
        if (!is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }
        @file_put_contents($file, (string) json_encode($state), LOCK_EX);
    }

    /**
     * File of the rate limit state of the NewsMAN account of the shop, in the cache folder
     */
    protected function getRateLimitFile(?ShopConstraint $shopConstraint): string
    {
        return rtrim(_PS_CACHE_DIR_, '/') . '/newsmanv8/save_orders_calls_'
            . substr(md5((string) $this->config->getUserId($shopConstraint)), 0, 12) . '.json';
    }

    /**
     * Orders sent to NewsMAN in one remarketing.saveOrders call
     */
    public function getBatchSize(): int
    {
        return self::BATCH_SIZE;
    }

    /**
     * Orders read from the database at a time
     */
    public function getReadPageSize(): int
    {
        return self::READ_PAGE_SIZE;
    }

    /**
     * @param array<int> $shopIds
     */
    protected function processOrder(array $order, array $products, array $shopIds = []): array
    {
        $productsData = [];
        foreach ($products as $product) {
            $productsData[] = [
                'id' => (string) $product['product_id'],
                'quantity' => (int) $product['product_quantity'],
                'price' => round((float) $product['unit_price_tax_incl'], 2),
                'variation_code' => '',
            ];
        }

        $discount = abs((float) $order['total_discounts_tax_incl']);
        $shippingAmount = (float) $order['total_shipping_tax_incl'];

        $discountCode = '';
        $cartRules = $this->getOrderCartRules((int) $order['id_order']);
        if (!empty($cartRules)) {
            $codes = [];
            foreach ($cartRules as $rule) {
                if (!empty($rule['code'])) {
                    $codes[] = $rule['code'];
                }
            }
            $discountCode = implode(',', $codes);
        }

        $orderStatus = $this->statusMapper->map(
            (int) $order['current_state'],
            $order['order_status_name'] ?? ''
        );

        $details = [
            'order_no' => $order['id_order'],
            'lastname' => $order['lastname'] ?? '',
            'firstname' => $order['firstname'] ?? '',
            'email' => $order['email'] ?? '',
            'phone' => !empty($order['phone']) ? $order['phone'] : ($order['phone_mobile'] ?? ''),
            'status' => $orderStatus,
            'created_at' => $order['date_add'],
            'discount_code' => $discountCode,
            'discount' => round($discount, 2),
            'shipping' => round($shippingAmount, 2),
            'rebates' => 0,
            'fees' => 0,
            'total' => round((float) $order['total_paid_tax_incl'], 2),
            'currency' => $this->getCurrencyIsoById((int) $order['id_currency']),
        ];

        $details['products'] = $productsData;

        return $details;
    }

    /**
     * @param array<int> $orderIds
     *
     * @return array<int, array<array<string, mixed>>>
     */
    protected function getOrdersProducts(array $orderIds): array
    {
        if (empty($orderIds)) {
            return [];
        }

        $sql = 'SELECT * FROM ' . _DB_PREFIX_ . 'order_detail'
            . ' WHERE id_order IN (' . implode(',', array_map('intval', $orderIds)) . ')';

        $rows = \Db::getInstance()->executeS($sql);
        if (!is_array($rows)) {
            return [];
        }

        $orderProducts = [];
        foreach ($rows as $row) {
            $orderProducts[$row['id_order']][] = $row;
        }

        return $orderProducts;
    }

    /**
     * @return array<array<string, mixed>>
     */
    protected function getOrderCartRules(int $orderId): array
    {
        $sql = 'SELECT ocr.*, cr.code FROM ' . _DB_PREFIX_ . 'order_cart_rule ocr'
            . ' LEFT JOIN ' . _DB_PREFIX_ . 'cart_rule cr ON (ocr.id_cart_rule = cr.id_cart_rule)'
            . ' WHERE ocr.id_order = ' . $orderId;

        $rows = \Db::getInstance()->executeS($sql);

        return is_array($rows) ? $rows : [];
    }

    protected function getCurrencyIsoById(int $currencyId): string
    {
        $sql = 'SELECT iso_code FROM ' . _DB_PREFIX_ . 'currency WHERE id_currency = ' . $currencyId;
        $result = \Db::getInstance()->getValue($sql);

        return $result ? (string) $result : '';
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    public function getWhereParametersMapping(): array
    {
        return array_merge(parent::getWhereParametersMapping(), [
            'created_at' => [
                'field' => 'o.date_add',
                'quote' => true,
                'type' => 'string',
            ],
            'modified_at' => [
                'field' => 'o.date_upd',
                'quote' => true,
                'type' => 'string',
            ],
            'order_id' => [
                'field' => 'o.id_order',
                'quote' => false,
                'type' => 'int',
            ],
            'order_ids' => [
                'field' => 'o.id_order',
                'quote' => false,
                'multiple' => true,
                'force_array' => true,
                'type' => 'int',
            ],
        ]);
    }

    /**
     * @return array<string, string>
     */
    public function getAllowedSortFields(): array
    {
        return array_merge(parent::getAllowedSortFields(), [
            'created_at' => 'o.date_add',
            'modified_at' => 'o.date_upd',
            'order_id' => 'o.id_order',
        ]);
    }
}
