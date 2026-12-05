<?php

namespace Plateam\Partner;

class OrderDiscount
{
    public const CERT_PAYMENT_XML_ID = 'PLATEAM_CERT';
    public const SES_PAYMENT_XML_ID = 'PLATEAM_SES';
    public const UES_PAYMENT_XML_ID = 'PLATEAM_UES';

    /** Preferred stub handler from devtools (optional on partner shops). */
    public const PREFERRED_HANDLER = 'plateam_stub';

    public const FALLBACK_PAY_SYSTEM_NAME = 'PLATEAM';

    public static function isCertificateXmlId(string $xmlId): bool
    {
        return $xmlId === self::CERT_PAYMENT_XML_ID
            || $xmlId === self::SES_PAYMENT_XML_ID
            || $xmlId === self::UES_PAYMENT_XML_ID;
    }

    /**
     * Отдельные оплаты собственного и универсального сертификатов и остаток деньгами.
     * Цену заказа и скидку Битрикса не меняем.
     *
     * Собственный списывается первым. Если оба больше цены, универсальный урезается.
     *
     * @return bool false, если сертификатную оплату не удалось создать
     */
    public static function apply(\Bitrix\Sale\Order $order, int $sesKop, int $uesKop, int $cashKop): bool
    {
        return self::splitPayments($order, $sesKop, $uesKop, $cashKop);
    }

    /** @return array{sesKop:int,uesKop:int,certKop:int,cashKop:int} */
    public static function normalizeAmounts(int $orderTotalKop, int $sesKop, int $uesKop): array
    {
        $orderTotalKop = max(0, $orderTotalKop);
        $sesKop = max(0, min($sesKop, $orderTotalKop));
        $left = max(0, $orderTotalKop - $sesKop);
        $uesKop = max(0, min($uesKop, $left));
        $certKop = $sesKop + $uesKop;
        $cashKop = max(0, $orderTotalKop - $certKop);

        return [
            'sesKop' => $sesKop,
            'uesKop' => $uesKop,
            'certKop' => $certKop,
            'cashKop' => $cashKop,
        ];
    }

    /**
     * Платёж покупателя остаётся его платёжной системой, SUM = остаток деньгами.
     * Собственный и универсальный сертификаты — отдельные оплаченные платежи.
     */
    private static function splitPayments(\Bitrix\Sale\Order $order, int $sesKop, int $uesKop, int $cashKop): bool
    {
        if ($sesKop + $uesKop <= 0) {
            return true;
        }

        $priceRub = round((float) $order->getPrice(), 2);
        $parts = self::rubles($priceRub, $sesKop, $uesKop, $cashKop);
        $collection = $order->getPaymentCollection();
        $cashPayment = null;
        $byXml = [];
        foreach ($collection as $payment) {
            if ($payment->isInner()) {
                continue;
            }
            $xmlId = (string) $payment->getField('XML_ID');
            if (self::isCertificateXmlId($xmlId)) {
                $byXml[$xmlId] = $payment;
                continue;
            }
            if ($cashPayment === null) {
                $cashPayment = $payment;
            }
        }

        if ($cashPayment && !$cashPayment->isPaid()) {
            $cashPayment->setField('SUM', $parts['cash']);
            if ($parts['cash'] <= 0) {
                self::closeZeroCashPayment($cashPayment);
            }
        } elseif (!$cashPayment && $parts['cash'] > 0) {
            $paySystem = self::resolvePaySystem((int) $order->getPersonTypeId());
            if ($paySystem['id'] <= 0) {
                return false;
            }
            $created = $collection->createItem();
            $created->setFields([
                'SUM' => $parts['cash'],
                'CURRENCY' => $order->getCurrency(),
                'PAY_SYSTEM_ID' => $paySystem['id'],
                'PAY_SYSTEM_NAME' => $paySystem['name'],
            ]);
        }

        $legacy = $byXml[self::CERT_PAYMENT_XML_ID] ?? null;
        if ($legacy && !$legacy->isPaid() && method_exists($legacy, 'delete')) {
            $legacy->delete();
        }

        $ok = self::upsertCertificatePayment(
            $order,
            $byXml[self::SES_PAYMENT_XML_ID] ?? null,
            self::SES_PAYMENT_XML_ID,
            'PLATEAM собственный сертификат',
            $parts['ses']
        );
        if (!$ok) {
            return false;
        }

        return self::upsertCertificatePayment(
            $order,
            $byXml[self::UES_PAYMENT_XML_ID] ?? null,
            self::UES_PAYMENT_XML_ID,
            'PLATEAM универсальный сертификат',
            $parts['ues']
        );
    }

    /**
     * Суммы в рублях сходятся с ценой заказа.
     * Лишние копейки округления садятся на последнюю ненулевую сертификатную оплату.
     *
     * @return array{ses:float,ues:float,cash:float}
     */
    private static function rubles(float $priceRub, int $sesKop, int $uesKop, int $cashKop): array
    {
        $ses = round(max(0, $sesKop) / 100, 2);
        $ues = round(max(0, $uesKop) / 100, 2);
        $cash = round(max(0, $cashKop) / 100, 2);
        if ($ses > $priceRub) {
            $ses = $priceRub;
        }
        if ($ses + $ues > $priceRub) {
            $ues = round($priceRub - $ses, 2);
        }
        $cash = round($priceRub - $ses - $ues, 2);
        if ($cash < 0) {
            $cash = 0.0;
        }

        return ['ses' => $ses, 'ues' => $ues, 'cash' => $cash];
    }

    /**
     * @param \Bitrix\Sale\Payment|null $payment
     */
    private static function upsertCertificatePayment(
        \Bitrix\Sale\Order $order,
        $payment,
        string $xmlId,
        string $name,
        float $sum
    ): bool {
        if ($sum <= 0) {
            if ($payment && !$payment->isPaid() && method_exists($payment, 'delete')) {
                $payment->delete();
            }
            return true;
        }

        if (!$payment) {
            $paySystemId = self::defaultPaySystemId((int) $order->getPersonTypeId());
            if ($paySystemId <= 0) {
                return false;
            }
            $payment = $order->getPaymentCollection()->createItem();
            $payment->setFields([
                'SUM' => $sum,
                'CURRENCY' => $order->getCurrency(),
                'PAY_SYSTEM_ID' => $paySystemId,
                'PAY_SYSTEM_NAME' => $name,
                'XML_ID' => $xmlId,
            ]);
        } elseif (!$payment->isPaid()) {
            $payment->setField('SUM', $sum);
            $payment->setField('PAY_SYSTEM_NAME', $name);
            if ((string) $payment->getField('XML_ID') === '') {
                $payment->setField('XML_ID', $xmlId);
            }
        }

        if ($payment->isPaid()) {
            return true;
        }
        $paid = $payment->setPaid('Y');
        return !($paid instanceof \Bitrix\Main\Result && !$paid->isSuccess());
    }

    /** Нулевой остаток не должен уводить на эквайринг. */
    private static function closeZeroCashPayment($payment): void
    {
        $paid = $payment->setPaid('Y');
        $failed = $paid instanceof \Bitrix\Main\Result && !$paid->isSuccess();
        if ($failed && method_exists($payment, 'delete')) {
            $payment->delete();
        }
    }

    public static function defaultPaySystemId(int $personTypeId): int
    {
        return self::resolvePaySystem($personTypeId)['id'];
    }

    /**
     * Prefer optional plateam_stub (devtools), otherwise any active pay system.
     * Does not depend on PaySystemInstaller (devtools-only).
     *
     * @return array{id:int,name:string}
     */
    private static function resolvePaySystem(int $personTypeId): array
    {
        $empty = ['id' => 0, 'name' => self::FALLBACK_PAY_SYSTEM_NAME];
        if (!class_exists(\Bitrix\Sale\PaySystem\Manager::class)) {
            return $empty;
        }

        $handler = self::PREFERRED_HANDLER;
        if (class_exists(PaySystemInstaller::class)) {
            $handler = PaySystemInstaller::HANDLER_CODE;
        }

        $row = self::fetchPaySystemRow([
            'ACTIVE' => 'Y',
            'ACTION_FILE' => $handler,
        ], $personTypeId);
        if (!$row) {
            $row = self::fetchPaySystemRow([
                'ACTIVE' => 'Y',
                'ACTION_FILE' => $handler,
            ], 0);
        }
        if (!$row) {
            $row = self::fetchPaySystemRow(['ACTIVE' => 'Y'], $personTypeId);
        }
        if (!$row) {
            $row = self::fetchPaySystemRow(['ACTIVE' => 'Y'], 0);
        }
        if (!$row) {
            return $empty;
        }

        $name = trim((string) ($row['NAME'] ?? ''));
        if ($name === '' && class_exists(PaySystemInstaller::class)) {
            $name = PaySystemInstaller::PAY_SYSTEM_NAME;
        }
        if ($name === '') {
            $name = self::FALLBACK_PAY_SYSTEM_NAME;
        }

        return [
            'id' => (int) $row['ID'],
            'name' => $name,
        ];
    }

    /**
     * @param array<string, mixed> $filter
     * @return array<string, mixed>|null
     */
    private static function fetchPaySystemRow(array $filter, int $personTypeId): ?array
    {
        if ($personTypeId > 0) {
            $filter['PERSON_TYPE_ID'] = $personTypeId;
        }
        $row = \Bitrix\Sale\PaySystem\Manager::getList([
            'filter' => $filter,
            'select' => ['ID', 'NAME'],
            'limit' => 1,
        ])->fetch();

        return is_array($row) ? $row : null;
    }
}
