# 51. Payment codes and electronic files as formats

* Status: accepted
* Date: 2026-11-29
* Amends: [ADR 0044](0044-public-extension-contract.md) (module API 3.1), [ADR 0012](0012-invoice-pdf-and-isdoc.md) (where ISDOC and QR Platba come from)

## Context and problem statement

`InvoicingCountry` had two methods that gave a document its outputs: `paymentCode()`, one string printed as the QR code, and `electronicFile()`, one file embedded in the PDF/A-3 and put beside it in the accountant's pack. Only the issuer's country was asked, so a document had at most one code and one file, and both were the country's.

That stops at the next formats Foresi needs. A Czech firm invoicing in euros needs an EPC QR code ("GiroCode"), which is European, not Czech, and the Czech QR Platba declines a currency other than crowns. A customer with a Peppol address needs a Peppol BIS Billing 3.0 file beside the ISDOC file the accountant imports. Belgium, Poland, Germany and France are making e-invoices mandatory in different formats, so a document carrying more than one file is ordinary. Odoo, ERPNext and Dolibarr all treat payment codes and e-invoice formats as a list of registered formats, each deciding whether it applies.

The rules of which document gets nothing (one in the trash, a credit note, a tax document on payment) were also repeated in every country's code.

## Decision drivers

* Several payment codes and several files per document, from more than one module.
* A format of another vendor plugs in with a tag, without a change to Invoicing.
* No setting for the first version: the document's data decides.
* A country module written for module API 3.0 keeps working until 4.0.
* No visible change for Czech users beyond the link page listing every code.

## Considered options

* Keep the country port and make its two methods return lists
* Two ports of their own, every format that applies is used (chosen)
* Two ports plus a stored choice per customer and per document

## Decision outcome

Two ports in `Foresi\Invoicing\Contract\Output\`:

* `PaymentCodeFormat` (`foresi.invoicing.payment_code_format`): `key()` and `for(IssuedDocument): ?PaymentCode`. A `PaymentCode` holds the format's key, the payload of the QR code, its caption and the QR error correction level (`QrErrorCorrection`).
* `ElectronicFileFormat` (`foresi.invoicing.electronic_file_format`): `key()` and `for(IssuedDocument): ?ElectronicFile`. `ElectronicFile` gains its format's key, its extension and whether the PDF embeds it.

The priority of the tag orders the formats: a country's own use 300, regional ones (SEPA, EN 16931) 200, so on a document both apply to the country's comes first. A format returns null when it does not apply; it is told nothing but the document.

`Invoicing\Application\DocumentOutputs` is the one place that asks them. It applies the document rules once: a document in the trash gets nothing, one that asks for no payment gets no code, and only an invoice and a corrective tax document get files. The PDF embeds every embedded file and prints the first code in the slot the layout has; it is named after the first embedded format, so a Czech PDF is still `<number>-isdoc.pdf`. The link page shows every code, the first one large and the others under "Other ways to pay". The accountant's pack puts every file beside the PDF as `<name>.<extension>`, a second file of the same extension as `<name>-<format>.<extension>`. A send keeps the codes it was sent with as a JSON list (`invoice_send.payment_codes`); the migration turns each stored QR Platba string into a one-item list.

The Czech QR Platba+F code (`SpaydPaymentCode`, key `spayd`) and the ISDOC file (`IsdocFile`, key `isdoc`) move out of `CzechInvoicing` into formats of the Country module, priority 300, with the same payload and XML as before.

`InvoicingCountry::paymentCode()` and `::electronicFile()` are deprecated since module API 3.1 and removed in 4.0. Until then `DocumentOutputs` still asks the issuer's country and appends what it returns, with a deprecation notice; `CzechInvoicing` returns null from both, so nothing is doubled. An `ElectronicFile` created without its format and extension is deprecated in the same way and means an embedded ISDOC file. `InvoicingCountry::acceptsNumber()` stays: the number rule belongs to the country.

The change is additive, so the module API goes to 3.1.0.

The Peppol BIS Billing 3.0 file (`PeppolBisFile`, key `peppol_bis`, priority 200) is the second electronic file of the Country module (module API 3.3). The address of the customer is a custom field of the contact ([ADR 0045](0045-custom-fields.md)), which a format reads for itself: that needs the contact, so `IssuedDocument` carries its id, `customerId`, beside the frozen `customer`. Reading the contact today rather than freezing the address at issue keeps the knowledge of the format out of Invoicing; the price is that the file of an older document follows the contact. Because the fields extend the record of Contacts, Country requires `foresi/contacts`.

### Consequences

* Good, because the EPC QR code and the Peppol file come as formats of their own, in the Country module, without touching Invoicing.
* Good, because a module of another vendor adds a code or a file with a tag; acme/fleet does, and the External module job runs it.
* Good, because the document rules live in one place.
* Bad, because a document with two applicable codes prints only the first on the PDF; the others are on the link page only.
* Bad, because without a stored choice a customer cannot turn off a format that applies to their documents; a choice per customer can come as an addition when real use needs it.
* Neutral, because tc-lib-pdf writes several associated files (`/AF`) correctly; a test checks two embedded files and refuses duplicate names.
