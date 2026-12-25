# API

Address: `/api/v1`. Money is poisha, quantity the smallest unit, percent basis points (100 = 1%), dates `YYYY-MM-DD`, times UTC.
`routes/api.php` lists every address with the right it needs.

**Who is asking.** In the browser two cookies: `ph_dev` (this device) and `ph_in` (this person), and every request that is not GET carries `X-PH: 1`.
In the phone app `Authorization: Bearer <login>.<device>`. The branch may be chosen with `X-PH-Branch`; the shop never can.

**Errors.** `{"error": {"code": "ABOVE_MRP", "bn": "…", "en": "…", …}}`. 401 sign in, 403 not allowed, 404 not found in this shop, 409 wrong step or busy, 422 correct something.

**Sent twice.** What makes a bill, a delivery, a payment or a "not here" carries a `uuid`. The same `uuid` gives the first answer again.

## A sale

`POST sales` finishes a bill. `POST sales/token` leaves it for the cash desk, `POST sales/pay` finishes that one. `POST sales/check` only asks for the warnings.

| Field | Meaning |
|---|---|
| `uuid` | made by the counter |
| `lines[]` | `product_id`, `qty`, and if needed `batch_id` with `batch_reason`, `price` (for the whole line), `discount_bp`, `dose` {`code` "101", `per_day`, `days`, `meal`, `regular`}, `instead_of` |
| `payments[]` | `method` (`cash`, `bkash`, `nagad`, `rocket`, `card`, `due`, `advance`), `amount`, `trx_id` |
| `total` | what the counter showed. If it is not what the server works out: `PRICE_CHANGED` |
| `discount`, `discount_bp` | on the whole bill |
| `customer` | `id`, or `name` and `phone`; `patient_id` for the warnings |
| `rx` | `doctor`, `bmdc`, `date`, `patient`, `lines[]` {`product_id`, `qty`}; or `prescription_id` |
| `safety[]` | the warnings that were read: `rule` and, for a stop, `reason` of the pharmacist |
| `approvals` | permissions of the owner, by id |
| `flags` | `cold_pack`, `child_told`, `scanned`, `counsel_told` |
| `kind` | `retail` or `wholesale` |
| `offline`, `device_at` | set by `sync/push` when the bill was made without internet |

## Offline

`GET sync/pull?since=…` brings products, batches, codes, shelves, discounts, look-alikes and what is banned. `GET sync/medicines` the central list in pages, `GET sync/rules` the safety data.
`POST sync/push` {`ops`: [{`uuid`, `type`, `data`}]} answers `done[]` in the same order, each with a result or an error of its own. One that fails does not stop the others.

## A delivery

`POST purchases/look` tells what is unusual and changes nothing. `POST purchases` takes it in; every warning has to be named in `seen`.

| Field | Meaning |
|---|---|
| `uuid`, `supplier_id`, `order_id`, `invoice_no`, `invoice_on` | |
| `lines[]` | `product_id` or `medicine_id`, `batch_no`, `exp` ("06/27"), `packs`, `free`, `per_pack` (pieces), `price` (of one pack), `discount_bp`, `discount`, `vat` (money, whole line), `mrp`, `mrp_pack` (pieces the MRP is for), `sample` |
| `discount` | on the whole invoice, shared among the lines |
| `pay`, `money_account_id` | paid at once |
| `seen` | codes of the warnings that were read: `SAME_INVOICE`, `SHORT_EXPIRY`, `ABOVE_MRP`, `DEARER`, `NEW_MRP`, `TOO_MUCH`, `LESS`, `MORE` |

`POST purchases/read` turns an Excel file, or a picture when that is switched on, into lines for the screen. It never touches the stock.

## A temperature sensor

The owner makes an address for a fridge or the room under Stock, Fridge log. The sensor sends `temp=4.5` (Celsius) with POST to it, as often as it likes.
The book keeps one line each half hour and one each time the limit is crossed. Example: `curl -d temp=4.5 https://…/l/<token>/t`

## The picture reader (not set up)

`READER_URL` gets `POST {"kind": "invoice" | "prescription", "mime": "…", "data": "<base64>"}` with `READER_KEY` as bearer token, and answers
`{"lines": [{"name", "strength", "dose", "days", "qty", "sure"}]}` for a prescription or `{"lines": [{"name", "batch_no", "exp", "packs", "per_pack", "price", "mrp", "sure"}]}` for an invoice. `sure` is 0 to 1.

## The website

`POST /site/{what}`, signed with `TOOL_SECRET`, is how the website sets up a shop, tells about a changed package, signs people out, and reads and saves the brand and message channels (`app/Http/Api/SiteApi.php`).

`admin/branding` answers `Platform::face()` and what may be chosen, with the keys of `docs/online-tools.md` in GeckoX-Business-Hub: `title`, `main`, `accent`, `themes`, `font` and `font_en` with their lists. `admin/branding/save` takes the same keys and `pictures` (base64, or `null` to take one away; `app` is the PNG for a phone). A colour on which words cannot be read is refused with `LOW_CONTRAST`.
