# Laravel invoice scanner handover

## Release scope

Deploy the Laravel POS in this directory. Both scanner and manual purchases post through `PurchaseController::store` and `PurchaseService::create`. The scanner adds a reviewed session and uses the native Item Master for registration.

| Group | Files to review together |
| --- | --- |
| Scanner runtime | `app/Http/Controllers/InvoiceVisionController.php`, `app/Services/InvoiceVision/` including prompt files, `config/invoice_ai.php`, `resources/js/invoice-*.js`, `resources/js/grn-invoice-import.js` |
| Laravel integration | `routes/web.php`, product and purchase controllers, `PurchaseService.php`, `StockService.php`, `DocNumber.php`, product and purchase views, layout navigation, `public/css/app.css` |
| Assets | `package.json`, lockfile and `vite.config.js`. Release the Vite manifest and corresponding assets with the matching Laravel files. Reload existing browser tabs after preserving any work. |

## Configuration and data

- Run the Laravel application with the standard Laravel commands and configure a dedicated isolated database whose name ends in `_test` for write tests. Never point tests at production data. Keep debug off and use persistent sessions and a lock-capable cache.
- Supply credentials through private environment configuration. Exclude company and acceptance environment files, local admin credentials, database copies, logs, original invoices, private archives, synthetic local seeders, test recordings and private storage from release packages. Automated tests use the sanitized, synthetic fixtures under `tests/fixtures/invoice-scanner/`; include those fixtures in source distributions.
- AI extraction stays disabled unless the provider, external-document and paid-mode gates are explicitly enabled. Each AI scan still requires per-document consent. Automatic retries and targeted verification remain disabled by default.
- Astra requests reserve a conservative cost estimate in a private append-only usage ledger before dispatch. `OPENAI_INVOICE_BUDGET_USD` caps cumulative spend, `OPENAI_INVOICE_MAX_PRIMARY_ATTEMPTS` caps primary attempts per invoice per 24 hours, `OPENAI_INVOICE_MAX_VERIFICATIONS` caps crop requests, and `INVOICE_AI_NORMAL_REQUEST_BUDGET` caps normal-mode requests. Six requests per minute are allowed across documents. Unknown usage retains its reservation and blocks further spend until reconciled.
- Set these values deliberately in private environment configuration. Defaults are a USD 4.00 cumulative budget, 5 primary attempts per invoice per 24 hours, 0 crop verifications, and 100 normal-mode requests. The example environment keeps paid extraction disabled and contains no credentials.
- Keep existing private ledgers and replay files under `storage/app/private/` protected. Archive replay is local-only. Define retention and access policies before deployment. Browser review data uses session storage and IndexedDB. Use the same tab and browser profile for review and return.
- Check the target migration history before any schema work. The imported demo already records `2026_12_18_000100_add_inventory_unit_cost_to_product_stocks`, `2026_12_21_000100_create_invoice_match_mappings` and `2026_12_28_000100_preserve_fractional_purchase_rates`. Do not replay historical migrations against an existing catalog.

## Manual acceptance

Run backend tests with `php artisan test` and frontend tests with `npm test`; MySQL-only write/rollback tests skip unless a dedicated database name ending in `_test` is configured. Do not point write tests at production. Run `npm run build` before deployment.

1. Use an authorized, unposted invoice with a genuine supplier invoice number. Prefer local extraction or an existing local archive to avoid a paid request.
2. From an unmatched line, open Item Master. Verify automatic internal code generation and zero opening stock. Check the existing catalog before saving. Registration creates a real product in the selected database.
3. Verify the new product ID against the original row. Check the preview, supplier code, other selections, unit, quantities, discounts, amendments, payment and total. Approve a supplier mapping separately only when intended.
4. Transfer to the GRN. Check payment changes and the 191-character note limit. For material corrections, return to review and transfer again. No new AI extraction is needed.
5. Only during authorized posting acceptance, check one purchase, correct stock movements, supplier balance and rejection of repeat submissions. Credit uses zero paid. Partial purchases leave the unpaid amount outstanding.

One pending product handoff and one pending GRN review are retained per session for up to 30 minutes. Finish one at a time. Blank invoice numbers are blocked for scanner transfers. Duplicate checks are scoped to branch, supplier and normalized invoice number. Manual purchases retain their original rules.
