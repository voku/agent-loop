# Privacy and data protection

Owner: data-protection officer (DPO). Changes to this document need the DPO's review.

This document describes how the shop handles personal data of customers, newsletter subscribers and visitors. It applies to every part of the code base and to every person who works on it, including contractors.

## Scope and legal basis

We process personal data to fulfil orders (contract), to meet tax and commercial retention duties (legal obligation), to prevent fraud (legitimate interest) and, where the customer agreed, for marketing (consent). Every new use of personal data needs one of these bases, and the DPO decides which one applies before the feature is built. "We might need it later" is not a basis.

Personal data includes anything that relates to an identifiable person: name, e-mail address, phone number, postal addresses, date of birth, order history, IP addresses, device identifiers and free-text messages written by customers. Pseudonymous identifiers count as personal data as long as we can link them back to a person.

## Data minimisation

- Collect only the fields a feature needs. Optional fields stay optional in the UI and in the data model.
- The date of birth is collected only for the age check of restricted products. It is never shown to support and never used for marketing.
- Free-text fields (gift messages, delivery notes) are kept with the order and deleted with it; they are never copied into analytics or logs.
- Test and staging environments use generated customers. Copying production customer data to a developer machine is not allowed, not even for debugging an incident.

## Storage and access

- Customer data is stored in the primary database in the EU region. Backups are encrypted and kept for 30 days.
- Access to production data requires an individual account; shared accounts are not allowed. Access is reviewed every quarter by the team lead and the DPO.
- Support tools show the minimum needed for the case: orders, addresses and contact data, but not the date of birth or payment details.
- Logs must not contain personal data beyond the customer id and the order id. Error messages that echo user input are sanitised before they are logged.

## Retention and deletion

- Order data, including the name and billing address on the invoice, is kept for the legal retention period of ten years. After a deletion request the remaining personal data of the customer account is deleted within 30 days and orders are pseudonymised with a deletion reference.
- Newsletter subscriptions are deleted immediately when the subscriber unsubscribes; only a hash of the e-mail address is kept to honour the opt-out.
- Abandoned carts of guests are deleted after 14 days.

## Processors and transfers

- External services that receive personal data (payment provider, carrier, e-mail service, helpdesk) need a data processing agreement before the first transfer. The list of processors is maintained by the DPO.
- Transfers outside the EU need the DPO's approval and an appropriate safeguard. No new processor outside the EU has been approved since 2022.
- The carrier receives the delivery name, address and, if the customer gave one, the phone number for delivery notifications. Nothing else.

## Incidents

- A suspected data breach is reported to the DPO immediately, at any time of day, through the incident channel. Do not try to investigate alone first.
- The DPO decides within 72 hours whether the supervisory authority and the affected people are informed. Engineering provides the facts: what data, how many people, since when, and whether the data was encrypted.

## Customer rights

- Customers can request a copy of their data, a correction or deletion through the customer account or by e-mail to the privacy address. Requests by phone are not accepted, because the caller cannot be identified reliably.
- A data copy for a customer is produced by the support tool and contains everything we store about that customer, including order history.

## Exports

Exports are the most common way personal data leaves the shop's controlled systems: finance, marketing and the warehouse each receive files, and those files end up in mailboxes and shared drives.

- An export contains only the fields its recipient needs for the stated purpose.
- Every personal field that an export writes must also be listed in `Shop\Customer\PrivacyFields::EXPORTED`. The DPO audits that list every quarter; a field that is exported but not listed is treated as an incident.
- The date of birth is never exported.
