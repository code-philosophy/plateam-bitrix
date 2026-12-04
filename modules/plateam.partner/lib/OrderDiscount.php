<?php

namespace Plateam\Partner;

class OrderDiscount
{
    public const CERT_PAYMENT_XML_ID = 'PLATEAM_CERT';

    /** Preferred stub handler from devtools (optional on partner shops). */
    public const PREFERRED_HANDLER = 'plateam_stub';

    public const FALLBACK_PAY_SYSTEM_NAME = 'PLATEAM';

    /**
     * Два платежа: сертификаты и остаток деньгами.
     * Цену заказа и скидку Битрикса не меняем.
     *
     * @return bool false, если сертификатный платёж не удалось создать
     */
    public static function apply(\Bitrix\Sale\Order $order, int $certKop, int $cashKop): bool
    {
        return self::splitPayments($order, $certKop, $cashKop);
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
     * Сертификаты — отдельный оплаченный платёж. Повторный вызов не создаёт второй.
     */
    private static function splitPayments(\Bitrix\Sale\Order $order, int $certKop, int $cashKop): bool
    {
        $priceRub = round((float) $order->getPrice(), 2);
        $cashRub = round(max(0, $cashKop) / 100, 2);
        if ($cashRub > $priceRub) {
            $cashRub = $priceRub;
        }
        $certRub = round(max(0, $priceRub - $cashRub), 2);
        if ($certKop <= 0) {
            return true;
        }

        $collection = $order->getPaymentCollection();
        $cashPayment = null;
        $certPayment = null;
        foreach ($collection as $payment) {
            if ($payment->isInner()) {
                continue;
            }
            if ((string) $payment->getField('XML_ID') === self::CERT_PAYMENT_XML_ID) {
                $certPayment = $payment;
                continue;
            }
            if ($cashPayment === null) {
                $cashPayment = $payment;
            }
        }

        if ($cashPayment && !$cashPayment->isPaid()) {
            $cashPayment->setField('SUM', $cashRub);
            if ($cashRub <= 0) {
                self::closeZeroCashPayment($cashPayment);
            }
        } elseif (!$cashPayment && $cashRub > 0) {
            $paySystem = self::resolvePaySystem((int) $order->getPersonTypeId());
            if ($paySystem['id'] <= 0) {
                return false;
            }
            $created = $collection->createItem();
            $created->setFields([
                'SUM' => $cashRub,
                'CURRENCY' => $order->getCurrency(),
                'PAY_SYSTEM_ID' => $paySystem['id'],
                'PAY_SYSTEM_NAME' => $paySystem['name'],
            ]);
        }

        if ($certPayment) {
            if (!$certPayment->isPaid()) {
                $certPayment->setField('SUM', $certRub);
                $certPayment->setField('PAY_SYSTEM_NAME', 'PLATEAM сертификаты');
            }
        } else {
            $paySystemId = self::defaultPaySystemId((int) $order->getPersonTypeId());
            if ($paySystemId <= 0 || $certRub <= 0) {
                return false;
            }
            $certPayment = $collection->createItem();
            $certPayment->setFields([
                'SUM' => $certRub,
                'CURRENCY' => $order->getCurrency(),
                'PAY_SYSTEM_ID' => $paySystemId,
                'PAY_SYSTEM_NAME' => 'PLATEAM сертификаты',
                'XML_ID' => self::CERT_PAYMENT_XML_ID,
            ]);
        }

        if (!$certPayment->isPaid()) {
            $paid = $certPayment->setPaid('Y');
            if ($paid instanceof \Bitrix\Main\Result && !$paid->isSuccess()) {
                return false;
            }
        }

        return true;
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
