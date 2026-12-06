=== Nimble Lead to Cash ===
Contributors: nimbleplugin
Tags: crm, leads, sales pipeline, customers, enquiries
Requires at least: 6.5
Tested up to: 7.1
Requires PHP: 8.1
Stable tag: 1.51.6
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Manage enquiries, customers, quotes, jobs, invoices and reports in a self-hosted WordPress workflow.

== Description ==

Lead to Cash by NimblePlugins is a self-hosted workflow for service businesses that want to manage the path from enquiry to invoice inside WordPress.

https://youtu.be/JbFvNNL2Wfo

Most small service businesses run on a contact form, a spreadsheet, a folder of PDF files and an accounting program that first hears about a job once it is over. Lead to Cash replaces the middle of that chain. An enquiry arrives, becomes a quote, the quote becomes a job, the job becomes an invoice, and the invoice is followed until it is paid - in one place, on your own server, with the history of every step kept beside the record it belongs to.

It is not a set of custom post types with an admin screen in front. Lead to Cash creates its own database tables and runs as a private single-page app on your site, opened from the WordPress admin menu and reachable only by the users you give access to. The working day happens in that app; the WordPress admin is where you configure it.

= From enquiry to paid invoice =

**Enquiries.** New enquiries are listed as they arrive, with the source they came from, the owner responsible, the status, and the next action with a date on it. Actions whose date has passed are raised on the dashboard before you start, so nothing waits quietly. Enquiries that come in by phone are written straight into the same list, and a second enquiry on a contact who already has one open is flagged before it is saved.

**Customers.** Each contact has a single record: details, the enquiries behind them, their documents, what they currently owe, and the activity history beside it. A Danish CVR number or a European VAT number can be looked up, so the registered name and address are filled in for you.

**Quotes.** A quote is written with line items, an introduction and your own terms attached, produced as a PDF and emailed to the customer from the site. Every quote carries its value and its expiry date, so the pipeline shows what is genuinely still open rather than everything ever sent.

**Jobs.** An accepted quote becomes a job with an owner, a deadline, a priority and an economy of its own. Finished work moves to a completed list that stays searchable, with the invoices raised against it linked from the job.

**Invoices.** Invoices are produced as PDF documents with your payment terms and, if you use one, a payment QR code. An invoice runs from draft to paid and keeps track of partial payments, credit notes and what is overdue - and it remembers which job it came from.

**Reports and audit log.** The reports cover enquiries received, win rate, what was quoted, what was invoiced, what was paid, and how long payment actually took. The audit log records every change: who made it, when, and what it touched.

= What the free plugin includes =

* Enquiries and manual lead creation
* Customers
* Quotes and PDF documents
* Jobs and completed work
* Invoices and payment tracking
* Standard reports and an audit log
* In-app notifications
* Search and export tools
* Local encryption of sensitive fields
* WordPress personal-data export and erasure integration
* English as the default product language
* Danish language and economic defaults
* A searchable Help & FAQ centre in English and Danish
* Lead to Cash user administration in WordPress
* Scheduled backups of Lead to Cash data, kept on the server, with restore and import of a saved backup file

= Users and access =

Whether a person may open Lead to Cash at all is a WordPress capability, carried by a dedicated "Lead to Cash operator" role that the plugin adds. What they may do once inside is a separate setting with three levels - User, Consultant and Admin - so an administrator of the website is not automatically an administrator of the business data. Both are managed from the WordPress admin.

= Your data stays on your server =

Lead to Cash stores everything in its own tables in your WordPress database, and keeps its backups there as well. Sensitive contact and activity fields are encrypted locally with an installation key that is never sent anywhere, and you can define that key in wp-config.php so that a copy of the database on its own cannot decrypt your customer data.

The plugin never contacts NimblePlugins, sends no analytics and has no telemetry. It reaches the internet only when a user asks for something that needs it - a CVR or VAT lookup, or a logo or QR image given as a web address. Each case is listed under External services below.

It also plugs into WordPress's own Export Personal Data and Erase Personal Data tools, and it can remove every trace of itself on uninstall if you turn that option on.

= English and Danish =

English is the product language. Danish is translated throughout, and choosing it also switches the economic defaults: DKK, 25% VAT, CVR labels and Danish document prefixes. Documents that are already saved keep the values they were written with. A searchable Help & FAQ centre is built in, in both languages.

= No licence, no account, no time limit =

The free plugin is complete on its own. There is no licence check, no account requirement, no feature that expires and no upsell in the middle of the workflow. A product key applies only to the separately installed Lead to Cash Pro add-on, whose code is not part of this plugin.

Product information: https://nimbleplugins.com/lead-to-cash/

== Installation ==

1. Install the ZIP through Plugins > Add New > Upload Plugin, or upload the `nimble-lead-to-cash` folder to `/wp-content/plugins/`.
2. Activate Lead to Cash by NimblePlugins.
3. Open Lead to Cash in the WordPress admin menu.
4. Configure language and company settings.
5. Open the private Lead to Cash app from the admin menu.

== Frequently Asked Questions ==

= Is Pro required? =

No. The workflow for enquiries, customers, quotes, jobs, invoices, reports and exports is complete on its own.

= Where is customer data stored? =

In dedicated tables in the site's WordPress database. Sensitive contact and activity fields are encrypted with a local installation key.

= Does the Free plugin send telemetry? =

No. Lead to Cash sends no analytics or telemetry.

= Where is the encryption key stored? =

Sensitive fields are encrypted locally with a key that is never sent anywhere. The key is read from the constant NIMBLE_LTC_ENCRYPTION_KEY_B64 in wp-config.php if you define one, and otherwise from an option in the database.

Defining it in wp-config.php is recommended. It keeps the key out of the database, so a database copy on its own — a support export, a shared dump, or a vulnerability in another plugin — cannot decrypt your customer data. Lead to Cash > Overview shows the exact line to add and can remove the database copy once it is in place.

= Does the plugin contact an external service? =

Only when you use a feature that needs one: the VAT-number lookup, or a logo or QR image you point at by web address. Nothing is sent to NimblePlugins, and nothing is sent at all until a user asks for it. Backups stay on this server. See External services for the details.

= What happens if I deactivate the plugin? =

Data is preserved. Deactivation does not remove customer or pipeline data.

= Can I delete all plugin data on uninstall? =

Yes. This is opt-in under Lead to Cash settings. If enabled before uninstalling Free, plugin-owned database tables, settings, private storage, local backups and the encryption key are removed. Leave the option disabled to preserve records.

= Can I export or erase personal data? =

Yes. The plugin integrates with WordPress Tools > Export Personal Data and Erase Personal Data.

= What changes when Danish is selected? =

New documents use Danish defaults such as DKK, 25% VAT, CVR labels and Danish document prefixes. Existing saved documents keep their historical values.

== External services ==

Lead to Cash runs on your own server and never contacts NimblePlugins. It contacts the services below, and only for the feature named.

= Danish company register, CVR (only when a user looks up a CVR number) =

When a user enters a Danish CVR number on a customer card and asks for the details, the eight-digit number is sent to cvrapi.dk to fetch the registered company name and address. The request also carries this site's host name in the User-Agent header, because cvrapi.dk rejects anonymous calls. Nothing else is sent, and no customer data leaves the site. An answer is cached for twelve hours, so looking the same number up again does not call out again.

Service: https://cvrapi.dk/ - Terms: https://cvrapi.dk/terms - What data they hold and why: https://cvrapi.dk/help

= VAT-number lookup (only when a user clicks it) =

When a user looks up a customer's VAT number, the country code and the number are sent to the European Commission's VIES service (ec.europa.eu) to fetch the registered company name and address. Nothing else is sent. Service: https://ec.europa.eu/taxation_customs/vies/ - Legal notice: https://commission.europa.eu/legal-notice_en - Privacy: https://commission.europa.eu/privacy-policy-websites-managed-european-commission_en

= Logo and payment QR image =

If the company logo or payment QR code is given as a web address, Lead to Cash downloads that image to place it in PDF documents. Only the address you enter is requested, and nothing about your data is sent. Normally this is an image in your own media library.

= Backup destinations (only with the separate Pro add-on) =

Lead to Cash takes backups and keeps them on this server. Sending a copy somewhere else is what Pro adds: Pro registers the destinations, and without Pro there are none, so a backup stays where it was made.

This package does contain the Dropbox client class, because Pro builds on it rather than carrying its own copy. It is never reached without Pro: every path to it runs through a destination, and no destination exists until Pro registers one.

With Pro installed and a destination configured, the backup archive is uploaded to the destination you chose, each time a backup runs. The archive contains all Lead to Cash data, so choose a destination you would trust with the database itself.

Dropbox: https://www.dropbox.com/ - Terms: https://www.dropbox.com/terms - Privacy: https://www.dropbox.com/privacy

Google Drive: https://www.google.com/drive/ - Terms: https://policies.google.com/terms - Privacy: https://policies.google.com/privacy

OneDrive and SharePoint: https://www.microsoft.com/microsoft-365/onedrive - Terms: https://www.microsoft.com/servicesagreement - Privacy: https://www.microsoft.com/en-us/privacy/privacystatement

SFTP and webhook destinations go to an address you enter yourself; no third party is involved beyond the one you choose.

== Source code ==

Lead to Cash has no build step. The JavaScript and CSS shipped in frontend/ and admin/ are the source: written by hand, not generated, bundled or minified, and they are the same files the browser loads. There is nothing to un-minify, and there are no build tools to document.

== Privacy ==

Lead to Cash stores contact details, enquiry details, notes, document data and activity history in the local WordPress database. Sensitive fields are encrypted locally.

The plugin integrates with WordPress personal-data export and erasure tools. Site administrators remain responsible for defining suitable retention periods. Financial records may need to be retained under applicable bookkeeping rules.

Lead to Cash does not contact NimblePlugins. Backups sent to a destination contain all Lead to Cash data; choose a destination you would trust with the database itself.

== Screenshots ==

1. The dashboard: today's work, what is overdue and where money is waiting, on one screen.
2. The same screen in light mode. Each user picks the theme on their own device.
3. Enquiries as they arrive, with source, owner, status and the next step for each.
4. Actions that have passed their date are raised before you start: done, or moved to a new one.
5. Quotes from draft to sent, with value and expiry date on every line.
6. A quote being written: customer, addresses, introduction and line items.
7. The customer directory, with enquiries, invoices and outstanding amount per customer.
8. A customer record: details, figures, enquiries and documents, with the activity history beside it.
9. Jobs with owner, deadline, priority, economy and time booked.
10. Invoices from draft to paid, including credit notes and what is overdue.
11. An invoice with its lifecycle, payment terms and the actions it allows.
12. Completed jobs, newest first, with the invoices linked to them.
13. Reports: enquiries, win rate, what was quoted, invoiced and paid, and how long payment took.
14. The audit log: every change, who made it and what it touched.
15. Plugin settings in wp-admin: language, currency, VAT and what happens on uninstall.
16. First run: a short setup that asks only for the choices needed from day one.

== Changelog ==

= 1.51.6 =
* **One broken character no longer costs the whole message.** WordPress's own
  text cleaners throw away the entire string - not the unreadable byte, the
  string - the moment the text is not valid UTF-8, and the subject, the
  description and the internal note all went through them. On 5 December 2026
  an enquiry therefore stood in the app with no message at all, while the full
  text sat untouched in the form plugin's own log. The text is now repaired
  before it is cleaned, so it loses at most the bytes nobody could read
  anyway.
* A text that was never broken passes through unchanged, emoji included. Emoji
  are valid UTF-8 and were never the problem in themselves.

= 1.51.5 =
* **Both figures now stand in the quote list.** The amount excluding VAT is
  the large one - it is what the sum under the table and the report are
  counted in - and the VAT-inclusive amount sits under it in small type,
  because that is the price the customer rings about.
* The small line appears only when there is a difference. A quote with no VAT,
  or one recorded before the subtotal was stored, would otherwise show the
  same figure twice - and in the second case with "incl. VAT" under an amount
  nobody can tell is with or without.

= 1.51.4 =
* **The quote list now shows the amount excluding VAT.** The Total column
  read the VAT-inclusive figure while the sum directly beneath the same table
  added up the amounts excluding VAT and called itself "Total value (excl.
  VAT)". Two numbers about the same quotes, side by side, that could never
  agree. The report has always counted excluding VAT, so it was the list that
  stood alone. The column is now labelled "Total excl. VAT" so nobody has to
  guess which one they are looking at.
* A quote recorded before the subtotal was stored still shows its old figure
  rather than nothing, and a quote of 0.00 shows 0.00 rather than the VAT.
* The invoice list is untouched: an invoice total is the amount the customer
  owes, and that includes VAT.

= 1.51.3 =
* **The date a quote was answered can now be corrected.** Marking a quote won
  stamped the moment the button was pressed, but the customer usually replied
  days earlier, and that is the date the month is counted on. The quote now
  takes a decision date of its own, set by hand after the quote went out. It
  is written to the quote's own column, never to the snapshot or the letter,
  so it cannot reach the customer. It is refused before the quote was sent,
  in the future, and on anything that has not been answered yet.

= 1.51.2 =
* `storeBytes()` takes whether the document goes out with the quote. It always
  set the flag, and `setIncluded()` only takes drafts - so a document attached
  to a row that is already won could not be held back. The customer's own
  acceptance is such a document: it is evidence, not something to send him.

= 1.51.1 =
* A quote document may now be a raw email (`message/rfc822`, `.eml`). A quote
  accepted in a mail has its evidence in that mail and nowhere else, and the
  sender, the date and the Message-ID only survive in the original. Documents
  still go out only when "include on send" is set, so an attached reply from
  the customer is not sent back to him.

= 1.51.0 =
* **A quote that was sent from outside the app can be recorded afterwards.**
  Years of quotes were written in a word processor and sent from a mail
  client, so the quote page stood empty and the win rate was worked out on
  nothing. A quote can now be written in after the fact with its own dates,
  its own number and its own outcome - sent, won, lost or expired - without a
  mail going anywhere: the customer has had the letter for months. The
  enquiry and the customer are left exactly as they stand, because they
  already say how the case ended, and the quote records where the letter came
  from, so nobody later has to guess whether a row was typed from memory.
* **The letter the customer received can be attached as it is.** A document
  can now be filed on a quote from bytes rather than from a browser upload,
  which is what it takes to attach a PDF out of an archive. A quote redrawn
  from lines somebody typed is not the same letter, and in a dispute that is
  the difference that matters.

= 1.50.10 =
* **A lost case is a lost case.** An intake medium an add-on has marked as
  not-a-sale is left out of the sales figures - but once a person has set the
  enquiry to won or lost, it counts again. Somebody looked at it and said how
  it ended, and that outweighs a machine's guess about what the call was
  about. "This was never a customer" still has its own status and is still
  left out for good. Before, the list could say 14 lost and the report 13.
* **An empty estimate no longer reads as nought kroner.** In the list behind
  "Estimated quote value" an enquiry with no estimate showed "0.00", which
  reads as work that is worth nothing. It now says "Not set". The total is
  untouched.

= 1.50.9 =
* **The figures above the quote list are cards again.** The four counters were
  plain text in a row because the markup never carried the class the rest of
  the app uses for them, so they read as a sentence instead of as figures.
  The Pro figures are in Lead to Cash Pro 1.53.9.

= 1.50.8 =
* **The enquiry page shows what the quotes out there are worth.** The card
  next to "Quote sent" counted them; it did not say whether they were ten
  small ones or ten large. A fifth card now adds up the estimated value of
  every enquiry at that status, and opening it lists them one by one with
  their own figure, so the parts can be checked against the total. The amount
  comes from the server, which can add up the enquiries the list did not
  load, and falls back to the loaded ones exactly as the counters do.

= 1.50.7 =
* **Even spacing between the blocks in the quote dialog.** The fields stand
  in several grids one after another - and "Owner" stands alone in its own,
  because the rest of that grid only belongs to a quote with a document. Two
  grids in a row have no spacing between them: measured, one ended at exactly
  the pixel where the next began, so the "Owner" heading sat flush against
  the field above it. The same went for "Message to the customer" and the
  documents section. The rule now applies to the blocks rather than to
  individual fields, so a new section in the dialog has the spacing from the
  start.
= 1.50.6 =
* **More air above "Message to the customer".** It stands outside the grid
  above it, so there was no grid gap between the last field up there and this
  heading: the two sat flush against each other, and the heading might as
  well have belonged to the field above.
= 1.50.5 =
* **The quote title field sat below its own heading.** A label is itself a
  grid of two rows, heading and field, and it stretches over the whole height
  of the row it is in. The customer field beside it holds two controls and
  made the row tall, so the title field was pulled down and made taller than
  every other field. It only appeared now, because the field that used to
  stand there was the linked enquiry, which is hidden.
* **The upload button had an arrow that was not an arrow.** It was written as
  the CSS escape for an upward-pointing character and was read as a control
  character on its way into the file, so the button carried a replacement box
  and two digits in front of the text. The arrow is gone; the button is still
  the primary one with the full word on it.
= 1.50.4 =
* **The quote title is no longer required.** It was required by the field and
  again by the final check before sending, and that held back a quote that
  was missing nothing else: when the quote IS the attached files, the matter
  is stated in the file, and the title repeats something the customer can
  already read. The quote number is what identifies a quote - in the list, in
  the email subject and to the customer - and that is always there.
* **The quote number can be typed by hand.** It was always assigned by the
  house at the moment of sending, which works as long as the quote is born
  here. A quote written and numbered somewhere else now keeps its own number,
  and that number is what the email subject picks up. Leave the field empty
  and it is still assigned on sending, as before. A number already used by
  another quote is refused with a message that says so, and a hand-typed
  number is left alone if the send fails - only a number the house took from
  the queue goes back into it.
* **The upload button on the quote is the primary button.** It was a small
  outlined "Upload" beside the heading, and it could be missed - on a quote
  where the file IS the quote, it is the most important button in the dialog.
* **"Linked enquiry" was shown twice in the same row.** The label is gone;
  the quote is still tied to the enquiry, which is what moves the enquiry on
  to quote drafting.
= 1.50.3 =
* **The job list opens on Active, not Planned.** A job vanished from the
  screen the moment it was started: the list only showed Planned, and the
  filter never said so, because nobody reads a dropdown they have not
  touched. Active is the three open statuses together, so a job leaves the
  list when it is completed or cancelled, not when work begins on it.
* **The work address is required on the customer, and carried to the job.**
  It stands above phone and email on the customer card, because it is the
  field everything else is built on, and a new job on that customer is
  created with it already filled in. An address typed on the job itself is
  left alone, also when the customer is changed.
* **A telephone number is stored as digits, and found as digits.** The
  numbers were written the way they are read aloud, so the search field
  compared "11 22 33 44" against 11223344 and found nothing - and the three
  customers who had a space or a country code in the field could not be found
  on their bare digits at all. The field now takes digits only, the search
  compares digits against digits from four of them upwards, and the numbers
  already stored are read back joined without anything having to migrate
  them. A leading + survives, because it is what tells a foreign number from
  a Danish one.
* **Every search field now works the same way.** They had a rule each,
  written at different times, and they could do different things: one found
  a telephone number, another did not, and a third wanted the words in the
  same order as the heading. You cannot tell by looking at a search box what
  it can do, so there is one rule now, and every field uses it. The words may
  come in any order, so "milling frank" finds what "frank milling" finds.
  Spelling is forgiving: "soeren", "soren" and "Søren" are the same man, and
  so are "Rene" and "René". A telephone number is found on its digits however
  it was written - including on the job, quote and completed lists, which
  carry the customer's name but not the number, and now look it up.

= 1.49.0 =
* **An invoice can be attached to its job after it has been finalised.** An
  invoice raised from the customer rather than from the job could never be
  linked afterwards: the field was locked along with the amounts the moment
  the invoice left draft. The job then went on showing no economy for work
  that had been paid for, and so did the reports. "Linked job" now stays open
  on finalised, sent and paid invoices, and saves on its own. The job must
  belong to the same customer as the invoice; the amounts, the lines and the
  invoice document are untouched, and the change is written to the audit log.

= 1.48.1 =
* **Fixed: the job dialog would not open, and the customer figures were
  blank.** The customer screen counted jobs using a name that was never
  declared, so the whole customer load failed with a script error. Opening a
  job waits for that load, so the job dialog stayed shut with nothing on
  screen to say why. Both work again.

= 1.48.0 =
* **The money charts have a value axis on the left.** 0, 50k, 100k, 150k,
  200k - the step is picked so it is a figure you can read without counting,
  and the scale follows the numbers. The exact amount is no longer written on
  every point, where twelve amounts covered the very line you came to look at;
  rest the pointer on a point and it says the month and the amount.
* Enquiries and time-to-pay keep their figure on the point. They are short,
  and with two curves on top of each other a shared axis cannot say which
  curve a point belongs to - so the tooltip there names the curve.

= 1.47.3 =
* The three explaining notes under the charts are gone - under Over time,
  under Won per month and under Time to pay.

= 1.47.2 =
* Air between two curves in the same card. The second heading sat pressed
  against the note under the first, and the two charts ran together into one.

= 1.47.1 =
* **Every month is written under its own point.** Before, only the first and
  the last label stood there - 2026-01 on the left, 2026-12 on the right, and
  everything between had to be counted. The month number alone, because the
  full date twelve times does not fit; the year sits under the first point and
  under each new January.
* The time-to-pay chart has its heading back, next to its own curve rather
  than at the top of the card.

= 1.47.0 =
* **The curves show the period you pick.** Every month between the two dates,
  including the ones with nothing in them - a month without business is a
  fact, not a gap. Before, each curve stood on its own months: enquiries on
  August to October, revenue on September to October, won on the whole year.
  Three curves where the same horizontal position meant three different
  months could not be held up against each other.
* The month in progress is on the curves too. It is left out of the figures
  above them, where comparing an unfinished month with a whole one does
  damage, but a month missing from the middle of a year looks like a fault.
* Won per month now lives in the same card as the time-to-pay curve rather
  than a card of its own.
* The months are capped at five years - not a judgement about what is
  interesting, but a guard: each month costs its own round of the value
  calculation. If it ever bites, the screen says so instead of quietly
  showing less than was asked for.

= 1.46.0 =
* **Won per month, as a curve.** Revenue per month says what has been
  invoiced, and that always lags: a case won in November becomes money in
  December or January. This is the same business seen from the other end, and
  it sits above the payment-time chart.
* The amount carries the count. Half a million on one case and half a million
  on ten are two very different months, and an amount on its own cannot tell
  them apart.
* It is worked out by the same calculation as the won-value card, called once
  per month - slower than a sum over a table, and the only thing that keeps
  the curve and the card agreeing the next time the rule is corrected. That
  has already been the expensive mistake in this report three times.

= 1.45.2 =
* The delete warning's figure was measured in the live app and came back
  empty. The lists it counts from load only when their own page is opened, and
  an enquiry can be deleted without anyone having been near Jobs - so it
  counted on nothing and said nothing, in exactly the case the sentence exists
  for. They are now fetched first, and a fetch that fails leaves the warning
  as it always was rather than blocking the delete.

= 1.45.1 =
* **The delete warning says what it costs.** It already said that linked
  quotes, jobs and invoices "lose their link to the enquiry", which sounds
  harmless. What actually happened was that a job worth 20,400 kr. dropped out
  of the won value without a word, because there was no longer an enquiry to
  put the amount on - and it was only noticed because somebody wondered about
  a card. The choice is the same; the price is now on the screen while it is
  made.

= 1.45.0 =
* **A job with no budget is worth the time logged on it.** The report asked
  for the budget alone, so a won enquiry stood as "not priced yet" while the
  jobs list showed the same job at 2,823.33 kr. The rule lives in one place -
  the budget wins, and the hourly rate steps in where there is no budget - and
  the report now reads it instead of keeping its own copy.
* It is labelled for what it is. "Job budget" on a figure worked out from time
  logged claims an agreement that does not exist, and the card is the only
  place anyone can see where the figure comes from.
* Time logged is billed, so it counts - but it can be part of a larger
  estimate, and then the estimate is the case and the hours a piece of it. A
  budget still wins over an estimate, larger or not: it is a price somebody
  talked about.

= 1.44.1 =
* The second place the same sum is worked out now follows the same rule. The
  known-value figure still took the invoice over the agreed amount, so the
  report answered 129,788 and 141,888 for one month depending on which field
  was read. One rule, one answer.

= 1.44.0 =
* Won value is now what the case was won for, not what has been invoiced so
  far. The card says "Won value", not "Invoiced value": a case agreed at
  16,000 and invoiced with 4,000 up to now is won at 16,000 - the remaining
  12,000 are not lost, they simply have not been billed yet, and they stand
  on their own under what is left to invoice. The invoice wins only when
  more has been invoiced than was agreed, which is what extra work looks
  like.
* Fixed: the decision date did not follow the received date. A case written
  down afterwards as already won gets its won date set to the day it came in
  - there is nothing else to set it to. Correct the received date later and
  the two drifted apart: the enquiry counted in one month and the win in
  another, which left a month with no enquiries at all and sixteen thousand
  kroner won. The date now follows, but only where it was never anything
  else than the received date; a date set by an actual status change is a
  fact of its own and is left alone.

= 1.43.3 =
* Fixed: the front page and the report gave two different figures for won
  value in the same month - 141,888 against 129,788 kroner here. The front
  page passed the credit-note exclusion without the invoice table's alias,
  and in a query where invoices and jobs are both present a bare "id" is
  ambiguous: the database refused it, the invoice lookup came back empty,
  and every enquiry fell back to its job budget. Two invoiced cases were
  therefore counted at 16,000 and 3,180 instead of 4,000 and 3,080. The
  fault could only appear once a credit note existed - until the first one
  was written, the exclusion was an empty string and everything was right.
* And the ones won without a value are now in the list. The count included
  them and the list did not, so it read "8 enquiries" above seven lines. A
  case with no invoice, quote, job budget or estimate contributes nothing -
  but it has been won, and it is shown as "not priced yet".

= 1.43.2 =
* A sent quote can now be cancelled. One sent to the wrong person, with the
  wrong price, or as a test is neither won, lost nor expired - and calling it
  one of those is what makes the report lie. A cancelled quote stays as
  history, because the email did leave the building, but it counts nowhere:
  not in the number of quotes and not in their total. It can be cancelled
  after being marked won or lost too, because the mistake is usually found
  the next day, and it cannot be undone - so the screen asks first.

= 1.43.1 =
* Fixed: a quote whose type is "attached files only" could not be sent at all.
  That kind of quote has no lines - the price is in the drawing or the letter
  that is attached - but the last check before sending still demanded at least
  one line and a positive total. The error only appeared on the send, and it
  named something other than what was wrong. The attachment itself is still
  required, by the send, which is the only place that can know.

= 1.43.0 =
* The responsible person on a customer can now be set from the customer card.
  It is read from the customer's enquiries and jobs, so setting it there sets
  it on all of them - and the screen asks first, because responsibility also
  decides who can see the records.

= 1.42.1 =
* Fixed: the note field on the customer card did nothing. It sat inside the
  customer form, and a form inside a form does not survive the browser's
  parser - the field was drawn, the button was drawn, and the click went
  nowhere.

= 1.42.0 =
* An internal note can be written on the customer, not only on the enquiry.
  A won enquiry leaves the screen; what is agreed afterwards now has a place
  to go, and it lands in the same activity history as everything else.

= 1.41.0 =
* Actions that have already happened can be registered as they are - a phone
  call taken is logged as completed the moment it is saved, instead of being
  entered as something planned and then ticked off.
* The customer card can record an action itself. A call about an existing job
  no longer has to be written on the enquiry behind it.

= 1.40.2 =
* The curves carry their numbers now, so you can see what is being measured.

= 1.40.1 =
* Enquiries, revenue and time to pay are now drawn as curves, not just
  summed up as figures.

= 1.40.0 =
* New in the report: whether enquiries and revenue are rising, the average
  invoiced per month, and how long customers take to pay by method, month by
  month.

= 1.39.4 =
* Work with no won enquiry behind it is now actually counted. The attempt in
  1.39.1 sat in a loop those rows never reach.

= 1.39.3 =
* The report no longer leaves half a page empty. The channel table gets its
  own full-width row, and the three small cards share one.

= 1.39.2 =
* The source bars now sit inside the value card, and the prose around both is
  gone. The numbers say it.

= 1.39.1 =
* Work with no enquiry behind it is counted instead of dropped.
* A value set on an enquiry now follows it onto the job, so it does not
  disappear the moment the work becomes a real job.

= 1.39.0 =
* New in the report: what each channel is worth, how long a sale takes, how
  fast new enquiries are answered, and how much comes from customers who have
  bought before.

= 1.38.7 =
* "Expected" on the job screen is what is left to invoice, so it adds up with
  "Invoiced" instead of containing it. The row still shows the agreed total.

= 1.38.6 =
* Two cards said "not invoiced" about a figure that is the budget minus what
  has been invoiced. They are now called what they are: left to invoice.
* The job count beside the figure now covers the same jobs the amount does.

= 1.38.5 =
* "Expected" dropped a job completely as soon as one invoice was raised on it,
  even when most of the agreed amount was still to come. It now counts what is
  left: the budget minus what has been invoiced.
* Finishing or cancelling a job lets the rest fall away, so what was actually
  invoiced is what stands.

= 1.38.4 =
* "Agreed, nothing invoiced yet" now counts jobs, not enquiries. A job with an
  agreed amount counts whether or not an enquiry sits behind it.

= 1.38.3 =
* An enquiry written down as already won now records when it was won. Without
  that date it was invisible in every figure that asks what came in during a
  period - along with its jobs, quotes and invoices.

= 1.38.2 =
* The report had two figures both called "invoiced" that disagreed. They are
  now one figure, counted once: the invoicing for the period.
* Only one average is left beside it, and it divides that same figure by the
  invoices it is made of.

= 1.38.1 =
* The report's sources are now a fixed set of categories instead of one row
  per combination: Phone, Google SEO, Google Ads, Meta SEO, Meta Ads,
  Referral, Bing SEO, Unknown SEO, and Other for everything else.
* A form is no longer a source of its own. It only says how someone wrote to
  you, not where they came from, so those enquiries count as unknown.

= 1.38.0 =
* The report no longer counts archived enquiries. The list and the front page
  have always left them out, so the two could not be compared.
* Archive a won enquiry and that month's won figure now falls with it. Take it
  back out of the archive and the figure returns.

= 1.37.99 =
* Every list filter now shows how many rows each choice would give, counted
  with whatever else is switched on, so the number always matches the list
  you get. Enquiries, customers, quotes, jobs and invoices.
* Fixes the enquiry source filter: Manual, Phone, Website and Referral never
  matched anything, so choosing one emptied the list.

= 1.37.98 =
* An enquiry from a paid click is now labelled as one even when it arrived
  through a form. It was counted under the form's own name, where there was
  no way to see it had been paid for.

= 1.37.97 =
* The enquiry bars now also show what was lost. Green is won, red is lost and
  blue is still open. The bar is as long as the number it stands for, so the
  three parts are the whole of it.

= 1.37.96 =
* The enquiry bars now show how many of the enquiries were won. The bar is
  still as long as the number it stands for; the green part is the share that
  became a customer, and the blue part is the rest. It applies to enquiries by
  source, month by month and week by week.
* The green share counts enquiries received in that period and won since, not
  enquiries won in it. The most recent weeks therefore have little green: those
  cases have not been decided yet.

= 1.37.95 =
* Fixes a leak introduced in 1.37.94: total outstanding, overdue invoices and
  won value this month were not narrowed for an assigned user, because they
  are read in two other classes than the overview's own. Both are narrowed
  now, which also covers the customer list and the invoice screen.
* Adds a check that calls the overview and the report as a user with no
  assignments and requires every figure to be zero.

= 1.37.94 =
* An assigned user now gets their own overview and report, built from the
  records they have been assigned rather than from the company-wide figures
  with parts removed. Sections that mean nothing on a handful of records are
  left out rather than shown as zeros, and the download matches the screen.
* An assigned user can no longer delete documents, job visits, an enquiry's
  next action, quote documents or calendar entries. Those routes sat behind
  the same permission as editing, and two of them deleted on a public id
  without checking the assignment at all.
* Permissions are now held as data rather than as role names spread through
  the code. A role that cannot be identified gets the most closed set.

= 1.37.93 =
* An enquiry whose channel could not be determined is now recorded as unknown
  rather than as the form it arrived through. A form name looks like a channel
  in the report, so a gap filed under it is never noticed: two paid search
  clicks had been sitting under the contact form, and the paid figure was
  half of what it should have been. Unknown does not look like a channel.
* Where the channel is unknown but the medium is not, the medium is shown
  beside it - unknown with a paid click reads as paid. That is the one
  exception to splitting only the search engines, and it is the whole reason
  the change is worth making.
* Only forms are affected. A BBR lookup and the price calculator say something
  real about where an enquiry came from and keep their own source, and which
  form it was is kept in the form name as before.

= 1.37.92 =
* The direct source is called direct visit. It was briefly called direct
  email, and that was wrong: the value means the visitor arrived with no
  referrer - typed the address, a bookmark, a link that passes none - not that
  anybody sent an email. Every enquiry carrying it had in fact come through
  the contact form, so the list read "direct email" beside "enquiry via the
  contact form" and the two contradicted each other.

= 1.37.91 =
* The last source name that disagreed with itself. The report called it
  Hjemmeside and the picker called it Website, for the same stored value,
  because the Danish dictionary translated the word to itself. They agree now.

= 1.37.90 =
* The direct source is called direct email, where enquiries that arrive
  straight in the inbox belong. It is renamed in the report, on the enquiry
  list and in the source picker alike, because the same stored value under two
  names is what made the sources hard to read in the first place.
* Four choices in the source picker were left in English in a Danish
  interface - website, other search engine, direct and tracking declined. They
  are translated now.

= 1.37.89 =
* Created manually is no longer a choice when an enquiry is entered by hand.
  An enquiry came from somewhere, and "created manually" only says how it was
  typed in - it tells you nothing about where the work came from, and it sat in
  the report as a source of its own. A source must now be chosen. The option
  stays in the detail view, so a record that already carries it can be opened
  and saved without being quietly rewritten.

= 1.37.88 =
* The enquiry sources in the report are one list again. Every combination of
  source and medium had been given its own bar, and the list had grown to
  thirteen: Google stood in three places, and two bars held a single enquiry
  each. Only the search engines are now split, into SEO and Ads, because that
  is where the difference is worth money. Every other source stands as itself:
  a contact form filled in after an organic visit is still a contact form.
* One word for it. A search result was called SEO in one place and organic in
  another, for the same stored value. It is SEO everywhere now, and paid search
  is Ads, on the enquiry itself as well as in the report.

= 1.37.87 =
* A job can now carry an hourly rate. Where the job has no expected revenue,
  the registered time multiplied by that rate is what the job is worth, and it
  appears in the economy column instead of a dash. An expected revenue still
  wins where one is set: that is the price that was discussed, and a sum over
  hours worked does not push it aside. Where both exist, the amount the time
  comes to is shown underneath, so it can be read without doing the
  multiplication in your head. The report's job value total follows the same
  rule, from the same function, so the column and the total cannot disagree.

= 1.37.86 =
* The downloaded report now carries the figures the report screen shows. The
  five amounts at the top of the screen - quote value, job value, invoiced,
  paid and outstanding - were not in the file at all. The nearest row was
  called "Invoiced in total", but it counts something else: only what is
  attributed to an enquiry won inside the period. Open a file where the total
  is missing and that is the row you read as the total. The screen and the
  file now take all five from one place, so they cannot drift apart.

= 1.37.85 =
* Time logged on a job that you have not seen yet is now marked in green: the
  row in the job list, and inside the job the visit that carries the time. It
  is the same kind of mark as the blue one for an unseen row, and it is read
  the same way - here is something new. Opening the job clears the mark for
  that job alone; the other jobs keep theirs, because a visit is only seen by
  someone who opened the job it sits on. Registrations older than thirty days
  do not light up.

= 1.37.84 =
* The bell can now be narrowed to your own work. An administrator receives the
  work items for everyone - enquiries, quotes, jobs and invoices - so nothing
  goes unnoticed while a colleague is away. Where a single colleague owns every
  record, that is the whole list twice over, and the wide view can now be turned
  off per administrator. Operational failures and plugin updates stay with the
  administrator either way: they are the only ones who can act on them. The
  switch sits on the profile screen, which belongs to the Pro add-on; on its own
  the free plugin keeps the full view.

= 1.37.83 =
* The plugin page now describes the work instead of listing feature names: how
  an enquiry becomes a quote, a job and an invoice, where the data is kept, who
  can reach it, and what the free plugin covers on its own. No code changed.

= 1.37.82 =
* A notification added by an add-on can now be dismissed, as the filter's own
  documentation has always promised. The key guard demanded exactly 64 hex
  characters - the shape of this plugin's own sha256 keys - and silently
  discarded every other, so the button did nothing and there was nothing to
  look for.

= 1.37.81 =
* A file the system produces itself can now be filed against both the contact
  and the enquiry, as an uploaded file always could. And it is called a
  contact, not a customer: a quote usually goes to an enquiry that has not
  become a customer yet.

= 1.37.80 =
* A quote can now carry its own short message to the customer. It belongs on
  the quote rather than on the send: the moment of writing it is when you
  know what the files are, and it is the same sentence that should go along
  if the quote is sent again.

= 1.37.79 =
* A quote now records which of two kinds it is: one with a generated
  document, or one that is the attached files themselves. The choice belongs
  on the quote rather than on the send, because it decides which fields there
  is any point filling in at all.

= 1.37.78 =
* The company settings can now hold several named messages to send a quote
  with, not only one default. The default stays where it is and is still used
  when nothing else is chosen.
* The document store has gained a path for files the system produces itself,
  such as a reply read from the mailbox and kept as it arrived. Deliberately
  separate from the upload route: that route's list of accepted file types is
  a security boundary for what a user may hand over, and it should not be
  widened merely so the plugin can save something of its own.

= 1.37.77 =
* An enquiry's record now shows where it came from: the campaign and the
  landing page the visit started on. Both have been stored all along - the
  campaign in its own column, the full address in the enquiry's details - but
  neither was ever displayed, so there was no way to see which ad paid for an
  enquiry without digging through the form log.
* When the campaign field is empty, the campaign id is read from the landing
  page address instead. Google auto-tagging sends gclid and gad_campaignid,
  not utm_campaign, so for paid Google traffic the field stayed empty even
  though the id sat right beside it in the address. The line says plainly when
  the id was read from the address rather than written by someone.

= 1.37.76 =
* Overview now shows "Won value this month" in place of "Invoice drafts". The
  figure comes from the report's own calculation — the same ladder: invoice,
  else quote, else job budget, else estimate — read from one place, so
  Overview and Reports cannot end up stating different amounts under the same
  word.
* The card can be clicked and shows each won enquiry with the amount it
  contributes and where that amount comes from — invoice, quote, job budget
  or estimate. The rows are added up and checked against the total, so they
  cannot disagree. A row opens its own enquiry.

= 1.37.74 =
* "Add inspection" did nothing on a job that had not been saved yet. An
  inspection belongs to a job that exists, so the button hit an early return
  with no error and no message, and looked dead. It now saves the job first
  and opens the inspection afterwards, exactly as "Create invoice" in the
  same dialog has always done.
* The inspection dialog had no side padding — the fields sat flush against
  the edge — and was 1180px wide for seven fields. It now has padding and a
  width that fits what is in it.

= 1.37.72 =
* The duplicate warning on a hand-entered enquiry now also covers a contact who
  is not a customer yet. It only looked for an established customer before, so
  two identical enquiries on the same prospect could go in a day apart with
  nobody asked - and the duplicate only surfaced when the won enquiries were
  counted and the name appeared twice.
* The warning now says what it found. A contact with an enquiry under way is not
  "already a customer", and a message that does not fit gets clicked past
  unread.
* A contact whose enquiries are all lost or not relevant still raises no warning.
  That is new work, and a confirmation you always see catches nothing.

= 1.37.71 =
* The twelve key figures on Overview can now be clicked too. The cards keep
  their shape, the order can still be dragged, and a click on the drag handle
  opens nothing. Overview deliberately does not load the large lists, so the
  rows are fetched on the click and the dialog opens straight away.
* Where a card carries an amount, the rows are added up and compared with the
  figure. If they disagree, the dialog says so instead of looking right.
* The summary cards on Enquiries, Jobs and Invoices can now be clicked, as
  Customers could in the previous version. Each card opens a dialog with the
  population, the arithmetic and the rows behind it, and a row opens its own
  record.
* Each card now states what it was counted over. On Jobs the four status
  counts cover every job while Invoiced and Expected follow the filter and
  search on screen - two populations in the same row of cards. That was not
  written anywhere before.
* On Invoices the counts come from the server and the amounts from the whole
  invoice book, a customer kept out of the figures included. That is why
  Invoices and Customers show different amounts, and every single invoice can
  now be pointed at in the dialog.
* The "Credit notes" card has been removed from Invoices. "Credited" says the
  same thing about the same correction. The status filter still offers both,
  where they are two different lists.
* A clickable card, and the rows inside a dialog, were drawn as action
  buttons. They now use the card surface.

= 1.37.68 =
* The summary cards on Customers can be clicked. Each one opens a dialog that
  says what the figure is made of: the population it was counted over, how the
  amount is composed, and the rows behind it. A row opens its own record.
* "Total customer value" now shows its own arithmetic - invoiced plus job
  budget plus estimate - and says so out loud if the parts do not add up.
* "Customers" counts every contact while the money cards count only those in
  the figures. That difference was always there but could not be seen. The
  population is now stated on each card.
* The four other overviews follow.

= 1.37.67 =
* A job is now marked when its deadline is within a day, not only once it has
  passed. A deadline tomorrow morning is the one that can still be met; once
  it has gone by, the damage is done and the mark came too late.
* Overdue and due-within-24-hours share one mark. Both ask something of you
  today, and two kinds of mark would only have to be learned by heart. The
  menu badge now says what it counts.
* "Overdue" on the job list still counts only what has passed. The two answer
  different questions.

= 1.37.66 =
* The Clear button from 1.37.65 now covers every optional date field, not just
  a job's deadline: a quote's "Valid until", a recurrence's "Repeat until", a
  visit's "Planned" and "Carried out", an enquiry's "Received", and the
  MobilePay filter's from-date. The same trap sat on all of them.
* Fields that must have a value - invoice date, quote date, due date, start
  and end - get no button.
* Why it matters in each place: a quote with the wrong "Valid until" reads as
  expired for good, and an enquiry with the wrong "Received" is counted in the
  wrong month - "Received" is the date every weekly and monthly figure is
  built on.

= 1.37.65 =
* A job's deadline can be cleared again. A Clear button now sits beside the
  field whenever a deadline is set. The back end could always do it - an empty
  field means no deadline - but a datetime-local can only be emptied from the
  keyboard, and on a phone it opens a picker with no clear. A deadline set by
  accident could only be moved, never removed.
* That is not a small thing: the job is marked overdue and counted in the menu
  badge until the deadline passes - and a deadline set by accident has already
  passed, so the mark never went out.

= 1.37.64 =
* The VAT hint wrote the amount with two full stops - "2,765.00 kr.." -
  because the amount already ends in "kr." and the sentence added one more.

= 1.37.63 =
* A job's budget field now shows, as you type, what the amount comes to
  including VAT. The field is labelled "Expected revenue (excl. VAT)", but a
  quote states both figures side by side and the inclusive one can end up
  there. The mirror line shows the figure you did not type, so the mistake
  catches itself at once.
* When the amount ends in .25, .50 or .75 and divides evenly by the VAT rate,
  it is said out loud with a button that corrects it. Round numbers cannot be
  told apart - 20,000 can be either - so this is a hint and not a block.
* A budget with VAT in it stands 25 per cent too high in total customer value,
  and on an open job the larger of budget and invoiced counts, so the wrong
  figure wins.

= 1.37.62 =
* An active customer with no job at all can now be seen in the list. There is
  nothing to put the work on and nothing to budget, and an invoice can only be
  written straight on the customer - where neither the job list nor its figures
  will ever see it. Free marks the row; Pro, which has a job column, shows the
  zero in red inside white brackets.
* And opening such a customer's record asks whether a job should be created. A
  yes goes straight on to the job form with the customer filled in. It asks
  once per customer per session, not every time the record is opened.

= 1.37.61 =
* A part payment written directly on a job that is still running was counted
  twice, once as revenue and once as expectation. A job with a 20,000 budget
  and 16,000 invoiced read as 36,000. The offset only counted documents with no
  job on them; it now counts documents on an open job as well.
* Documents on a completed or cancelled job still do not offset anything. They
  paid for that job, and a closed job is worth only its invoice - letting them
  offset would eat another, open budget on the same enquiry.
* The fault arrived in 1.37.59 with the new value rule and could only affect an
  open job that had an invoice on it.

= 1.37.60 =
* The customer list scrolled sideways. Phone and email now sit under the name
  instead of in a column of their own, so a whole row fits without pushing it
  about. The table needed 1545 px and had 1402.
* The "Value per won enquiry" card said "no invoice, quote or budget" about
  eleven enquiries - but two of them had an estimate written on them, and that
  estimate shows its amount on the customer list and counts towards total
  customer value. Those two now have a tile of their own, "Estimate only", so
  the number reads nine. The two categories sum to the old one.

= 1.37.59 =
* The customer list now shows what a customer is worth in total: what has been
  invoiced plus what is still waiting. There is a "Total" column per customer
  and a total row underneath, and that row does not follow the filter - every
  customer counted in the figures is in it, whoever you are looking at. The
  estimated amount is split by where it comes from: job budget and the estimate
  written on the enquiry, each on its own.
* What counts as uninvoiced value now follows one rule, the same everywhere. A
  completed job is worth only its invoice; an open job the larger of its budget
  and what has been invoiced; a cancelled job nothing. Where the enquiry has no
  job at all, its estimate follows the same rule. A completed customer counts
  only what has been invoiced.
* Before, an open job's budget disappeared entirely as soon as a single invoice
  touched the enquiry - even when that invoice was for something else - and an
  invoice written on the enquiry could have the same work counted both as
  revenue and as expectation. The report's job value and the customer list
  could not be reconciled with each other.
* Four things are no longer possible: creating an invoice from an enquiry,
  adding a job to a completed customer, invoicing a completed job, and
  completing a customer that still has open jobs. The last three ask you to
  reopen the customer or the job first, and say so. Completing a customer with
  open jobs used to be a question you could answer yes to.
* The job list's "Expected" no longer counts the budget on a cancelled job.

= 1.37.58 =
* An unread notification now shows in the browser tab itself. The bell inside
  the app can only be read while you are looking at the app, and a message is
  worth the most when you are doing something else. The tab title now carries
  the count - "(2) Lead to Cash" - and the tab icon carries a red badge with
  the same number.
* When the app is installed on the machine, the application icon's own badge
  is set as well. All three follow the same number as the bell, and they fail
  independently: if the icon cannot be redrawn, the count still stands in the
  title.
* The app stopped asking for notifications as soon as the tab was hidden. That
  is exactly the case the badge exists for, so it keeps asking now.

= 1.37.57 =
* Et tal i menuen peger nu paa sine egne raekker. Henvendelser, Kunder,
  Opgaver, Fakturaer og Afsluttede kan alle vise et tal, men det sagde kun hvor
  mange - ikke hvilke, og den ene opgave bag et 1-tal skulle findes i hovedet.
  De raekker, tallet er talt paa, faar nu en blaa markering i listen.
* Markeringen kommer fra serveren sammen med tallet, saa badgen og listen ikke
  kan blive uenige: det er de samme raekker begge veje. Aabner man et afsnit,
  hvor tallet slukkes ved at se det - Kunder og Afsluttede - bliver markeringen
  staaende besoeget ud, saa man naar at se hvad der var nyt.
* Tallet ved Kunder taeller nu kunder i stedet for vundne henvendelser. Vandt
  en kunde to henvendelser siden sidst, sagde det to om en liste, der kun havde
  en enkelt raekke at vise for det.

= 1.37.56 =
* En afsluttet kunde uden nogen oekonomi er nu maerket i kundelisten. Det er
  seks nuller i traek - ingen opgave, ingen faktura, intet faktureret, intet
  anslaaet, intet udestaaende - som ellers skulle laegges sammen i hovedet for
  hver raekke. Den er enten aldrig blevet til noget eller lukket for tidligt,
  og begge dele er vaerd at faa oeje paa.
* En sletning er markeret med roedt i loggen. Resultatfeltet siger kun om
  handlingen lykkedes, ikke hvor meget den fjernede, saa en vellykket sletning
  saa ud som enhver anden linje. Det gaelder enhver sletning, ikke kun kunder:
  det er handlingen, der ikke kan fortrydes.

= 1.37.55 =
* Adressen en faktura sendes til kan rettes, ogsaa efter at den er sendt. En
  faktura baerer sin egen kopi af kunden, taget da den blev dannet, og den kopi
  var laast sammen med belob og linjer. Var adressen tastet forkert, kunne
  fakturaen derfor aldrig naa kunden: at rette kundekortet hjalp ikke, for
  fakturaen laeser sin egen kopi, og den eneste vej uden om var at taste
  adressen ind i haanden i sende-dialogen hver eneste gang. Nu rettes den paa
  fakturaen, og aendringen staar i fakturaens forlob med foer og efter. Belob,
  linjer, navn og fakturaadresse er fortsat laaste - det er hele grunden til at
  en sendt faktura er laast.

= 1.37.54 =
* 1.37.53 tog hele sitet ned, hvis Pro var aeldre end Free. AuditTrail fik en
  paakraevet fjerde parameter, men Pro booter sin egen kopi af den klasse og
  kaldte fortsat med tre. Parameteren er nu valgfri, saa en aeldre Pro ikke
  kan vaelte Free igen.

= 1.37.53 =
* Loggen skrev "AEndrede opgave" uden at sige hvilken. Navnet paa det beroerte
  element gemmes nu, naar handlingen sker - opgavenummer, titel og kunde - og
  vises i loggen. At slaa det op bagefter ville efterlade netop sletningerne
  uden navn, for der findes raekken ikke mere.
* Slettes en henvendelse, en kunde eller en opgave helt, staar det nu i loggen
  med navnet paa det, der blev slettet.
* Over halvdelen af loggen var brugerflade-husholdning: markering af badges som
  set, aabning af dagens overblik, laesning af notifikationer. Det logges ikke
  laengere. Kun handlinger paa forretningsdata.
* Titler og emner ligger krypteret og blev aldrig sammenlignet, saa loggen
  kunne kun sige at titlen "blev angivet". De laeses nu, saa aendringen staar
  med foer og efter.
* Feltnavne blev filtreret bort, hvis de lignede noget personfoelsomt, saa en
  aendret adresse forsvandt helt ud af loggen. Navnet paa et felt er ikke det
  foelsomme - vaerdien er. Navnene staar nu altid, mens vaerdierne for
  personoplysninger fortsat holdes ude.
* Loggens taeller svarede 0, mens listen leverede en fuld side, saa Forrige og
  Naeste aldrig kunne virke. Taellingen stiller nu samme spoergsmaal som listen.

= 1.37.52 =
* En opgave kan nu holde flere tilsyn. Hvert tilsyn har titel, status,
  planlagt og udfoert tidspunkt, varighed, hvem der var der og en
  bemaerkning, og de staar som en liste paa opgaven. Foer dette var den
  eneste maade at notere to tilsyn paa at skrive det i opgavens titel, hvor
  ingen optaelling eller sum kunne laese det.
* Registreret tid paa en opgave er nu summen af de tilsyn, der er markeret
  udfoert, og vedligeholdes automatisk. Opgaver uden tilsyn beholder det tal,
  der er skrevet i haanden.
* Loggen blev tegnet tom for brugere, der har Lead to Cash-rettighederne,
  men ikke ogsaa er WordPress-administratorer. Menupunktet blev vist ud fra
  den rettighed, serveren faktisk kraever, mens indlaesningen spurgte efter
  WordPress' manage_options og derfor aldrig sendte forespoergslen. Siden saa
  tom ud uden fejlbesked, mens raekkerne laa urorte i databasen. Begge steder
  bruger nu samme port som serveren.

= 1.37.51 =
* Aendringsloggen i readme.txt stoppede ved 1.37.29, og det er den, der vises
  paa plugin-siden hos wordpress.org. Enogtyve udgivelser var dermed usynlige
  for alle, der ikke havde pakken i forvejen. Posterne fra 1.37.30 og frem er
  nu skrevet ind, saa siden viser det samme som changelog.txt.
* Ingen aendringer i kode eller funktion.

= 1.37.50 =
* Opretter man en kunde direkte, bliver der nu spurgt, om der skal laves en
  henvendelse paa kunden. Svarer man ja, aabner henvendelsen med kunden
  udfyldt. Det er ikke et krav - flytter man et bestaaende kundekartotek ind,
  er svaret nej hver gang, og et krav ville spaerre for det.
* Kunder uden en henvendelse er maerket "Ingen henvendelse" ved navnet i
  kundelisten. Foer stod der et nul i henvendelseskolonnen, som var let at
  overse, og i Pro stod der ingenting. Uden en henvendelse er der intet at
  haenge en pris, en opgave eller en faktura paa, og kunden staar uden for
  henvendelsestallene.

= 1.37.49 =
* En faktura, der naevner sin egen opgave, lukkede ogsaa kundens andre opgaver
  paa samme henvendelse. En kunde her har en vaskehal og et salgskontor paa
  samme henvendelse; regningen for salgskontoret fik vaskehallens 43.250 kr.
  til at forsvinde ud af baade kundekolonnen og "Samlet opgavevaerdi". Kun
  bilag uden egen opgave lukker nu en opgave paa henvendelsen - naevner
  bilaget en opgave, har det betalt for den opgave, ikke for de andre.
* Kontakter, der er sat til at blive holdt ude af tallene, taelles ikke
  laengere med i summerne paa kundeoversigten. Tre proevefakturaer paa en
  krone fik "Faktureret netto" til at staa 3,00 kr. over rapportens tal.
  Raekken viser fortsat sit eget beloeb; det er summen, flaget handler om.

= 1.37.48 =
* Afslutter man en kunde, der stadig har en aaben opgave, bliver der nu
  spurgt foerst, og opgavens nummer og titel staar i spoergsmaalet. Opgaven
  forsvinder ikke af at kunden lukkes - den holder bare op med at ligge
  oeverst, og dens budget bliver ved at staa i tallene som arbejde, der
  venter paa en regning.
* Ikke en spaerring: svarer man ja, afsluttes kunden. Afslaget kommer fra
  serveren, saa det gaelder ogsaa et API-kald, ikke kun listen.

= 1.37.47 =
* "Samlet opgaveværdi" lagde det fakturerede sammen med alle prissatte
  opgaver, men udelukkede kun en opgave, hvis fakturaen pegede direkte paa
  den. De fleste bilag peger paa henvendelsen i stedet, saa betalt arbejde
  blev talt med baade som faktureret og som forventet - paa denne
  installation 16.000 kr. for meget.
* Tallet regnes nu samme sted som kundelistens kolonne: opgavebudget hvor der
  ikke er faktureret, ellers estimatet paa henvendelsen, aldrig to kilder paa
  samme henvendelse. Estimaterne er dermed med, hvor de foer manglede helt.
* job_expected_ex_vat_minor staar uroert for dem, der laeser det; det nye tal
  hedder uninvoiced_value_ex_vat_minor.

= 1.37.46 =
* "Estimeret, ikke faktureret" kunne staa ved siden af et beloeb, der allerede
  var faktureret. Udelukkelsen spurgte kun, om fakturaen bar henvendelsens id,
  men de fleste bilag goer ikke - de henfoeres via opgaven eller via kundens
  senest vundne henvendelse foer bilaget. En faktureret henvendelse saa derfor
  ufaktureret ud, og dens estimat blev talt med oveni. Samme arbejde to gange.
* Udelukkelsen bruger nu samme tre trin som rapporten, gennem den faelles
  LeadAttribution, saa der kun er ét sted at rette reglen.

= 1.37.45 =
* "Estimeret, ikke faktureret" talte kun budgetter paa opgaver. En kunde med
  41.907 kr. i estimat paa selve henvendelsen og ingen opgave stod derfor
  stadig med 0,00 kr., mens kundekortet viste estimatet lige nedenunder. To
  skaerme, samme kunde, to svar.
* Vaerdien tages nu fra den bedste kilde henvendelsen har, i samme raekkefoelge
  som rapporten bruger: er der faktureret, taeller intet her; ellers
  opgavebudgettet; ellers estimatet paa henvendelsen. Aldrig to af dem paa
  samme henvendelse - et estimat og et opgavebudget er to gaet paa det samme
  arbejde, ikke to stykker arbejde.

= 1.37.44 =
* Kundeoversigten viser nu ogsaa totalerne "Faktureret netto" og "Estimeret,
  ikke faktureret" ved siden af udestaaende. De tre svarer paa hver sit
  spoergsmaal om de samme kunder - hvad der er sendt regning paa, hvad der
  ligger paa opgaverne uden at vaere faktureret, og hvad der mangler at blive
  betalt - og hver for sig er de til at misforstaa.

= 1.37.43 =
* Kundeoversigten viser nu ogsaa "Estimeret, ikke faktureret". En kunde med en
  opgave til 20.000 kr. stod med 0,00 kr. i begge beloebskolonner, og begge tal
  var rigtige - der var ikke faktureret noget, og der skyldtes derfor heller
  ikke noget - men listen saa ud, som om der slet ikke laa arbejde paa kunden.
* Beloebet er budgettet paa opgaven, ikke en pris kunden har accepteret. Derfor
  hedder kolonnen "estimeret" og ikke "aftalt".
* En opgave taelles kun med, hvis hverken den selv eller dens henvendelse har
  en faktura. Fakturaen haenger ikke altid paa opgaven, og uden den regel ville
  en opgave til 10.000 med 6.000 faktureret staa med hele sit budget ved siden
  af de 6.000 i fakturerings-kolonnen - det samme arbejde talt to gange.
  Reglen underdriver hellere end at puste op.

= 1.37.42 =
* Kolonneoverskriften "Faktureret netto" stod paa engelsk i en dansk
  brugerflade. Overskrifterne oversaettes gennem i18n, og den nye stod ikke paa
  listen - saa den faldt tilbage til sin engelske kildetekst og var den eneste
  engelske overskrift i tabellen.

= 1.37.41 =
* Et bilag henfoeres ikke laengere til en henvendelse, der foerst blev vundet
  bagefter. Reglen satte sit svar til kundens aeldste vundne henvendelse, foer
  den begyndte at lede, og var alle vundet efter bilaget, blev den foerste
  returneret alligevel - en faktura fra marts kunne saaledes staa paa en
  henvendelse vundet i maj. Omsaetningen forsvandt ikke, men den laa paa det
  forkerte arbejde. Nu vaelges intet, naar intet var vundet i tide, og bilaget
  taelles som ikke henfoert, hvor det kan ses.
* Kundeoversigten viser nu "Faktureret netto" ved siden af udestaaende. De to
  er blevet forvekslet, og det er til at forstaa: en kunde med en betalt
  faktura paa 20.000 stod med 0,00 kr., fordi 0 var det rigtige svar paa et
  andet spoergsmaal. Beloebet er uden moms, kreditnotaer traekker fra, og hvert
  bilag taelles én gang. Kilden er den samme tabel som udestaaende regnes af.
* Rapporten har faaet fem vaerdikategorier, der udelukker hinanden og summerer
  til de vundne henvendelser: faktureret, aftalt men ikke faktureret, kun
  estimat, og uden registreret vaerdi - med delvist faktureret som en
  delmaengde af faktureret, ikke en kategori for sig. Et estimat regnes aldrig
  som en accepteret ordre. De hidtidige felter staar uroert ved siden af.
* Diagnosen taeller nu ogsaa de bilag, rapporten aldrig ser: fakturaer til en
  kunde uden en eneste vundet henvendelse, og fuldt krediterede par. Begge dele
  hoerer med rette udenfor, men en sum, der udelader noget uden at sige det, er
  svaer at afstemme mod regnskabet.

= 1.37.40 =
* Ny read-only diagnose af hvordan en vundet henvendelse fik sin vaerdi.
  Rapporten kunne sige "elleve henvendelser uden kendt vaerdi", men ikke
  hvilke elleve, hvad der blev ledt efter, eller hvorfor der intet blev
  fundet - og saa kunne tallet ikke efterproeves af andre end den, der
  ville laese forespoergslerne igennem. Ruten svarer paa netop det: pr.
  henvendelse vaerdikilden og aarsagen, pr. bilag hvilken henvendelse det
  blev henfoert til, ved hvilken af de tre metoder, og om valget var
  rettidigt. Den skriver intet, hverken her eller i regnskabet.
* Adgangen er rapportens egen, og en begraenset konsulent afvises af selve
  ruten - at skjule et menupunkt er ingen adgangskontrol. Svaret indeholder
  public id'er, datoer, beloeb og metoder, og hverken navne, e-mail,
  telefon eller adresser.
* Reglen for hvilken henvendelse et bilag hoerer til er flyttet fra
  rapporten ud i en faelles service, saa diagnosen og rapporten svarer det
  samme. To kopier ville foer eller siden give to svar paa det samme
  spoergsmaal. Flytningen aendrer ingen tal: den er ordret, og en proeve
  haandhaever det.

= 1.37.39 =
* En kreditnota er ikke en faktura, der venter paa penge. Fakturalisten talte
  kreditnotaerne med blandt de sendte: tre af dem fik "Sendt" til at staa paa
  fem, mens to fakturaer faktisk var ude. En krediteret faktura havde laenge
  haft sin egen rubrik, men selve kreditnotaen faldt igennem til sin
  almindelige status - og en kreditnota er "sendt" som ethvert andet dokument.
  Den har nu sin egen taelling, saa fliserne stadig svarer til raekkerne i
  listen. Beloebene var rigtige i forvejen; de modregnede parret.

= 1.37.37 =
* Ny status **Ikke relevant**. Manden der troede vi var kommunen, henvendelsen
  fra den anden ende af landet, leverandoeren der ringede paa salgsnummeret -
  de skal modtages og besvares som alt andet, men at arkivere dem som "Tabt"
  siger, at vi bod paa arbejdet og tabte. Det traekker vindprocenten ned for
  arbejde, ingen nogensinde har haft. Den nye status lukker henvendelsen -
  ingen opfoelgning, ikke "aaben" - og holdes ude af salgstallene.
* Henvendelser taget af en maskine taeller foerst med, naar et menneske har
  set paa dem. En AI-telefonbesked er et gaet paa hvad opkaldet handlede om,
  og et gaet hoerer ikke hjemme i en konverteringsrate. Den staar ude af
  salgstallene saa laenge status er "Ny", og taeller fra det oejeblik nogen
  giver den en rigtig status - i den uge opkaldet kom, for det var da
  telefonen ringede.
* Og den mekanisme virkede slet ikke foer. Lead to Cash har haft filteret
  nimble_ltc_non_sales_mediums siden tidligere, og telefonsvareren meldte sig
  korrekt til det - men mediet gemmes gennem sanitize_key(), saa
  "AI-telefonsvarer · ikke-salg" bliver til ai-telefonsvarerikke-salg.
  Filteret sammenlignede den uberoerte tekst med den gemte, de moedte aldrig
  hinanden, og alt det der skulle holdes ude blev talt med. Medierne
  sammenlignes nu efter samme normalisering.

= 1.37.36 =
* Mærkater som "E-mail" bryder ikke laengere midt over. Bindestregen var et
  lovligt sted at bryde, saa en smal kolonne delte pillen i "E-" og "mail".
* Hjaelpeteksten under Betalingsoplysninger stod paa engelsk i en dansk
  graenseflade. Den er nu i oversaettelseskataloget som alle de andre.

= 1.37.35 =
* Etiketten for skatte-id laeses fra den oekonomiske profil, ikke fra
  sprogvalget. Vaerdien ligger under config.economic; laest fra toppen, som
  foerste forsoeg gjorde, faldt den tavst tilbage paa sproget - hvilket saa
  rigtigt ud i begge de oplagte tilfaelde og ville have vaeret forkert i
  ethvert blandet.
* Annullér i bekraeftelsesdialogen er daempet. Alle knapper i appen baerer
  samme blaa gradient, saa den sikre udvej laeste som hovedhandlingen.
* Badgen ved Fakturaer taeller nu det samme som ordet ved siden af. Den sagde
  "over forfald", men talte ogsaa fakturaer, der var annulleret i fuld af en
  kreditnota - de bliver staaende som sendt, naar der aldrig blev betalt noget
  paa dem - og fakturaer, der forfalder i dag. Kunden faar dagen ud, og en
  krediteret faktura er et doedt krav. Hovedsiden, betalingspaamindelserne og
  rykkerplanen gjorde det rigtigt i forvejen; badgen var den sidste.
* Faerdiggoer faktura spoerger nu inde i appen i stedet for i browserens egen
  systemboks. Den kunne ikke styles, baerer vaertsnavnet og ligner paa en
  telefon en advarsel fra et helt andet sted.
* Indstillinger kunne ikke gemmes, naar et paakraevet felt paa en anden fane
  var tomt. Browseren naegtede at indsende, proevede at saette markoeren i et
  skjult felt, kunne ikke, og sagde det kun i konsollen. Paa en ny
  installation gjorde det firmaoplysninger umulige at gemme - og bagefter
  klagede faerdiggoerelsen over, at de manglede. "Paakraevet" foelger nu den
  fane, man kan se.
* Manglende firmaoplysninger siges nu paa kladden, foer fakturaen skrives, og
  med en knap til hvert felt der mangler. Felterne ligger paa to forskellige
  faner, og beskeden pegede ingen steder hen.
* Feltet CVR hedder nu Tax ID, naar sproget ikke er dansk. Navnet kom fra den
  oekonomiske profil i forvejen - fakturaens PDF brugte det - kun
  indstillingsfeltet havde sit eget, haardkodede ord.
* Betalingsoplysninger har faaet en forklaring. Felterne omkring det havde en.
* Et klik paa en notifikation aabner nu den post, den handler om. Den sendte
  til listen, og listen beholder det statusfilter, der sidst blev brugt - saa
  en besked om en sendt faktura kunne lande paa en liste filtreret til betalt,
  hvor fakturaen slet ikke stod. Posten har altid baaret sit eget id med;
  ingen brugte det. Notifikationer om kalender og kvitteringer hoerer til Pro,
  og uden Pro skete der ingenting ved et klik - nu siges det.

= 1.37.31 =
* En besked paa pluginnets egne skaermbilleder fortaeller at Pro findes, og linker
  til produktsiden. Den vises kun dér - ikke paa Kontrolpanelet, Indlaeg eller
  Plugins - den tier helt naar Pro-tillaegget koerer, og den kan lukkes med X'et.
  Lukningen gemmes pr. bruger og gaelder derefter.

= 1.37.30 =
* Appen svarede "No route was found matching the URL and request method." paa
  naesten alle sider, hvis sitet ikke bruger paene permalinks. REST-roden er saa
  index.php?rest_route=..., hvor ruten ligger inde i en parameter, og appen
  haengte sine egne parametre paa med ? i stedet for &. Hele halen blev en del af
  rutenavnet. Kald uden parametre gik igennem, saa appen virkede halvt.

Nimble Lead to Cash - full changelog
====================================

readme.txt carries only the most recent entries, because the plugin
directory truncates that section at 5000 characters. Everything is here.

= 1.37.29 =
* Tabellen til udgaaende beskeder bliver nu faktisk oprettet naar en
  eksisterende installation opdaterer. Tabellen kom med i 1.37.28, men
  skemaversionen blev staaende paa 0.9.2, og opgraderingen koerer kun
  skematrinnet naar den vaerdi aendrer sig. En ny installation fik tabellen,
  en opdateret gjorde ikke - og fejlen kunne kun ses paa et site der havde
  pluginnet i forvejen.

= 1.37.28 =
* Henvendelser tælles nu på hvornår de kom ind, ikke på hvornår de blev
  skrevet ned. En henvendelse fra juli, der først tastes ind i oktober,
  hørte til oktober i rapporten - så juli mistede den, og oktober fik en
  for meget. Feltet "Modtaget" på henvendelsen afgør det, og rapporten,
  ugetællingen og begge lister regner nu på det samme.

= 1.37.25 =
* Gennemført én regel i rapporten: det realiserede vinder altid. Er der
  først en faktura på en opgave eller en henvendelse, ER fakturaen værdien,
  og budgettet eller det aftalte beløb tæller ikke med nogen steder - hverken
  som rest eller som et højere tal.
* Restbeløbet på delvist fakturerede opgaver er fjernet helt.
* "Gns. hvor værdien er kendt" tog før det største af det fakturerede og det
  aftalte. Et budget, ingen nogensinde fakturerede, kunne dermed slå den
  faktura, der afsluttede sagen. Nu er det fakturaen, når der er en.
* "Aftalt, endnu ikke faktureret" dækker nu kun sager helt uden faktura.

= 1.37.24 =
* Noterne under Samlet opgaveværdi er fjernet. Opdelingen står allerede på
  siden, og tre linjer under et tal gør kortet sværere at læse, ikke lettere.

= 1.37.23 =
* Henvendelsesraten talte forud. Med en periode, der løb til 31. december,
  blev november og december regnet med som stille måneder, og raten blev
  delt med tid, der ikke var gået: 48 henvendelser blev til 9,1 om måneden
  i stedet for 18,7. Den regner nu frem til i dag, som ugelisten altid har
  gjort.

= 1.37.22 =
* Rapporter målte værdi på henvendelser. En henvendelse er ikke en værdi, og
  en kunde er det heller ikke - værdien opstår først, når nogen skriver ned,
  hvad en opgave koster. Kortet hedder nu "Samlet opgaveværdi" og er det
  fakturerede plus budgettet på de opgaver, der endnu ikke er faktureret.
* Er en opgave budgetteret højere, end den er faktureret, står forskellen
  frem som aftalt, ikke endnu faktureret arbejde. Før forsvandt den helt.
* Rapportperioden starter som hele indeværende år, 1. januar til 31. december,
  i stedet for et vindue, der gled en dag frem hver morgen.

= 1.37.21 =
* Statusfilteret "Alle" på opgavelisten skjulte de afsluttede. Det modsagde sit
  eget navn, og en afsluttet opgave kunne kun ses i den separate
  Afsluttede-visning. "Alle" betyder nu alle.
* "Planlagt" er valgt som standard, for det er den liste, man handler på.

= 1.37.20 =
* Opgaver kunne blive til tvillinger. Gemmestien afgjorde opret-eller-opdatér
  ud fra et data-attribut på formularen, som blev nulstillet, hver gang
  dialogen blev lukket. En formular, der havde mistet sit id, oprettede derfor
  en ny opgave i stedet for at gemme den, der stod på skærmen. Identiteten
  læses nu af selve posten; attributtet er kun et krydstjek.
* Opretter du en opgave på en kunde, der allerede har en åben, viser appen de
  eksisterende og spørger, før den opretter. Serveren afviser en ubekræftet
  dublet og sender de åbne opgaver med tilbage, så spørgsmålet kan nævne dem.
  Det er et spørgsmål, ikke et forbud — to åbne opgaver på samme kunde er ofte
  rigtigt.
* Nøgletallet på opgavelisten var ét tal, der lagde fakturerede beløb sammen
  med håndtastede budgetter, og som talte alle opgaver med — også de
  afsluttede, tabellen ikke viser. Samme arbejde kunne derfor tælle to gange:
  én gang som omsætning på den afsluttede opgave, én gang som forventning på
  tvillingen. Det er nu to tal — Faktureret og Forventet — og begge følger det,
  der står i listen, så filter og søgning virker på dem.
* Økonomikolonnen blandede momsgrundlag: fakturerede opgaver viste beløb
  inklusive moms, resten viste budget uden. Alt vises nu ekskl. moms, og det
  står i kolonneoverskriften.

= 1.37.19 =
* Appens adresse kan nu vælges. Har sitet allerede en side på /lead-to-cash/ —
  en produktside, en landingsside — nægtede pluginnet at blive aktiveret, og
  eneste udvej var at omdøbe den eksisterende side. Det er ikke rimeligt at
  forlange af et site, der havde adressen først. Sæt
  `define( 'NIMBLE_LTC_APP_SLUG', 'din-slug' );` i wp-config.php før
  aktivering, så bruger appen den i stedet. Pro henter PWA'ens id, start_url,
  scope og Service-Worker-Allowed fra samme konstant, så det følger med.
* Fejlbeskeden ved adressekonflikt sagde ikke, hvad man skulle gøre, og skrev
  altid "/lead-to-cash/" selv hvis appen lå et andet sted. Den viser nu den
  rigtige adresse og nævner konstanten.
* Bemærk: ændrer man adressen på en eksisterende installation, skal
  permalinks gemmes igen, og PWA'en skifter scope, så genveje må tilføjes
  forfra.

= 1.37.18 =
* Kundekortets overskrift stacker nu ordentligt på telefon. Henvisningen "Også
  kunde som …" klemte sig ind ved siden af navnet, wrappede over tre linjer og
  maste lukkekrydset. Navn og kryds beholder den første række, og henvisningen
  får en række for sig selv nedenunder. Et langt kundenavn kan ikke længere
  vokse chippen — den afkortes med ellipse.

= 1.37.17 =
* Henvisningen "Også kunde som …" flugter nu med kundens navn i kortets
  overskrift, og den er endelig guld. Farverne gik før gennem en kæde af
  CSS-variabler inde i color-mix(); brister et led i den kæde, bliver
  variablen ugyldig, teksten arver hvid og baggrunden falder tilbage til den
  almindelige knapstil — præcis den blå, den ikke måtte være. Farverne står nu
  direkte, med en mørk guld til lyst tema og en lys til mørkt.

= 1.37.16 =
* Henvisningen "Også kunde som …" er flyttet helt op i kortets egen overskrift,
  ved siden af kundens navn, og er nu guld. Guld bruges ikke andre steder i
  produktet, så den kan hverken forveksles med de blå handlingsknapper eller
  med noget andet. På smalle skærme falder den ned på sin egen linje.

= 1.37.15 =
* Henvisningen "Også kunde som …" er flyttet op i toppen af kundekortet, lige
  under "Kontakt oprettet …", og har fået sin egen farve. Den lignede før en
  primær handlingsknap ved siden af "Opret tilbud" — temaet giver en bar
  <button> den primære knapstil, og .link-button fandtes ikke i Free. Den er nu
  en chip i accentfarven, så den ikke forveksles med kortets handlinger.

= 1.37.14 =
* Retter en fejl i 1.37.13, der gjorde alle kundekort ubrugelige med "Cannot
  set properties of null (setting 'hidden')". Henvisningslinjen "Også kunde
  som …" blev sat ind i skabelonen med forkert elementtype, så et `</div>` kom
  til at lukke et `<section>`. Resten af kortet endte dermed uden for DOM'en,
  og opslaget på det første element derefter gav null.

= 1.37.13 =
* Privat og erhverv holdes nu adskilt på kundekortet. De samme mennesker er
  ofte kunde to gange med vilje — privat og gennem deres selskab — og det er to
  kunder med hver sine henvendelser og hvert sit regnskab. Henvendelser,
  handlinger og aktivitetslog blev slået sammen på tværs af kontakter med samme
  mail eller telefonnummer, så det private kort viste selskabets henvendelser og
  omvendt. Det gør de ikke længere.
* I stedet står der øverst på kortet "Også kunde som …" med et klik over til
  den anden. Det er den ene linje, hvor de to kender hinanden.
* 1.37.12 slog fakturaerne sammen samme vej. Det er rullet tilbage: et kort
  viser sine egne fakturaer og sit eget udestående, så selskabets gæld ikke
  lander på privatpersonen.

= 1.37.12 =
* Kundekortet viser nu fakturaerne for alle kontakter, der hører til samme
  person. En kunde kan ligge på mere end én kontaktrække — en privat og det
  selskab, der faktureres igennem, koblet på samme mail eller telefon — og
  henvendelserne og aktivitetsloggen har hele tiden vist dem alle. Kun
  fakturalisten gjorde det ikke, så kortet modsagde sig selv: loggen fortalte
  at en faktura var sendt, mens listen nedenunder sagde ingen fakturaer.
* Værdikolonnen på henvendelserne viser det fakturerede beløb, når der er
  faktureret på opgaven, og ellers estimatet. Kladder tæller ikke med — der er
  intet faktureret, før dokumentet er udstedt — og kreditnotaer trækkes fra, så
  en krediteret opgave ikke står med penge, der er givet tilbage.

= 1.37.11 =
* A credit note can be issued again. It has no due date - it is immediate, and the VAT rules ask a credit note for the same ten things they ask an invoice for, a due date among none of them - so the one the plugin creates correctly leaves that field empty. Finalising it then refused the note as its own work: "The due date is invalid." Three more places would have refused it next, and the dialog's date field was marked required, so the browser stopped the save before any of it. All four now make the exception for a credit note, and only for a credit note: an invoice without a due date is still refused.
* The contact person can be set on an invoice. It is the "Att." line the document prints, and until now it was whatever stood on the customer when the invoice was made, with no way to change it. The invoice keeps its own copy of the customer, so a different att. here changes this one document and leaves the customer record, and every other invoice, alone - which is what is wanted when the work was agreed with one person and the invoice goes to another. Shown for business customers, because a contact person is not stored on a private one.

= 1.37.10 =
* Luft mellem vilkårene og underskriften i tilbudsbrevet. Afstanden var mindre
  end mellem to linjer i afsnittet selv, så "Med venlig hilsen" lagde sig op ad
  den sidste betingelse og lignede en linje mere i vilkårene.

The full history from 1.0.0 onwards is in changelog.txt, which ships with
the plugin.

= 1.37.9 =
* The payment QR code reaches the invoice the customer receives. A payment add-on fills the QR slot, and to build a code for one particular invoice it has to know which invoice it is - but the filter was called without it, leaving the add-on to work it out from the web address. That only matched the preview and download links, so the code appeared where the business looks and was missing from the PDF sent by email and from the archived copy. The invoice is now handed to the filter, and the same code appears wherever the invoice is rendered.

= 1.37.8 =
* Signing in lasts. The session had a flat eight-hour life from the moment of signing in and was never extended - so a working day that began at eight ended with being signed out at four, mid-task, with a two-factor code to find. It now slides: an authenticated request pushes the expiry forward, throttled to the same five-minute write that already recorded activity, and a session in regular use stays valid. Fourteen days without use ends it, and a ceiling of ninety days from the sign-in applies however much it is used, so a session cannot live indefinitely.
* A device can be remembered, so the two-factor code is not demanded on every sign-in. The choice appears beside the code field, and only when Nimble Security is installed and the site has turned remembered devices on. The password is still required on a remembered device - only the code is skipped - and the device can be removed again from Nimble Security at any time.

= 1.37.7 =
* The enquiry, customer and job screens are usable on a phone again. Their two columns never stacked: the activity sidebar held its 280px floor while the form column gave up everything, leaving it 114px wide on a 412px screen, with every field clipped to a few letters. The stacking rule existed, but a media query carries no specificity, so the general rule lost to the narrower one these dialogs brought with them. It is now stated at that scope. Measured at 412, 390 and 360px; the desktop layout is unchanged to the pixel.
* Settings, documents had the same fault one screen over - the side panel's second column came out ten pixels wide on a phone. Fixed in the same place.
* The frontend now reads its translations from WordPress. Its JavaScript asked for a text domain the plugin does not declare, and script translations were never registered, so every translation of the 486 frontend strings was decorative. The domain is aligned and the script registered, which means an approved translation on translate.wordpress.org now arrives without a release.
* 137 strings that the bundled dictionary did not cover appeared in English inside a translated interface. They are filled in, and the build now refuses to package a frontend where that is true again.

= 1.37.6 =
* A status you choose now survives an update. A one-off repair that aligned every enquiry with its newest action sat in the schema installer, which runs on every activation and every schema change - so each update quietly rolled back any status a person had set since, with nothing written to the timeline to say it had happened. It now runs once: an installation that already has a schema version is marked as done rather than repaired again, and only a fresh install, which has no enquiries to touch, reaches the query at all.
* The same repair left only Won and Lost alone, while the two live rules also protect Quote sent. A sent quote could therefore be rolled back to "Meeting" by an update. The three are now treated the same in all three places.
* An invoice notification arrives on the due date, not three days early. The query asked for everything due within three days; it now asks for what is due. Quotes keep their three days' notice - a quote expires by itself and there is something to do before it does, while an invoice needs nothing until it is actually due.

= 1.37.5 =
* The readme now documents every external service the plugin can reach, with
  what is sent, when, and links to each service's terms and privacy policy.
* Corrected the readme and a code comment that said the code for off-site
  backup destinations ships with the Pro add-on. The Dropbox client class
  ships here; Pro builds on it. Without Pro it is never reached.
* The Danish translation files are no longer bundled. Translations now come
  from translate.wordpress.org, which keeps them current without a release.

= 1.37.4 =
* The report CSV export was written in Danish throughout, even when the app was
  set to English, so an English user got a Danish file from an English screen.
  Every row label is now translated; the Danish wording is unchanged.
* Two dashboard tiles counted invoices with the Danish word "fakturaer" in the
  English interface. They now say "invoice" or "invoices".

= 1.37.3 =
* Two labels were written in Danish directly in the template, so they stayed
  Danish whatever language the app was set to: the "Create credit note" button
  on an invoice, and the default quote introduction field in settings. Both are
  English now, with the Danish kept in the translation dictionary, so a Danish
  user sees no change.

= 1.37.2 =
* The Easy Setup screen drew its mark as the letter N in a coloured box rather
  than using the plugin's own icon. It now shows the icon itself.

= 1.37.1 =
* The app icon was the family's blue, which belongs to Nimble Security. Lead to
  Cash is indigo. The icon in the browser tab, on the sign-in screen, in the
  sidebar and on the installed app now matches the plugin's own colour, and so
  does the mark on the Easy Setup screen, which had the old blue written into
  the stylesheet rather than taking it from the icon.

= 1.37.0 =
* The enquiry, customer and job screens are now laid out the same way. Activity
  sits in a column on the right in all three, so nothing moves when an enquiry
  becomes a customer, and the save bar stays at the foot of the window however
  long the record is.
* The same screens are considerably shorter. Fields are tighter, a postcode,
  city and country share one line, and a billing address that matches the work
  address is a single line instead of a repeated form. A customer record that
  needed 2,944 pixels of scrolling now needs 1,645.
* Every section is a card with its own heading, so the seams between contact
  details, actions, documents, invoices and activity are visible at a glance.
* Documents on an enquiry were nested inside the actions panel and looked like
  part of it. It is its own section now.

= 1.36.3 =
* Renamed TermsAttachment::prepare() to attachment(). Plugin Check treats every
  call named prepare() as $wpdb->prepare() and reads its first parameter, which
  a method without parameters does not have; the check crashed on the file
  rather than reporting anything about it. Behaviour is unchanged.

= 1.36.2 =
* Five repository files were missing the note that explains their access-scope
  clauses, so the report still listed them. No code changed.

== Upgrade Notice ==

= 1.37.93 =
An enquiry with no determinable channel is recorded as unknown instead of as the form it came through, so gaps are visible instead of looking like a channel.

= 1.37.92 =
The direct source is named direct visit, which is what it means: an arrival with no referrer. It was briefly, and wrongly, called direct email.

= 1.37.91 =
One source name in the Danish interface now matches the report. Nothing else changes.

= 1.37.90 =
"Direct" is now "Direct email" everywhere it is shown, and the last untranslated source names have been translated.

= 1.37.89 =
A source must be chosen when an enquiry is created by hand; "Created manually" is no longer offered. Existing records keep theirs.

= 1.37.88 =
The report's enquiry sources are grouped: search engines split into SEO and Ads, every other source stands as itself. Nothing is lost, and the figures are unchanged.

= 1.37.87 =
Jobs can carry an hourly rate. It fills the economy column where there is no expected revenue; an expected revenue still takes precedence.

= 1.37.86 =
The downloaded report was missing the five amounts shown at the top of the report screen, including the job value total. They are now in the file.

= 1.37.85 =
Jobs with time logged that you have not opened are marked green until you open them. Nothing else changes.

= 1.37.84 =
An administrator can turn the bell's company-wide view off and see only their own work. Nothing changes unless you turn it on.

= 1.37.83 =
Documentation only. The plugin page has a fuller description; the plugin itself is unchanged.

= 1.37.58 =
Unread notifications now appear in the browser tab title and icon. Nothing else changes.

= 1.4.46 =
The encryption key moves out of wp-content automatically. If you have defined NIMBLE_LTC_ENCRYPTION_KEY_B64 in wp-config.php, nothing changes at all. Do not roll back to an older version after updating.

= 1.4.45 =
Removes the licence client entirely. Every feature is unchanged.

= 1.4.18 =

Small dashboard navigation styling refinement only.
