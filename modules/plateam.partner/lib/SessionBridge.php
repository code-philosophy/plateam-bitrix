<?php

namespace Plateam\Partner;

class SessionBridge
{
    public const SESSION_KEY = 'PLATEAM_CHECKOUT';
    public const RESET_PICK_COOKIE = 'plateam_clear_cert_pick';

    /** @var array<string, string> */
    public const PROP_CODES = [
        'visitorId' => 'PLATEAM_VISITOR_ID',
        'holdId' => 'PLATEAM_HOLD_ID',
        'sesKop' => 'PLATEAM_SES_KOP',
        'uesKop' => 'PLATEAM_UES_KOP',
        'cashKop' => 'PLATEAM_CASH_KOP',
        'userId' => 'PLATEAM_USER_ID',
        'paidSent' => 'PLATEAM_PAID_SENT',
        /** JSON {"sesKop":N,"uesKop":N} from orders/paid — for finish modal */
        'issued' => 'PLATEAM_ISSUED',
        /** Short-lived widget checkout token (wt_…) for POST /holds */
        'checkoutToken' => 'PLATEAM_CHECKOUT_TOKEN',
        /** Y or E:… after orders/cancelled */
        'cancelSent' => 'PLATEAM_CANCEL_SENT',
    ];

    public const ORDER_ERROR_KEY = 'PLATEAM_ORDER_ERROR';

    public static function stashCheckout(array $data): void
    {
        if (!isset($_SESSION) || !is_array($_SESSION)) {
            return;
        }
        $prev = self::peekCheckout() ?? [];
        if (!empty($data['identityOnly'])) {
            $visitorId = trim((string) ($data['visitorId'] ?? ''));
            if ($visitorId === '') {
                $visitorId = (string) ($prev['visitorId'] ?? '');
            }
            $userId = trim((string) ($data['userId'] ?? ''));
            if ($userId === '') {
                $userId = (string) ($prev['userId'] ?? '');
            }
            $checkoutToken = trim((string) ($data['checkoutToken'] ?? ''));
            if ($checkoutToken === '') {
                $checkoutToken = (string) ($prev['checkoutToken'] ?? '');
            }
            $_SESSION[self::SESSION_KEY] = [
                'visitorId' => $visitorId,
                'userId' => $userId,
                'checkoutToken' => $checkoutToken,
                'sesKop' => (int) ($prev['sesKop'] ?? 0),
                'uesKop' => (int) ($prev['uesKop'] ?? 0),
                'useSes' => !empty($prev['useSes']),
                'useUes' => !empty($prev['useUes']),
            ];
            return;
        }
        $useSes = array_key_exists('useSes', $data) ? self::truthy($data['useSes']) : !empty($prev['useSes']);
        $useUes = array_key_exists('useUes', $data) ? self::truthy($data['useUes']) : !empty($prev['useUes']);
        $incomingSes = (int) ($data['sesKop'] ?? 0);
        $incomingUes = (int) ($data['uesKop'] ?? 0);
        $hasPick = $useSes || $useUes || $incomingSes > 0 || $incomingUes > 0;
        $explicitOff = array_key_exists('useSes', $data)
            && array_key_exists('useUes', $data)
            && !$useSes
            && !$useUes;
        if (!$hasPick && !$explicitOff && ((int) ($prev['sesKop'] ?? 0) > 0 || (int) ($prev['uesKop'] ?? 0) > 0)) {
            $incomingSes = (int) $prev['sesKop'];
            $incomingUes = (int) $prev['uesKop'];
            $useSes = !empty($prev['useSes']);
            $useUes = !empty($prev['useUes']);
        }
        $visitorId = trim((string) ($data['visitorId'] ?? ''));
        if ($visitorId === '') {
            $visitorId = (string) ($prev['visitorId'] ?? '');
        }
        $userId = trim((string) ($data['userId'] ?? ''));
        if ($userId === '') {
            $userId = (string) ($prev['userId'] ?? '');
        }
        $checkoutToken = trim((string) ($data['checkoutToken'] ?? ''));
        if ($checkoutToken === '') {
            $checkoutToken = (string) ($prev['checkoutToken'] ?? '');
        }
        $_SESSION[self::SESSION_KEY] = [
            'visitorId' => $visitorId,
            'userId' => $userId,
            'checkoutToken' => $checkoutToken,
            'sesKop' => $incomingSes,
            'uesKop' => $incomingUes,
            'useSes' => $useSes,
            'useUes' => $useUes,
        ];
    }

    /** True hold id from order props (ignores E: diagnostic markers). */
    public static function resolvedHoldId(array $props): string
    {
        $holdId = trim((string) ($props['holdId'] ?? ''));
        if ($holdId === '' || self::startsWith($holdId, 'E:')) {
            return '';
        }
        return $holdId;
    }

    /** Только читает stash — не снимает (SOA сохраняет заказ несколько раз). */
    public static function peekCheckout(): ?array
    {
        if (!isset($_SESSION[self::SESSION_KEY]) || !is_array($_SESSION[self::SESSION_KEY])) {
            return null;
        }
        return $_SESSION[self::SESSION_KEY];
    }

    public static function flagResetPickCookie(): void
    {
        $secure = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off');
        // Array options require PHP 7.3+ (module targets 7.4+).
        setcookie(self::RESET_PICK_COOKIE, '1', [
            'expires' => time() + 86400,
            'path' => '/',
            'secure' => $secure,
            'httponly' => false,
            'samesite' => 'Lax',
        ]);
    }

    public static function clearCheckout(): void
    {
        if (isset($_SESSION[self::SESSION_KEY])) {
            unset($_SESSION[self::SESSION_KEY]);
        }
    }

    public static function pullCheckout(): ?array
    {
        $data = self::peekCheckout();
        if ($data === null) {
            return null;
        }
        self::clearCheckout();
        return $data;
    }

    public static function readOrderProps(\Bitrix\Sale\Order $order): array
    {
        $out = [];
        $collection = $order->getPropertyCollection();
        foreach (self::PROP_CODES as $key => $code) {
            $prop = self::findOrderProp($collection, $code);
            if ($prop) {
                $out[$key] = (string) $prop->getValue();
            }
        }
        return $out;
    }

    public static function writeOrderProp(\Bitrix\Sale\Order $order, string $code, string $value): void
    {
        $collection = $order->getPropertyCollection();
        $prop = self::findOrderProp($collection, $code);
        if (!$prop) {
            $prop = self::createOrderProp($order, $code);
        }
        if ($prop) {
            $prop->setValue($value);
        }
    }

    /**
     * Свойство, добавленное в этом запросе, ещё не лежит в коллекции заказа.
     *
     * @return \Bitrix\Sale\PropertyValue|\Bitrix\Sale\PropertyValueBase|null
     */
    private static function createOrderProp(\Bitrix\Sale\Order $order, string $code)
    {
        if (!class_exists(\Bitrix\Sale\Internals\OrderPropsTable::class)) {
            return null;
        }
        $personTypeId = (int) $order->getPersonTypeId();
        if ($personTypeId <= 0) {
            return null;
        }
        $row = \Bitrix\Sale\Internals\OrderPropsTable::getList([
            'filter' => [
                '=CODE' => $code,
                '=PERSON_TYPE_ID' => $personTypeId,
            ],
            'limit' => 1,
        ])->fetch();
        if (!is_array($row)) {
            return null;
        }
        $collection = $order->getPropertyCollection();
        if (!method_exists($collection, 'createItem')) {
            return null;
        }
        try {
            $item = $collection->createItem($row);
        } catch (\Throwable $e) {
            return null;
        }
        return $item ?: null;
    }

    /**
     * Sale 20+: getItemByOrderPropertyCode.
     * Sale 18.x: only getItemByOrderPropertyId — resolve by CODE via iteration.
     *
     * @param \Bitrix\Sale\PropertyValueCollection|\Bitrix\Sale\PropertyValueCollectionBase $collection
     * @return \Bitrix\Sale\PropertyValue|\Bitrix\Sale\PropertyValueBase|null
     */
    private static function findOrderProp($collection, string $code)
    {
        if (method_exists($collection, 'getItemByOrderPropertyCode')) {
            $prop = $collection->getItemByOrderPropertyCode($code);
            if ($prop) {
                return $prop;
            }
        }

        foreach ($collection as $prop) {
            $propertyCode = '';
            if (method_exists($prop, 'getProperty')) {
                $property = $prop->getProperty();
                if (is_array($property)) {
                    $propertyCode = (string) ($property['CODE'] ?? '');
                } elseif (is_object($property) && method_exists($property, 'getField')) {
                    $propertyCode = (string) $property->getField('CODE');
                }
            }
            if ($propertyCode === '' && method_exists($prop, 'getField')) {
                $propertyCode = (string) $prop->getField('CODE');
            }
            if ($propertyCode === $code) {
                return $prop;
            }
        }

        return null;
    }

    public static function orderIdForApi(\Bitrix\Sale\Order $order): string
    {
        $account = trim((string) $order->getField('ACCOUNT_NUMBER'));
        if ($account !== '') {
            return $account;
        }
        $id = (int) $order->getId();
        if ($id > 0) {
            return 'bx-' . $id;
        }
        return '';
    }

    public static function setOrderError(string $message): void
    {
        if (!isset($_SESSION) || !is_array($_SESSION)) {
            return;
        }
        $_SESSION[self::ORDER_ERROR_KEY] = $message;
    }

    public static function peekOrderError(): string
    {
        if (!isset($_SESSION[self::ORDER_ERROR_KEY])) {
            return '';
        }
        return trim((string) $_SESSION[self::ORDER_ERROR_KEY]);
    }

    public static function pullOrderError(): string
    {
        $message = self::peekOrderError();
        if (isset($_SESSION[self::ORDER_ERROR_KEY])) {
            unset($_SESSION[self::ORDER_ERROR_KEY]);
        }
        return $message;
    }

    public static function rubToKop($price): int
    {
        return (int) round((float) $price * 100);
    }

    /**
     * @param mixed $value
     */
    public static function truthy($value): bool
    {
        if (is_bool($value)) {
            return $value;
        }
        if (is_int($value) || is_float($value)) {
            return $value != 0;
        }
        $s = strtolower(trim((string) $value));
        return in_array($s, ['1', 'true', 'y', 'yes', 'on'], true);
    }

    /** PHP 7.4 polyfill for str_starts_with (PHP 8+). */
    private static function startsWith(string $haystack, string $needle): bool
    {
        if ($needle === '') {
            return true;
        }
        return strpos($haystack, $needle) === 0;
    }
}
