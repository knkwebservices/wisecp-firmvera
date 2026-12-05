# FirmVera for WISECP

Keeps [FirmVera](https://firmvera.com) up to date with WISECP V5 through the FirmVera Workspace Billing API.

Built by [K & K Web Services](https://knkws.com) for FirmVera.

## What it sends

| WISECP | FirmVera |
|---|---|
| Clients | Companies, with the client as the main contact |
| Invoices once they are unpaid, paid or refunded | Issued invoices, in the invoice currency |
| Cancelled invoices | Cancelled |
| Payments and credit applied to an invoice | Settled payments |
| Refunds | Settled refunds against the invoice's payment |
| Active and suspended services and domains | Services (monthly price) |
| Service and domain due dates | Renewals |
| New support tickets and orders (optional) | Timeline events |

Sync is one way, from WISECP to FirmVera.

## Requirements

- WISECP V5, PHP 8.1 or newer with cURL
- A FirmVera workspace with the Billing module
- A FirmVera API key with these permissions: Read billing customer records, Create and update company records, Create and update customer contacts, Import invoices and synchronize their issue or cancellation, Record confirmed payments received outside FirmVera, Record confirmed refunds completed outside FirmVera, Synchronize customer services, Synchronize renewal records, Record customer timeline events

## Install

1. Upload the zip to the WISECP root folder and extract it. The files go into `coremio/modules/Addons/FirmVera`.
2. In WISECP go to Tools, Addons, find **FirmVera** and turn it on.
3. Open the FirmVera page. Under Settings, enter your workspace address (for example `yourcompany.firmvera.com`) and the API key, choose what to send, and save.
4. Click **Test connection**.
5. Use the buttons under **Send existing data** once to send what you already have. New changes are sent automatically.

## Updating

Upload the new zip and extract it over the old files, but leave out `coremio/modules/Addons/FirmVera/config.php`. WISECP keeps the addon's on/off switch in that file, so replacing it turns the addon off. If that happens, turn it back on under Tools, Addons. Nothing is lost.

## How it works

- WISECP hooks only add work to a queue, so FirmVera never slows WISECP down. The "FirmVera Sync" cron job also scans for changes, so nothing is missed.
- The cron job sends up to 25 records every 2 minutes, in order: clients, contacts, services, renewals, invoices, payments, refunds, timeline events.
- FirmVera allows 30 writes a minute per key. If it asks the addon to slow down (HTTP 429), sending pauses for the time FirmVera gives.
- Records that haven't changed are skipped without an API call.
- Every record uses a permanent external ID built from its WISECP ID, for example `wisecp-client-12` or `wisecp-invoice-1042`.
- If FirmVera already has a matching company or contact (HTTP 409), the item waits under **Needs your attention**. Enter the FirmVera ID to link it, or remove it.
- Failed items are retried with growing delays, up to 8 times, then wait for you to click Retry.
- The API key is stored encrypted with WISECP's system key.

## Things to know

- Use a separate FirmVera API key (connection) for each install.
- FirmVera invoice numbers are unique per workspace. If another billing system also sends invoices to the same workspace, set an invoice number prefix (for example `WC-`).
- FirmVera invoice lines can't be negative. Coupons and promotions are taken off the items. Totals still match.
- FirmVera uses one tax rate per invoice. When only some lines are taxed, the addon sends the effective rate, which can differ by a cent. The log notes any difference.
- Once an invoice is issued in FirmVera its amounts are fixed, so later line edits are not sent. Payments and refunds still are.
- New invoices and payments are sent from the day the addon is turned on. Use the backfill buttons for older ones.
- Turning the addon off keeps its data. Uninstalling it removes its tables.

## License

MIT. See LICENSE.
