# Partner API — заметки для адаптера Bitrix

Модуль закрывает обязанности ИМ на Bitrix Sale. Контракт API: Partner API v0 на `https://pla.team/api/v0`.

Sandbox и live — тот же host; отличаются только ключи (`pk_test_` / `pk_live_`) и поле `keyEnv` в `GET /partners/me`.

## Роли

| Кто | Что |
| --- | --- |
| Платформа | Виджет JS, visitor, баланс, hold, списание, выпуск СЭС/УЭС |
| Модуль | Ключ на сервере, UI checkout, свойства заказа, hold/paid/cancelled |
| Партнёр | Credentials, whitelist origin, компоненты в шаблоне |

## События Sale → API

| Событие | Действие |
| --- | --- |
| Оформление без сертификатов | Заказ не меняется: один денежный платёж |
| Оформление с сертификатами | Только если покупатель включил плитку. `POST /holds`. Ошибка — заказ не сохраняется. Успех — отдельные оплаченные платежи собственного и универсального сертификатов, неоплаченный остаток деньгами и `SUM_PAID` заказа, равный сумме сертификатов |
| Заказ оплачен целиком | `POST /orders/paid` |
| Отмена до `orders/paid` | `POST /orders/cancelled` и `POST /holds/{id}/release` |
| Отмена после `orders/paid` | `POST /orders/cancelled` (возврат списанных и начисленных сертификатов) |

Auth Partner API: `Authorization: Bearer <partner_api_key>` только server-side.

### Hold (обязательный `checkoutToken`)

После закрытия утечки API key из публичной сессии виджета `POST /holds` требует короткоживущий `checkoutToken` (`wt_…`, TTL ~2 ч) из `PLATEAM.getSession()`.

Цепочка модуля:

1. checkout JS: `stashPayload` → `visitorId`, `userId`, суммы, **`checkoutToken`**
2. `stash_checkout.php` → PHP-сессия `PLATEAM_CHECKOUT`
3. свойства заказа, в т.ч. `PLATEAM_CHECKOUT_TOKEN`
4. `HoldService::createHold` → тело с `checkoutToken` + `operationId` / `Idempotency-Key`

Без токена hold на оформлении не проходит: заказ с выбранными сертификатами не сохраняется, покупатель видит ошибку. Если номера в `OnSaleOrderBeforeSaved` ещё нет, суммы пишутся в свойства, а холд и платежи создаются в `OnSaleOrderSaved`, когда номер уже есть.

Повторный hold не создаётся, если в заказе уже есть настоящий `holdId`. Цена заказа после резерва не пересчитывает сертификаты: при расхождении в `PLATEAM_PAID_SENT` пишется `E:price_changed`.

`POST /orders/paid` вызывается только когда заказ Битрикса оплачен целиком (остаток деньгами получен или он был нулевым). Пока доплата не внесена, бонусные сертификаты не начисляются.

Отмена пишет результат в `PLATEAM_CANCEL_SENT` (`Y` или `E:…`) и не повторяет успешный вызов. Виджетный `pay()` из браузера на боевом ИМ не используется.

## Суммы

`orderTotal = cashKop + sesKop + uesKop`.

Цена заказа Bitrix не уменьшается. «К оплате» в корзине считается от текущей суммы корзины, а не от суммы на момент открытия страницы. В админке «Оплачено» — это `SUM_PAID`: сумма оплаченных сертификатных платежей, пока денежный остаток не внесён.

## Виджет

`<script src="https://pla.team/widget.js">` — файл на платформе ПЛАТИМ.  
В сессии нет `apiKey`; для серверного hold нужен `checkoutToken`.
