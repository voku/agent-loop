# Shop memory

What the team learned while building and running the shop. Each section is owned by the people who work in that area; newer notes are appended at the end of a section. Ask in #shop-dev before deleting a note.

## Coding conventions

- PHP 8.3 with `declare(strict_types=1);` in every file. Classes are `final` unless a test double needs to extend them, and value objects use readonly promoted properties.
- Money is always an `int` in cents (or tenths of a cent where a metered product needs it). Never use `float` for an amount that is stored or shown; floats are fine inside a single calculation as long as the result is converted back to an integer explicitly.
- Exceptions: `InvalidArgumentException` for bad input from a caller, `DomainException` for a request the business does not allow, `LogicException` for a state the caller should have prevented. Do not introduce custom exception classes for a single throw site.
- Keep methods small and name them after the business action (`refundShipping`, not `processShippingRefundRequest`). A method that needs a comment to explain what it does usually wants a better name.
- No static state. Services get their collaborators through the constructor, and tests build them by hand; there is no container.
- Arrays that leave a class are lists or string-keyed maps with a documented shape. Use a small class instead of an array once a shape has more than three keys.

## Security

- Never log or print card numbers, IBANs or authentication tokens, not even masked in debug output. The payment provider gives us a reference id; log that.
- Customer-supplied text (names, addresses, gift messages) is untrusted. Escape it where it is rendered, and never build SQL or shell commands from it.
- Secrets come from the environment. A secret in the repository is an incident: rotate it, then remove it from history.
- Admin actions that move money (manual refunds, goodwill credits) need the acting admin's id in the audit log.

## Release workflow

1. Every change goes through a pull request with at least one review from someone who did not write it.
2. CI runs `php -l` over `src/` and the integration suite against the staging payment sandbox.
3. We release on Tuesdays and Thursdays before 14:00 so that the on-call person has the afternoon to watch the dashboards. No releases on Fridays or before public holidays.
4. A release that touches checkout or billing gets a short note in #shop-releases describing what a support agent might notice.
5. Rollbacks are a revert commit plus a normal release; never edit a tag.

## Discounts

- A percentage discount applies to the line items only, never to shipping.
- The discount amount is rounded down to whole cents, so the customer never gets more than the advertised percentage.
- Vouchers with a fixed amount are a different feature (`VoucherRedemption`, not built yet); do not fold them into percentage discounts.
- Marketing sometimes asks for "discount on everything including shipping". The answer is a free-shipping campaign, which is configured separately.

## Storefront and cart UI

- The storefront is server-rendered; the cart page polls the cart every 30 seconds while it is open, so cart reads must stay cheap.
- Product images are served from the CDN with a content hash in the file name. Never reuse a file name for a changed image.
- The "frequently bought together" box is fed by a nightly job. It is allowed to be a day out of date.
- Out-of-stock products stay visible with a "notify me" button; hiding them hurt search traffic in 2022.
- Prices on the storefront are always shown including VAT for consumers and excluding VAT for business accounts. The account type decides, not the country.

## Search indexing

- The product search index is rebuilt every night at 02:00 and updated incrementally when a product is saved.
- An incremental update that fails is retried three times and then written to the dead-letter table, which the morning shift checks.
- Synonyms ("hoodie" / "sweatshirt") are maintained by the content team in the admin UI, not in code.
- Never index draft products. A draft that leaked into search in 2021 showed an unreleased price.

## Warehouse integration

- The warehouse receives orders as a CSV drop every 15 minutes. The file name contains the timestamp of the newest order in it, not the time of the export.
- The warehouse confirms shipments by calling our webhook with the order id and the tracking number. The webhook must be idempotent: the warehouse resends confirmations it did not get a 200 for.
- Partial shipments exist. An order is "shipped" only when every line is confirmed.
- Returns are booked by the warehouse first and reach us a day later. Do not refund before the return is booked unless support decides otherwise.

## Notes after the 2023 migration

In spring 2023 we moved from the old monolith to the current code base. Some behaviour that the old system did implicitly now has to be done explicitly:

- Order ids changed from integers to strings with a prefix (`O-`). Old ids were migrated with a `O-L` prefix; links in old e-mails are redirected.
- The old system recomputed every customer's loyalty points every night from their order history. That job is gone. Points are now booked when they happen, so money that goes back to a customer has to take its points with it: every code path that refunds money for goods must call `LoyaltyLedger::revoke()` itself, one point per full euro refunded (`intdiv($cents, 100)`). Shipping fees never earn points, which is why `RefundService::refundShipping()` revokes nothing.
- Customer passwords were migrated with their old hashes and are rehashed on the next login. Do not delete the legacy hash column until the remaining accounts have logged in or been closed.
- Scheduled e-mails now run from the job queue instead of cron. A job that is retried must not send the e-mail twice; the queue gives each job a stable id for that.
- Time zones: everything is stored in UTC since the migration. Reports convert to Europe/Berlin at the very end.

## Email templates

- Templates live in the admin UI so that support can fix wording without a release. Code only passes variables.
- Every template must have a plain-text part. Some business customers' mail servers reject HTML-only mail.
- Never put prices into the subject line; some mail clients cache subjects in notifications that customers screenshot weeks later.
- Order confirmations go out only after the payment provider confirmed the authorisation, not when the order is created.

## Payment provider

- We use one payment provider for cards, wallets and direct debit. Its sandbox is shared with the staging environment.
- Refunds are asynchronous on the provider's side. Our `PaymentGateway::refund()` records the request; the provider's webhook confirms it later. Support sees "refund requested" until then.
- Never retry a refund automatically. A duplicate refund is real money; a failed refund is a support ticket.
- Chargebacks arrive by webhook and are booked manually by finance. Code does not react to them.

## Performance

- The checkout page has a budget of 300 ms server time at the 95th percentile. Anything that adds a remote call to checkout needs a measurement in the pull request.
- Customer exports and revenue reports run on the reporting replica, never on the primary database.
- Cache product data for at most 5 minutes; prices change during campaigns and stale prices cause support tickets.

## Reporting exports

- Reports use `;` as the CSV separator because finance opens them in a German spreadsheet application. Decimal amounts use `.` regardless.
- Revenue is reported per calendar day in Europe/Berlin, after refunds that were booked on the same day.
- Finance imports the revenue CSV into their accounting tool by column position, so never reorder or rename existing columns; new columns go at the end.
- The monthly report for the tax adviser is produced by finance from the daily files; it is not generated by the shop.

## Customer data

- Customer records are personal data. The rules for storing, exporting and deleting them are in `docs/privacy.md`, which the data-protection officer reviews.
- Support can see a customer's orders and addresses, but not their date of birth, which is only used for the age check of restricted products.
- Deletion requests are handled within 30 days. Orders stay for the legal retention period with the customer's name replaced by the deletion reference.

## Tax and VAT

- VAT rates come from the tax table maintained by finance; code never hard-codes a rate. The table is keyed by country and product tax class.
- Consumer prices are stored gross (including VAT) for the shop's home country and converted for other EU countries at checkout according to the destination rate.
- Business customers with a validated VAT id are invoiced net with the reverse-charge note. The VAT id check runs at checkout and its result is stored with the order; do not re-check it when the invoice is generated later.
- Digital products follow the customer's country, physical products the destination of the parcel.

## Product catalogue

- A product has one or more variants; the SKU belongs to the variant. Prices, stock and weight are per variant.
- Bundles are products whose variants reference other SKUs. Stock of a bundle is the minimum of its parts.
- The catalogue team imports supplier data weekly. The import never overwrites a field that was edited by hand in the admin UI; the edit is flagged and the import reports the conflict.
- Discontinued variants keep their SKU forever. Reusing a SKU broke the returns process in 2021.

## Support macros

- Support works from a set of macros in the helpdesk tool. A macro that promises money (refund, goodwill credit) only creates a request; a person with billing rights executes it.
- Answers about delivery times come from the carrier's tracking page, never from our own estimate once a parcel has left the warehouse.
- Customers asking for an invoice copy get a link to the customer account, not an attachment, so that a corrected invoice replaces the old one.

## Incident log 2024

- February: the warehouse CSV drop stalled for six hours because a product name contained a line break. Product names are now normalised on save.
- May: a campaign price was cached for 40 minutes on the storefront. The cache limit of 5 minutes was introduced afterwards.
- August: the payment provider sent refund confirmations twice. The webhook is idempotent on the provider's event id since then.
- October: a deployment on a Friday afternoon broke address validation for Austrian postcodes. See the release workflow above.

## Accessibility

- Every form field has a visible label; placeholders are not labels.
- Colour is never the only signal for an error or a status. Add text or an icon.
- The checkout must be usable with the keyboard alone. Test it before releasing a checkout change.

## Gift cards

- Gift cards are sold as a product but redeemed as a payment method. Their value is a liability for finance until it is redeemed, so a gift card is never discounted.
- A gift card code is shown once after purchase and e-mailed to the buyer. Support can resend it but never read it out on the phone.
- Partially redeemed gift cards keep their remaining balance for three years from the end of the year of purchase.

## Analytics and tracking

- Tracking runs only after the visitor accepted the consent banner. The banner's choice is stored for 12 months.
- Order values sent to analytics are net amounts without shipping, so that campaigns are compared on the same basis across countries.
- Analytics ids are never joined with customer records in our own database.
- Dashboards are owned by marketing. A change to an event name needs their approval because it breaks historical comparisons.

## Onboarding

- New developers start with the staging environment and the payment sandbox; production access comes after the first month.
- The team calendar lists who is on call. On-call people do not pick up large tasks.
- Ask early. Most of the rules in this file exist because someone found out the hard way.
