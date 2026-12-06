<?php

namespace Plateam\Partner;

use Bitrix\Main\Error;
use Bitrix\Main\Event;
use Bitrix\Main\EventResult;
use Bitrix\Main\Loader;

class EventHandlers
{
    /** @var bool */
    private static $orderSaveBusy = false;
    /** @var bool */
    private static $coverBusy = false;
    /** @var bool */
    private static $cancelBusy = false;
    /** @var bool */
    private static $saveAborted = false;

    /**
     * Сертификаты резервируются до записи заказа.
     * Без выбранных сертификатов заказ не меняется: один денежный платёж.
     */
    public static function onOrderBeforeSaved(Event $event): void
    {
        if (!Loader::includeModule('sale') || !Config::isConfigured()) {
            return;
        }
        /** @var \Bitrix\Sale\Order|null $order */
        $order = $event->getParameter('ENTITY');
        if (!$order instanceof \Bitrix\Sale\Order || $order->isPaid() || $order->isCanceled()) {
            return;
        }
        if (self::$saveAborted) {
            $message = SessionBridge::peekOrderError();
            if ($message === '') {
                $message = 'Не удалось зарезервировать сертификаты PLATEAM.';
            }
            self::abortOrderSave($event, $message);
            return;
        }
        SessionBridge::pullOrderError();

        $props = SessionBridge::readOrderProps($order);
        $holdId = SessionBridge::resolvedHoldId($props);
        if ($holdId !== '') {
            self::keepHeldSplit($order, $props);
            return;
        }

        $checkout = SessionBridge::peekCheckout();
        if (!$checkout) {
            return;
        }

        $amounts = OrderDiscount::normalizeAmounts(
            SessionBridge::rubToKop($order->getPrice()),
            (int) ($checkout['sesKop'] ?? 0),
            (int) ($checkout['uesKop'] ?? 0)
        );
        if ($amounts['certKop'] <= 0) {
            self::rememberIdentity($order, $checkout);
            return;
        }

        $apiOrderId = SessionBridge::orderIdForApi($order);
        if ($apiOrderId === '') {
            // Номер появляется только после insert. Суммы пишем сейчас, холд и платежи — в OnSaleOrderSaved.
            self::applyCheckoutToOrder($order, $checkout, $amounts, null, false);
            return;
        }

        $error = self::reserveCertificates($order, $checkout, $amounts, $apiOrderId);
        if ($error !== '') {
            self::abortOrderSave($event, $error);
        }
    }

    public static function onOrderSaved(Event $event): void
    {
        if (self::$orderSaveBusy || !Loader::includeModule('sale') || !Config::isConfigured()) {
            return;
        }
        /** @var \Bitrix\Sale\Order|null $order */
        $order = $event->getParameter('ENTITY');
        if (!$order instanceof \Bitrix\Sale\Order) {
            return;
        }

        self::$orderSaveBusy = true;
        try {
            $checkout = SessionBridge::peekCheckout();
            $isNew = (bool) $event->getParameter('IS_NEW');
            self::completeDeferredHold($order, $checkout);
            if ($isNew) {
                SessionBridge::clearCheckout();
                SessionBridge::flagResetPickCookie();
            }
            self::markHeldCertificatePaid($order);
            self::coverCertificateRemainder($order);
            self::maybeAutoPayZeroCash($order);
        } finally {
            self::$orderSaveBusy = false;
        }
    }

    public static function onPaymentSaved(Event $event): void
    {
        if (self::$coverBusy || !Loader::includeModule('sale') || !Config::isConfigured()) {
            return;
        }
        $payment = $event->getParameter('ENTITY');
        if (!$payment instanceof \Bitrix\Sale\Payment || !$payment->isPaid() || $payment->isInner()) {
            return;
        }
        if (OrderDiscount::isCertificateXmlId((string) $payment->getField('XML_ID'))) {
            return;
        }
        $collection = $payment->getCollection();
        if (!$collection) {
            return;
        }
        $order = $collection->getOrder();
        if ($order instanceof \Bitrix\Sale\Order) {
            self::coverCertificateRemainder($order);
        }
    }

    /** Полное покрытие сертификатами — без реквизитов, сразу paid в Bitrix. */
    private static function maybeAutoPayZeroCash(\Bitrix\Sale\Order $order): void
    {
        if ($order->isPaid() || $order->isCanceled()) {
            return;
        }

        $props = SessionBridge::readOrderProps($order);
        $cashKop = isset($props['cashKop']) && $props['cashKop'] !== ''
            ? (int) $props['cashKop']
            : max(0, SessionBridge::rubToKop($order->getPrice()) - (int) ($props['sesKop'] ?? 0) - (int) ($props['uesKop'] ?? 0));
        if ($cashKop > 0) {
            return;
        }

        $certKop = (int) ($props['sesKop'] ?? 0) + (int) ($props['uesKop'] ?? 0);
        if ($certKop <= 0) {
            return;
        }

        $paymentCollection = $order->getPaymentCollection();
        $changed = false;
        foreach ($paymentCollection as $payment) {
            if ($payment->isInner()) {
                continue;
            }
            if (!$payment->isPaid()) {
                $payment->setPaid('Y');
                $changed = true;
            }
        }
        if (!$changed && $order->isPaid()) {
            return;
        }
        self::persistOrderParts($order);
    }

    public static function onOrderPaid(Event $event): void
    {
        if (!Loader::includeModule('sale') || !Config::isConfigured()) {
            return;
        }
        /** @var \Bitrix\Sale\Order|null $order */
        $order = $event->getParameter('ENTITY');
        if (!$order instanceof \Bitrix\Sale\Order || !$order->isPaid()) {
            return;
        }

        $props = SessionBridge::readOrderProps($order);
        if (($props['paidSent'] ?? '') === 'Y') {
            return;
        }

        self::scheduleSync((int) $order->getId());
    }

    public static function scheduleSync(int $orderId): void
    {
        if ($orderId <= 0) {
            return;
        }
        register_shutdown_function(static function () use ($orderId): void {
            if (function_exists('fastcgi_finish_request')) {
                @fastcgi_finish_request();
            }
            self::syncOrderPaid($orderId);
        });
    }

    /**
     * Денежная часть закрыта. Сертификатный платёж создаётся при оформлении,
     * здесь только доводим уже существующий и синхронизируем полную оплату.
     */
    public static function coverCertificateRemainder(\Bitrix\Sale\Order $order): void
    {
        if (self::$coverBusy || $order->isPaid() || $order->isCanceled()) {
            return;
        }

        $props = SessionBridge::readOrderProps($order);
        $certKop = (int) ($props['sesKop'] ?? 0) + (int) ($props['uesKop'] ?? 0);
        if ($certKop <= 0) {
            return;
        }

        $collection = $order->getPaymentCollection();
        $cashPaid = false;
        $unpaidCerts = [];
        $paidSum = 0.0;
        foreach ($collection as $payment) {
            if ($payment->isPaid()) {
                $paidSum += (float) $payment->getSum();
            }
            if ($payment->isInner()) {
                continue;
            }
            if (OrderDiscount::isCertificateXmlId((string) $payment->getField('XML_ID'))) {
                if (!$payment->isPaid()) {
                    $unpaidCerts[] = $payment;
                }
                continue;
            }
            if ($payment->isPaid()) {
                $cashPaid = true;
            }
        }
        if (!$cashPaid) {
            return;
        }

        $remain = round((float) $order->getPrice() - $paidSum, 2);
        if ($remain <= 0.009) {
            self::scheduleSync((int) $order->getId());
            return;
        }
        if ($unpaidCerts === []) {
            return;
        }

        self::$coverBusy = true;
        try {
            foreach ($unpaidCerts as $certPayment) {
                $certPayment->setPaid('Y');
            }
            $order->save();
        } finally {
            self::$coverBusy = false;
        }
    }

    public static function onOrderCanceled(Event $event): void
    {
        if (self::$cancelBusy || !Loader::includeModule('sale') || !Config::isConfigured()) {
            return;
        }
        /** @var \Bitrix\Sale\Order|null $order */
        $order = $event->getParameter('ENTITY');
        if (!$order instanceof \Bitrix\Sale\Order || !$order->isCanceled()) {
            return;
        }

        $props = SessionBridge::readOrderProps($order);
        if (($props['cancelSent'] ?? '') === 'Y') {
            return;
        }

        $holdId = SessionBridge::resolvedHoldId($props);
        $certKop = (int) ($props['sesKop'] ?? 0) + (int) ($props['uesKop'] ?? 0);
        $paidSent = (string) ($props['paidSent'] ?? '');
        if ($holdId === '' && $certKop <= 0 && $paidSent !== 'Y') {
            return;
        }

        $orderId = SessionBridge::orderIdForApi($order);
        if ($orderId === '') {
            return;
        }

        self::$cancelBusy = true;
        try {
            $sync = (new OrderSync())->markCancelled(['orderId' => $orderId]);
            $ok = !empty($sync['ok']);
            $err = $ok ? '' : self::formatApiError($sync);

            if ($paidSent !== 'Y' && $holdId !== '') {
                $release = (new HoldService())->releaseHold($holdId);
                if (empty($release['ok'])) {
                    $ok = false;
                    $releaseErr = self::formatApiError($release);
                    $err = $err !== '' ? $err : $releaseErr;
                }
            }

            OrderPropertyInstaller::install();
            SessionBridge::writeOrderProp(
                $order,
                SessionBridge::PROP_CODES['cancelSent'],
                $ok ? 'Y' : ('E:' . substr($err !== '' ? $err : 'cancel_failed', 0, 40))
            );
            $order->save();
        } finally {
            self::$cancelBusy = false;
        }
    }

    /**
     * Текст ошибки холда попадает в ответ оформления.
     * sale.order.ajax на этом ядре зовёт обработчик через ExecuteModuleEventEx
     * и передаёт массивы, не Bitrix\Main\Event:
     * JsData — (&$jsData, &$arParams), ResultPrepared — (&$arResult, &$arUserResult, &$arParams).
     *
     * @param mixed $result
     * @param mixed $second
     */
    public static function onOrderComponentResult(&$result = null, &$second = null): void
    {
        if ($second === null && $result === null) {
            return;
        }
        if ($result instanceof Event) {
            $params = $result->getParameters();
            $message = SessionBridge::peekOrderError();
            if ($message === '') {
                return;
            }
            if (isset($params['RESULT']) && is_array($params['RESULT'])) {
                self::appendOrderError($params['RESULT'], $message);
            }
            if (isset($params['JS_DATA']) && is_array($params['JS_DATA'])) {
                self::appendOrderError($params['JS_DATA'], $message);
            }
            SessionBridge::pullOrderError();
            return;
        }
        if (!is_array($result)) {
            return;
        }

        $message = SessionBridge::peekOrderError();
        if ($message === '') {
            return;
        }

        self::appendOrderError($result, $message);
        SessionBridge::pullOrderError();
    }

    public static function syncOrderPaid(int $orderId): void
    {
        if (self::$orderSaveBusy || !Loader::includeModule('sale') || !Config::isConfigured()) {
            return;
        }

        self::$orderSaveBusy = true;
        try {
            $order = \Bitrix\Sale\Order::load($orderId);
            if (!$order instanceof \Bitrix\Sale\Order || !$order->isPaid()) {
                return;
            }

            self::ensureCheckoutOnOrder($order);

            $props = SessionBridge::readOrderProps($order);
            if (($props['paidSent'] ?? '') === 'Y') {
                return;
            }

            $visitorId = trim((string) ($props['visitorId'] ?? ''));
            $userId = trim((string) ($props['userId'] ?? ''));
            if ($visitorId === '' && $userId === '') {
                SessionBridge::writeOrderProp($order, SessionBridge::PROP_CODES['paidSent'], 'E:identity');
                $order->save();
                return;
            }

            self::ensureHold($order, $props);
            $props = SessionBridge::readOrderProps($order);

            $apiOrderId = SessionBridge::orderIdForApi($order);
            $sesKop = (int) ($props['sesKop'] ?? 0);
            $uesKop = (int) ($props['uesKop'] ?? 0);
            $certTotal = $sesKop + $uesKop;
            $orderTotalKop = SessionBridge::rubToKop($order->getPrice());
            $cashKop = max(0, $orderTotalKop - $certTotal);
            if (isset($props['cashKop']) && $props['cashKop'] !== '') {
                $cashKop = (int) $props['cashKop'];
            }

            $holdId = SessionBridge::resolvedHoldId($props);
            if ($certTotal > 0 && $holdId === '') {
                $holdDiag = trim((string) ($props['holdId'] ?? ''));
                $err = $holdDiag !== '' && self::startsWith($holdDiag, 'E:')
                    ? substr($holdDiag, 2)
                    : 'no_hold';
                SessionBridge::writeOrderProp($order, SessionBridge::PROP_CODES['paidSent'], 'E:' . substr($err, 0, 40));
                $order->save();
                return;
            }

            $result = (new OrderSync())->markPaid([
                'orderId' => $apiOrderId,
                'visitorId' => $visitorId !== '' ? $visitorId : null,
                'userId' => $userId !== '' ? $userId : null,
                'cashKop' => $cashKop,
                'holdId' => $holdId !== '' ? $holdId : null,
            ]);

            if ($result['ok']) {
                // Ensure PLATEAM_ISSUED prop exists (idempotent) for finish modal.
                OrderPropertyInstaller::install();
                SessionBridge::writeOrderProp($order, SessionBridge::PROP_CODES['paidSent'], 'Y');
                SessionBridge::writeOrderProp($order, SessionBridge::PROP_CODES['cashKop'], (string) $cashKop);
                $issuedJson = self::extractIssuedJson($result);
                if ($issuedJson !== '') {
                    SessionBridge::writeOrderProp($order, SessionBridge::PROP_CODES['issued'], $issuedJson);
                }
                $order->save();
                return;
            }

            $err = self::formatApiError($result);
            SessionBridge::writeOrderProp($order, SessionBridge::PROP_CODES['paidSent'], 'E:' . substr($err, 0, 40));
            $order->save();
        } finally {
            self::$orderSaveBusy = false;
        }
    }

    /** @param array<string, mixed> $result */
    private static function startsWith(string $haystack, string $prefix): bool
    {
        if ($prefix === '') {
            return true;
        }
        return strncmp($haystack, $prefix, strlen($prefix)) === 0;
    }

    private static function formatApiError(array $result): string
    {
        if (!empty($result['error']) && is_string($result['error'])) {
            return $result['error'];
        }
        if (is_array($result['body'] ?? null) && !empty($result['body']['error'])) {
            return (string) $result['body']['error'];
        }
        $status = (int) ($result['status'] ?? 0);
        return $status > 0 ? 'http_' . $status : 'api_error';
    }

    /**
     * Persist issued SES/UES from orders/paid for the Bitrix finish modal.
     * @param array<string, mixed> $result
     */
    private static function extractIssuedJson(array $result): string
    {
        $body = is_array($result['body'] ?? null) ? $result['body'] : [];
        $issued = $body['issued'] ?? null;
        if (!is_array($issued)) {
            return '';
        }
        $payload = [
            'sesKop' => (int) ($issued['sesKop'] ?? 0),
            'uesKop' => (int) ($issued['uesKop'] ?? 0),
        ];
        $json = json_encode($payload, JSON_UNESCAPED_UNICODE);
        return is_string($json) ? $json : '';
    }

    private static function ensureCheckoutOnOrder(\Bitrix\Sale\Order $order): void
    {
        $checkout = SessionBridge::peekCheckout();
        $props = SessionBridge::readOrderProps($order);
        $needVisitor = trim((string) ($props['visitorId'] ?? '')) === '';
        $needCert = ((int) ($props['sesKop'] ?? 0) + (int) ($props['uesKop'] ?? 0)) <= 0
            && $checkout
            && ((int) ($checkout['sesKop'] ?? 0) + (int) ($checkout['uesKop'] ?? 0)) > 0;
        $needToken = trim((string) ($props['checkoutToken'] ?? '')) === ''
            && $checkout
            && trim((string) ($checkout['checkoutToken'] ?? '')) !== '';
        if (!$checkout || (!$needVisitor && !$needCert && !$needToken)) {
            return;
        }

        self::applyCheckoutToOrder($order, $checkout, null, null, false);
        $order->save();
    }

    /** @param array<string, string> $props */
    private static function ensureHold(\Bitrix\Sale\Order $order, array $props): void
    {
        $sesKop = (int) ($props['sesKop'] ?? 0);
        $uesKop = (int) ($props['uesKop'] ?? 0);
        $holdId = SessionBridge::resolvedHoldId($props);
        $visitorId = trim((string) ($props['visitorId'] ?? ''));
        if (($sesKop + $uesKop) <= 0 || $holdId !== '' || $visitorId === '') {
            return;
        }

        $checkoutToken = trim((string) ($props['checkoutToken'] ?? ''));
        if ($checkoutToken === '') {
            $checkout = SessionBridge::peekCheckout();
            $checkoutToken = trim((string) ($checkout['checkoutToken'] ?? ''));
        }
        if ($checkoutToken === '') {
            SessionBridge::writeOrderProp(
                $order,
                SessionBridge::PROP_CODES['holdId'],
                'E:missing_checkout_token'
            );
            $order->save();
            return;
        }

        $orderId = SessionBridge::orderIdForApi($order);
        if ($orderId === '') {
            return;
        }
        $hold = (new HoldService())->createHold([
            'orderId' => $orderId,
            'visitorId' => $visitorId,
            'userId' => trim((string) ($props['userId'] ?? '')) ?: null,
            'sesKop' => $sesKop,
            'uesKop' => $uesKop,
            'checkoutToken' => $checkoutToken,
        ]);

        if ($hold['ok'] && is_array($hold['body']) && !empty($hold['body']['holdId'])) {
            SessionBridge::writeOrderProp($order, SessionBridge::PROP_CODES['holdId'], (string) $hold['body']['holdId']);
            $order->save();
            return;
        }

        $err = self::formatApiError($hold);
        SessionBridge::writeOrderProp(
            $order,
            SessionBridge::PROP_CODES['holdId'],
            'E:' . substr($err, 0, 40)
        );
        $order->save();
    }

    /**
     * @param array{sesKop:int,uesKop:int,certKop:int,cashKop:int}|null $amounts
     */
    private static function applyCheckoutToOrder(
        \Bitrix\Sale\Order $order,
        array $checkout,
        ?array $amounts = null,
        ?string $holdId = null,
        bool $splitPayments = true
    ): bool {
        OrderPropertyInstaller::install();

        $visitorId = trim((string) ($checkout['visitorId'] ?? ''));
        $userId = trim((string) ($checkout['userId'] ?? ''));
        $checkoutToken = trim((string) ($checkout['checkoutToken'] ?? ''));
        if ($amounts === null) {
            $amounts = OrderDiscount::normalizeAmounts(
                SessionBridge::rubToKop($order->getPrice()),
                (int) ($checkout['sesKop'] ?? 0),
                (int) ($checkout['uesKop'] ?? 0)
            );
        }

        if ($visitorId !== '') {
            SessionBridge::writeOrderProp($order, SessionBridge::PROP_CODES['visitorId'], $visitorId);
        }
        if ($userId !== '') {
            SessionBridge::writeOrderProp($order, SessionBridge::PROP_CODES['userId'], $userId);
        }
        if ($checkoutToken !== '') {
            SessionBridge::writeOrderProp($order, SessionBridge::PROP_CODES['checkoutToken'], $checkoutToken);
        }
        if ($holdId !== null && $holdId !== '') {
            SessionBridge::writeOrderProp($order, SessionBridge::PROP_CODES['holdId'], $holdId);
        }
        SessionBridge::writeOrderProp($order, SessionBridge::PROP_CODES['sesKop'], (string) $amounts['sesKop']);
        SessionBridge::writeOrderProp($order, SessionBridge::PROP_CODES['uesKop'], (string) $amounts['uesKop']);
        SessionBridge::writeOrderProp($order, SessionBridge::PROP_CODES['cashKop'], (string) $amounts['cashKop']);

        if (!$splitPayments || $amounts['certKop'] <= 0) {
            return true;
        }

        return OrderDiscount::apply(
            $order,
            (int) $amounts['sesKop'],
            (int) $amounts['uesKop'],
            (int) $amounts['cashKop']
        );
    }

    /** @param array<string, mixed> $checkout */
    private static function rememberIdentity(\Bitrix\Sale\Order $order, array $checkout): void
    {
        OrderPropertyInstaller::install();
        $visitorId = trim((string) ($checkout['visitorId'] ?? ''));
        $userId = trim((string) ($checkout['userId'] ?? ''));
        $checkoutToken = trim((string) ($checkout['checkoutToken'] ?? ''));
        if ($visitorId !== '') {
            SessionBridge::writeOrderProp($order, SessionBridge::PROP_CODES['visitorId'], $visitorId);
        }
        if ($userId !== '') {
            SessionBridge::writeOrderProp($order, SessionBridge::PROP_CODES['userId'], $userId);
        }
        if ($checkoutToken !== '') {
            SessionBridge::writeOrderProp($order, SessionBridge::PROP_CODES['checkoutToken'], $checkoutToken);
        }
    }

    /**
     * Холд и два оплаченных платежа, если в BeforeSaved номера заказа ещё не было.
     *
     * @param array<string, mixed>|null $checkout
     */
    private static function completeDeferredHold(\Bitrix\Sale\Order $order, ?array $checkout): void
    {
        if ($order->isPaid() || $order->isCanceled()) {
            return;
        }
        $props = SessionBridge::readOrderProps($order);
        if (SessionBridge::resolvedHoldId($props) !== '') {
            return;
        }
        $rawHold = trim((string) ($props['holdId'] ?? ''));
        if ($rawHold !== '' && strncmp($rawHold, 'E:', 2) === 0 && $rawHold !== 'E:no_order_number') {
            return;
        }

        $sesKop = (int) ($props['sesKop'] ?? 0);
        $uesKop = (int) ($props['uesKop'] ?? 0);
        $cashKop = (int) ($props['cashKop'] ?? 0);
        if ($sesKop + $uesKop <= 0) {
            if (!is_array($checkout)) {
                return;
            }
            $normalized = OrderDiscount::normalizeAmounts(
                SessionBridge::rubToKop($order->getPrice()),
                (int) ($checkout['sesKop'] ?? 0),
                (int) ($checkout['uesKop'] ?? 0)
            );
            if ($normalized['certKop'] <= 0) {
                return;
            }
            $sesKop = $normalized['sesKop'];
            $uesKop = $normalized['uesKop'];
            $cashKop = $normalized['cashKop'];
        }
        $amounts = [
            'sesKop' => $sesKop,
            'uesKop' => $uesKop,
            'certKop' => $sesKop + $uesKop,
            'cashKop' => $cashKop,
        ];
        if (!is_array($checkout)) {
            $checkout = [
                'visitorId' => (string) ($props['visitorId'] ?? ''),
                'userId' => (string) ($props['userId'] ?? ''),
                'checkoutToken' => (string) ($props['checkoutToken'] ?? ''),
                'sesKop' => $sesKop,
                'uesKop' => $uesKop,
            ];
        }

        $apiOrderId = SessionBridge::orderIdForApi($order);
        if ($apiOrderId === '') {
            SessionBridge::writeOrderProp($order, SessionBridge::PROP_CODES['holdId'], 'E:no_order_number');
            self::persistOrderParts($order);
            return;
        }

        $error = self::reserveCertificates($order, $checkout, $amounts, $apiOrderId);
        if ($error !== '') {
            SessionBridge::writeOrderProp(
                $order,
                SessionBridge::PROP_CODES['holdId'],
                'E:' . substr($error, 0, 80)
            );
            SessionBridge::setOrderError($error);
            self::persistOrderParts($order);
            return;
        }
        self::persistOrderParts($order);
    }

    /**
     * Order::save() внутри OnSaleOrderSaved не записывает изменения: сохранение уже идёт.
     * Платежи и свойства пишем отдельно.
     */
    private static function persistOrderParts(\Bitrix\Sale\Order $order): void
    {
        try {
            $props = $order->getPropertyCollection();
            if ($props && method_exists($props, 'save')) {
                $props->save();
            }
        } catch (\Throwable $e) {
        }
        try {
            $payments = $order->getPaymentCollection();
            if ($payments && method_exists($payments, 'save')) {
                $payments->save();
            }
        } catch (\Throwable $e) {
        }
        self::refreshOrderPaidSum($order);
    }

    /**
     * Оплаченные сертификаты пишутся в платежи уже после сохранения заказа.
     * SUM_PAID в шапке заказа из-за этого остаётся 0, хотя оплаты стоят «Оплачено».
     */
    private static function refreshOrderPaidSum(\Bitrix\Sale\Order $order): void
    {
        $id = (int) $order->getId();
        if ($id <= 0) {
            return;
        }
        $collection = $order->getPaymentCollection();
        $paid = method_exists($collection, 'getPaidSum') ? (float) $collection->getPaidSum() : 0.0;
        $price = (float) $order->getPrice();
        if (class_exists(\Bitrix\Sale\PriceMaths::class)) {
            $paid = \Bitrix\Sale\PriceMaths::roundPrecision($paid);
            $price = \Bitrix\Sale\PriceMaths::roundPrecision($price);
        } else {
            $paid = round($paid, 2);
            $price = round($price, 2);
        }
        if ($paid > $price) {
            $paid = $price;
        }
        $payed = ($price > 0 && $paid >= $price) ? 'Y' : 'N';
        if ((string) $order->getField('PAYED') === 'Y') {
            $payed = 'Y';
        }
        try {
            $order->setFieldNoDemand('SUM_PAID', $paid);
            $order->setFieldNoDemand('PAYED', $payed);
            \Bitrix\Sale\Internals\OrderTable::update($id, [
                'SUM_PAID' => $paid,
                'PAYED' => $payed,
            ]);
        } catch (\Throwable $e) {
        }
    }

    /** Оплаченный сертификатный платёж сохраняется вместе с заказом, повторно не создаётся. */
    private static function markHeldCertificatePaid(\Bitrix\Sale\Order $order): void
    {
        if ($order->isPaid() || $order->isCanceled()) {
            return;
        }
        $props = SessionBridge::readOrderProps($order);
        if (SessionBridge::resolvedHoldId($props) === '') {
            return;
        }
        $sesKop = (int) ($props['sesKop'] ?? 0);
        $uesKop = (int) ($props['uesKop'] ?? 0);
        if ($sesKop + $uesKop <= 0) {
            return;
        }
        OrderDiscount::apply($order, $sesKop, $uesKop, (int) ($props['cashKop'] ?? 0));
        self::persistOrderParts($order);
    }

    /** @param array<string, string> $props */
    private static function keepHeldSplit(\Bitrix\Sale\Order $order, array $props): void
    {
        $stored = (int) ($props['sesKop'] ?? 0) + (int) ($props['uesKop'] ?? 0) + (int) ($props['cashKop'] ?? 0);
        $orderTotalKop = SessionBridge::rubToKop($order->getPrice());
        $paidSent = (string) ($props['paidSent'] ?? '');
        if ($stored > 0 && $orderTotalKop !== $stored) {
            if ($paidSent === '' || $paidSent === 'E:price_changed') {
                SessionBridge::writeOrderProp($order, SessionBridge::PROP_CODES['paidSent'], 'E:price_changed');
            }
            return;
        }
        if ($paidSent === 'E:price_changed') {
            SessionBridge::writeOrderProp($order, SessionBridge::PROP_CODES['paidSent'], '');
        }
        OrderDiscount::apply(
            $order,
            (int) ($props['sesKop'] ?? 0),
            (int) ($props['uesKop'] ?? 0),
            (int) ($props['cashKop'] ?? 0)
        );
    }

    /**
     * @param array<string, mixed> $checkout
     * @param array{sesKop:int,uesKop:int,certKop:int,cashKop:int} $amounts
     */
    private static function reserveCertificates(
        \Bitrix\Sale\Order $order,
        array $checkout,
        array $amounts,
        string $apiOrderId
    ): string {
        $visitorId = trim((string) ($checkout['visitorId'] ?? ''));
        $checkoutToken = trim((string) ($checkout['checkoutToken'] ?? ''));
        if ($visitorId === '' || $checkoutToken === '') {
            return 'Не удалось применить сертификаты PLATEAM. Обновите страницу и оформите заказ ещё раз.';
        }

        $hold = (new HoldService())->createHold([
            'orderId' => $apiOrderId,
            'visitorId' => $visitorId,
            'userId' => trim((string) ($checkout['userId'] ?? '')) ?: null,
            'sesKop' => $amounts['sesKop'],
            'uesKop' => $amounts['uesKop'],
            'checkoutToken' => $checkoutToken,
        ]);
        $holdId = ($hold['ok'] && is_array($hold['body']) && !empty($hold['body']['holdId']))
            ? (string) $hold['body']['holdId']
            : '';
        if ($holdId === '') {
            return self::holdFailureMessage($hold);
        }

        try {
            $applied = self::applyCheckoutToOrder($order, $checkout, $amounts, $holdId, true);
        } catch (\Throwable $e) {
            $applied = false;
        }
        if ($applied) {
            return '';
        }

        (new HoldService())->releaseHold($holdId);
        return 'Не удалось провести оплату сертификатами PLATEAM: на сайте не настроена платёжная система.';
    }

    /** @param array<string, mixed> $result */
    private static function holdFailureMessage(array $result): string
    {
        $detail = self::formatApiError($result);
        $message = 'Не удалось зарезервировать сертификаты PLATEAM. Попробуйте ещё раз или оформите заказ без сертификатов.';
        if ($detail !== '' && preg_match('/^[A-Za-z0-9_.:-]{1,40}$/', $detail)) {
            $message .= ' (' . $detail . ')';
        }
        return $message;
    }

    private static function abortOrderSave(Event $event, string $message): void
    {
        self::$saveAborted = true;
        SessionBridge::setOrderError($message);
        $error = class_exists(\Bitrix\Sale\ResultError::class)
            ? new \Bitrix\Sale\ResultError($message, 'PLATEAM_HOLD')
            : new Error($message, 'PLATEAM_HOLD');
        $event->addResult(new EventResult(EventResult::ERROR, $error, 'plateam.partner'));
    }

    /** @param array<string, mixed> $data */
    private static function appendOrderError(array &$data, string $message): void
    {
        self::pushErrorMessage($data, $message);
        if (isset($data['JS_DATA']) && is_array($data['JS_DATA'])) {
            self::pushErrorMessage($data['JS_DATA'], $message);
        }
        if (isset($data['order']) && is_array($data['order'])) {
            self::pushErrorMessage($data['order'], $message);
        }
    }

    /** @param array<string, mixed> $data */
    private static function pushErrorMessage(array &$data, string $message): void
    {
        if (!isset($data['ERROR']) || !is_array($data['ERROR'])) {
            $data['ERROR'] = [];
        }
        if (self::errorListHas($data['ERROR'], $message)) {
            return;
        }
        if (array_key_exists('MAIN', $data['ERROR']) && is_array($data['ERROR']['MAIN'])) {
            $data['ERROR']['MAIN'][] = $message;
            return;
        }
        $data['ERROR'][] = $message;
    }

    /** @param array<mixed> $list */
    private static function errorListHas(array $list, string $message): bool
    {
        foreach ($list as $item) {
            if ($item === $message) {
                return true;
            }
            if (is_array($item) && in_array($message, $item, true)) {
                return true;
            }
        }
        return false;
    }
}
