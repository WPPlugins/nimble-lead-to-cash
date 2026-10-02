(() => {
  "use strict";

  const config = window.NIMBLE_LTC_CONFIG || {};
  const languageIndex =
    String(config.uiLocale || config.economic?.locale || "en_US") === "da_DK" ? 1 : 0;
  const isProEdition = String(config.edition || "free") === "pro";
  const local = (pair) => pair[languageIndex] || pair[0];

  const copy = {
    trigger: ["FAQ", "FAQ"],
    triggerLabel: ["Open help and FAQ", "Åbn hjælp og FAQ"],
    title: ["Help & FAQ", "Hjælp & FAQ"],
    subtitle: [
      "Quick answers across Lead to Cash",
      "Hurtige svar til hele Lead to Cash",
    ],
    searchLabel: ["Search the help guide", "Søg i hjælpen"],
    searchPlaceholder: [
      "Search questions, features or tasks…",
      "Søg efter spørgsmål, funktioner eller opgaver…",
    ],
    close: ["Close help", "Luk hjælpen"],
    all: ["All", "Alle"],
    answers: ["answers", "svar"],
    oneAnswer: ["answer", "svar"],
    noResultsTitle: ["No matching answers", "Ingen svar matcher"],
    noResultsText: [
      "Try another word or select All.",
      "Prøv et andet ord, eller vælg Alle.",
    ],
    clear: ["Clear search", "Ryd søgning"],
    privacy: [
      "Local help guide — no AI and no data leaves this page.",
      "Lokal hjælpeguide — ingen AI, og ingen data forlader siden.",
    ],
    pro: ["Pro guide", "Pro-guide"],
  };

  const categories = {
    start: ["Getting started", "Kom godt i gang"],
    enquiries: ["Enquiries", "Henvendelser"],
    quotes: ["Quotes", "Tilbud"],
    customers: ["Customers", "Kunder"],
    jobs: ["Jobs", "Opgaver"],
    invoices: ["Invoices", "Fakturaer"],
    insights: ["Overview & insights", "Overblik og indsigt"],
    data: ["Data & security", "Data og sikkerhed"],
    forms: ["Form integrations", "Formularintegrationer"],
    email: ["Email", "E-mail"],
    calendar: ["Calendar", "Kalender"],
    reviews: ["Reviews", "Anmeldelser"],
    receipts: ["Receipts", "Kvitteringer"],
    accounting: ["Accounting", "Regnskab"],
    app: ["App & notifications", "App og notifikationer"],
    series: ["Nimble series", "Nimble-serien"],
  };

  const commonItems = [
    {
      c: "start",
      q: ["What is Lead to Cash?", "Hvad er Lead to Cash?"],
      a: [
        "Lead to Cash is a self-hosted WordPress workflow for managing enquiries, quotes, customers, jobs, invoices and completed work in one place.",
        "Lead to Cash er et selvhostet WordPress-værktøj til at styre henvendelser, tilbud, kunder, opgaver, fakturaer og afsluttet arbejde ét sted.",
      ],
      k: ["crm pipeline sales workflow", "crm salgspipeline arbejdsgang"],
    },
    {
      c: "start",
      q: [
        "What is the recommended workflow?",
        "Hvad er den anbefalede arbejdsgang?",
      ],
      a: [
        "Start with an enquiry, prepare a quote when needed, mark the enquiry or quote as won, create the customer and job, issue the invoice, record payment and finish the job. Each step keeps its related history.",
        "Start med en henvendelse, udarbejd et tilbud efter behov, markér henvendelsen eller tilbuddet som vundet, opret kunde og opgave, lav fakturaen, registrér betalingen og afslut opgaven. Hvert trin bevarer sin relaterede historik.",
      ],
      k: [
        "lead quote won customer job invoice paid completed",
        "henvendelse tilbud vundet kunde opgave faktura betalt afsluttet",
      ],
    },
    {
      c: "start",
      q: [
        "What should I configure first?",
        "Hvad skal jeg konfigurere først?",
      ],
      a: [
        "Open Settings and choose the language and economic profile. Then complete the legal company name, address, tax ID, payment details, document prefixes, colours and invoice defaults before finalising documents.",
        "Åbn Indstillinger, og vælg sprog og økonomiprofil. Udfyld derefter juridisk virksomhedsnavn, adresse, CVR, betalingsoplysninger, dokumentpræfikser, farver og fakturastandarder, før dokumenter færdiggøres.",
      ],
      k: ["setup company vat tax id currency branding", "opsætning firma moms cvr valuta design"],
    },
    {
      c: "start",
      q: [
        "How do English and Danish work?",
        "Hvordan fungerer engelsk og dansk?",
      ],
      a: [
        "English is the default. Selecting Danish changes the interface and applies Danish economic defaults such as DKK, 25% VAT, CVR labels and Danish document prefixes. Existing finalised documents keep their saved historical values.",
        "Engelsk er standard. Når du vælger dansk, skifter brugerfladen og de økonomiske standarder til blandt andet DKK, 25 % moms, CVR-felter og danske dokumentpræfikser. Eksisterende færdiggjorte dokumenter beholder deres gemte historiske værdier.",
      ],
      k: ["language locale english danish dkk eur vat", "sprog dansk engelsk dkk eur moms"],
    },
    {
      c: "start",
      q: [
        "Who can access the system?",
        "Hvem kan få adgang til systemet?",
      ],
      a: [
        "Access requires the Lead to Cash capabilities assigned in WordPress. The user who activates the plugin receives them, and the dedicated Lead to Cash operator role can be used for other staff. The audit log is restricted to WordPress administrators.",
        "Adgang kræver de Lead to Cash-rettigheder, der tildeles i WordPress. Brugeren, som aktiverer pluginet, får dem, og den særlige Lead to Cash-operatørrolle kan bruges til andre medarbejdere. Loggen er begrænset til WordPress-administratorer.",
      ],
      k: ["user role permission operator administrator login", "bruger rolle rettighed operatør administrator login"],
    },
    {
      c: "enquiries",
      q: ["How do I create an enquiry?", "Hvordan opretter jeg en henvendelse?"],
      a: [
        "Open Enquiries and select New enquiry. Enter the contact details, source, subject, work address, message, owner and next action. Pro can also create enquiries automatically from connected website forms.",
        "Åbn Henvendelser, og vælg Ny henvendelse. Indtast kontaktoplysninger, kilde, emne, arbejdsadresse, besked, ansvarlig og næste handling. Pro kan også oprette henvendelser automatisk fra tilknyttede websiteformularer.",
      ],
      k: ["new lead manual contact website form", "ny lead manuel kontakt website formular"],
    },
    {
      c: "enquiries",
      q: [
        "Can an enquiry have several actions?",
        "Kan en henvendelse have flere handlinger?",
      ],
      a: [
        "Yes. Add as many actions as needed. Each action can have a type such as meeting or phone call, a free-text note and a date and time. The history remains attached to the enquiry.",
        "Ja. Tilføj så mange handlinger som nødvendigt. Hver handling kan have en type som møde eller telefonopkald, en fritekstnote samt dato og tidspunkt. Historikken forbliver knyttet til henvendelsen.",
      ],
      k: ["action meeting phone follow up note date", "handling møde telefon opfølgning note dato"],
    },
    {
      c: "enquiries",
      q: [
        "What happens when an enquiry is marked Won?",
        "Hvad sker der, når en henvendelse markeres som Vundet?",
      ],
      a: [
        "The contact is activated as a customer and the enquiry remains linked to the customer history. Name, email, phone and address details are carried into the customer record, where you can create a job or invoice.",
        "Kontakten aktiveres som kunde, og henvendelsen forbliver knyttet til kundens historik. Navn, e-mail, telefon og adresse føres over på kundekortet, hvor du kan oprette en opgave eller faktura.",
      ],
      k: ["won convert customer phone transfer", "vundet konverter kunde telefon overfør"],
    },
    {
      c: "enquiries",
      q: [
        "What happens when an enquiry is marked Lost?",
        "Hvad sker der, når en henvendelse markeres som Tabt?",
      ],
      a: [
        "The enquiry leaves the active pipeline but remains available as history. It is not converted into a customer workflow.",
        "Henvendelsen forlader den aktive pipeline, men bevares som historik. Den konverteres ikke til et kundeforløb.",
      ],
      k: ["lost archive pipeline history", "tabt arkiv pipeline historik"],
    },
    {
      c: "enquiries",
      q: [
        "Which enquiry sources can I use?",
        "Hvilke kilder kan jeg bruge på henvendelser?",
      ],
      a: [
        "You can classify enquiries as contact form, another form, manual, phone, website, Meta, Google or referral. The source can be changed later on the enquiry card if the wrong one was picked. Source filters and reports use this value.",
        "Du kan klassificere henvendelser som kontaktformular, anden formular, manuel, telefon, website, Meta, Google eller henvisning. Kilden kan ændres bagefter på henvendelseskortet, hvis der blev valgt forkert. Kildefiltre og rapporter bruger denne værdi.",
      ],
      k: ["source meta google referral telephone", "kilde meta google henvisning telefon"],
    },
    {
      c: "quotes",
      q: ["How do I create a quote?", "Hvordan opretter jeg et tilbud?"],
      a: [
        "Open Quotes and select New quote, then choose the customer, title, validity date, owner and line items. Save the draft before previewing the PDF or changing its lifecycle status.",
        "Åbn Tilbud, og vælg Nyt tilbud. Vælg derefter kunde, titel, gyldighedsdato, ansvarlig og tilbudslinjer. Gem kladden, før du forhåndsviser PDF'en eller ændrer tilbuddets status.",
      ],
      k: ["estimate proposal line pdf draft", "prisoverslag tilbud linje pdf kladde"],
    },
    {
      c: "quotes",
      q: [
        "Can I attach documents to a quote?",
        "Kan jeg vedhæfte dokumenter til et tilbud?",
      ],
      a: [
        "Yes. Upload one or more documents in the quote editor. They are stored privately and remain associated with the quote. Pro can include selected documents when the quote is emailed.",
        "Ja. Upload ét eller flere dokumenter i tilbudseditoren. De gemmes privat og forbliver knyttet til tilbuddet. Pro kan medsende valgte dokumenter, når tilbuddet sendes via e-mail.",
      ],
      k: ["attachment upload file document", "vedhæftning upload fil dokument"],
    },
    {
      c: "quotes",
      q: [
        "Can a won quote create more than one job?",
        "Kan et vundet tilbud oprette mere end én opgave?",
      ],
      a: [
        "Yes. Mark the quote as Won, then create one or more jobs from it. The jobs keep their relation to the originating quote and customer.",
        "Ja. Markér tilbuddet som Vundet, og opret derefter én eller flere opgaver fra det. Opgaverne bevarer relationen til det oprindelige tilbud og kunden.",
      ],
      k: ["won accepted multiple jobs project", "vundet accepteret flere opgaver projekt"],
    },
    {
      c: "quotes",
      q: ["Can I delete a quote?", "Kan jeg slette et tilbud?"],
      a: [
        "Only quote drafts can be deleted. Sent, won, lost and expired quotes are retained as business history. Create a new revision or copy when changes are needed after sending.",
        "Kun tilbudskladder kan slettes. Sendte, vundne, tabte og udløbne tilbud bevares som forretningshistorik. Opret en ny version eller kopi, hvis der skal ændres efter afsendelse.",
      ],
      k: ["remove revision copy sent frozen", "slet version kopi sendt låst"],
    },
    {
      c: "customers",
      q: [
        "When does a contact become a customer?",
        "Hvornår bliver en kontakt til en kunde?",
      ],
      a: [
        "A contact becomes an active customer when an enquiry is won. This avoids filling the customer directory with unqualified enquiries.",
        "En kontakt bliver aktiv kunde, når en henvendelse vindes. Det forhindrer, at kundekartoteket fyldes med ukvalificerede henvendelser.",
      ],
      k: ["contact directory conversion", "kontakt kartotek konvertering"],
    },
    {
      c: "customers",
      q: [
        "What can I see on the customer record?",
        "Hvad kan jeg se på kundekortet?",
      ],
      a: [
        "The customer record collects contact details, addresses, enquiry history, jobs, invoices, activity and outstanding amounts. Open related records directly from the customer view.",
        "Kundekortet samler kontaktoplysninger, adresser, henvendelseshistorik, opgaver, fakturaer, aktivitet og udestående beløb. Åbn relaterede poster direkte fra kundevisningen.",
      ],
      k: ["customer card history outstanding relation", "kundekort historik udestående relation"],
    },
    {
      c: "customers",
      q: [
        "Can I create a job or invoice from a customer?",
        "Kan jeg oprette en opgave eller faktura fra en kunde?",
      ],
      a: [
        "Yes. Open the customer record and use New job or New invoice. The new draft is automatically assigned to that customer.",
        "Ja. Åbn kundekortet, og brug Ny opgave eller Ny faktura. Den nye kladde knyttes automatisk til kunden.",
      ],
      k: ["button create customer job invoice", "knap opret kunde opgave faktura"],
    },
    {
      c: "jobs",
      q: ["How do I create a job?", "Hvordan opretter jeg en opgave?"],
      a: [
        "Create a job from Jobs, a customer record or a won quote. Assign the customer, title, owner, priority, deadline, estimated time and status.",
        "Opret en opgave fra Opgaver, et kundekort eller et vundet tilbud. Vælg kunde, titel, ansvarlig, prioritet, deadline, estimeret tid og status.",
      ],
      k: ["project task owner priority deadline time", "projekt opgave ansvarlig prioritet deadline tid"],
    },
    {
      c: "jobs",
      q: [
        "How is time shown on a job?",
        "Hvordan vises tid på en opgave?",
      ],
      a: [
        "The job list compares registered time with estimated time. Open the job to update its planning and progress information.",
        "Opgavelisten sammenligner registreret tid med estimeret tid. Åbn opgaven for at opdatere planlægning og fremdrift.",
      ],
      k: ["logged estimated hours minutes progress", "registreret estimeret timer minutter fremdrift"],
    },
    {
      c: "jobs",
      q: [
        "How do I connect invoices to a job?",
        "Hvordan knytter jeg fakturaer til en opgave?",
      ],
      a: [
        "Create the invoice from the job, or select the job in the invoice editor. The job then shows every linked invoice, and the invoice shows its linked job.",
        "Opret fakturaen fra opgaven, eller vælg opgaven i fakturaeditoren. Opgaven viser derefter alle tilknyttede fakturaer, og fakturaen viser den tilknyttede opgave.",
      ],
      k: ["link relation project billing", "tilknyt relation projekt fakturering"],
    },
    {
      c: "jobs",
      q: [
        "What happens when a job is completed?",
        "Hvad sker der, når en opgave afsluttes?",
      ],
      a: [
        "The job moves out of the active list and appears under Completed. Its customer, quote and invoice relations remain intact.",
        "Opgaven flyttes ud af den aktive liste og vises under Afsluttede. Relationerne til kunde, tilbud og fakturaer bevares.",
      ],
      k: ["finish archive completed work", "færdig arkiv afsluttet arbejde"],
    },
    {
      c: "invoices",
      q: ["How do I create an invoice?", "Hvordan opretter jeg en faktura?"],
      a: [
        "Create an invoice from Invoices, a customer record, an enquiry or a job. Choose the customer and optional job, add invoice lines, dates, VAT and payment details, then save the draft.",
        "Opret en faktura fra Fakturaer, et kundekort, en henvendelse eller en opgave. Vælg kunde og eventuel opgave, tilføj fakturalinjer, datoer, moms og betalingsoplysninger, og gem kladden.",
      ],
      k: ["bill draft line due date vat", "regning kladde linje forfaldsdato moms"],
    },
    {
      c: "invoices",
      q: [
        "What happens when I finalise an invoice?",
        "Hvad sker der, når jeg færdiggør en faktura?",
      ],
      a: [
        "The invoice receives its final invoice number and its legal issuer snapshot is locked. Check customer, billing address, dates, company details and lines first, because a finalised invoice is retained as financial history.",
        "Fakturaen får sit endelige fakturanummer, og øjebliksbilledet af de juridiske afsenderoplysninger låses. Kontrollér kunde, faktureringsadresse, datoer, virksomhedsoplysninger og linjer først, fordi en færdiggjort faktura bevares som finansiel historik.",
      ],
      k: ["final number lock legal snapshot", "færdiggør nummer lås juridisk øjebliksbillede"],
    },
    {
      c: "invoices",
      q: [
        "Which invoice statuses are available?",
        "Hvilke fakturastatusser findes der?",
      ],
      a: [
        "The normal lifecycle is Draft, Finalised, Sent and Paid. The timeline and invoice history show the completed steps and status changes.",
        "Det normale forløb er Kladde, Færdiggjort, Sendt og Betalt. Tidslinjen og fakturahistorikken viser de gennemførte trin og statusændringer.",
      ],
      k: ["lifecycle draft finalised sent paid", "livscyklus kladde færdiggjort sendt betalt"],
    },
    {
      c: "invoices",
      q: [
        "Can Free send invoices by email?",
        "Kan Free sende fakturaer via e-mail?",
      ],
      a: [
        "Free creates the invoice, PDF and payment lifecycle, but does not send email. You can download the PDF and mark delivery manually. Pro adds configured senders and direct email delivery with the PDF attached.",
        "Free opretter fakturaen, PDF'en og betalingsforløbet, men sender ikke e-mail. Du kan downloade PDF'en og markere afsendelse manuelt. Pro tilføjer konfigurerede afsendere og direkte e-mailafsendelse med PDF vedhæftet.",
      ],
      k: ["mail pdf download pro sender", "mail pdf download pro afsender"],
    },
    {
      c: "invoices",
      q: ["Can I delete an invoice?", "Kan jeg slette en faktura?"],
      a: [
        "Only invoice drafts can be deleted. Finalised, sent and paid invoices are retained. If you need a similar invoice, copy it to a new draft.",
        "Kun fakturakladder kan slettes. Færdiggjorte, sendte og betalte fakturaer bevares. Hvis du skal bruge en lignende faktura, kan du kopiere den til en ny kladde.",
      ],
      k: ["remove copy duplicate financial history", "slet kopi duplikér finansiel historik"],
    },
    {
      c: "invoices",
      q: [
        "Do old invoices change when settings change?",
        "Ændres gamle fakturaer, når indstillinger ændres?",
      ],
      a: [
        "Finalised invoices keep their saved legal and branding snapshot. Current payment details may be used when the PDF is generated, while the historical issuer identity remains protected.",
        "Færdiggjorte fakturaer beholder deres gemte juridiske oplysninger og design. Aktuelle betalingsoplysninger kan bruges, når PDF'en genereres, mens den historiske afsenderidentitet forbliver beskyttet.",
      ],
      k: ["branding logo payment historical settings", "design logo betaling historisk indstillinger"],
    },
    {
      c: "insights",
      q: [
        "What does the Overview show?",
        "Hvad viser Overblik?",
      ],
      a: [
        "Overview shows key figures, the current sales pipeline, items needing attention, recent enquiries and upcoming invoice due dates.",
        "Overblik viser nøgletal, den aktuelle salgspipeline, poster der kræver opmærksomhed, seneste henvendelser og kommende fakturafrister.",
      ],
      k: ["dashboard kpi attention due", "dashboard kpi opmærksomhed forfald"],
    },
    {
      c: "insights",
      q: [
        "What is shown under Completed?",
        "Hvad vises under Afsluttede?",
      ],
      a: [
        "Completed lists finished jobs, with the newest completion first, and shows their customer and linked invoice information. Use its search and date filters to find earlier work.",
        "Afsluttede viser færdige opgaver med de senest afsluttede øverst samt oplysninger om kunde og tilknyttede fakturaer. Brug søgning og datofiltre til at finde tidligere arbejde.",
      ],
      k: ["archive old finished date filter", "arkiv gamle færdige datofilter"],
    },
    {
      c: "insights",
      q: ["What is included in Reports?", "Hvad indeholder Rapporter?"],
      a: [
        "Reports summarise revenue, won/lost/open enquiries, win rate, lead-to-customer conversion, pipeline and payment time for the selected period. Payment time is measured from invoice finalisation to payment. Separate cards show payment methods, fee coverage and invoice payment terms. The report can be exported as CSV.",
        "Rapporter opsummerer omsætning, vundne, tabte og åbne henvendelser, andelen af vundne blandt afgjorte henvendelser, andelen af vundne blandt alle henvendelser samt betalingstid i den valgte periode. Betalingstid måles fra færdiggjort faktura til betaling. Separate kort viser betalingsmetoder, gebyrdækning og fakturaernes betalingsbetingelser. Rapporten kan eksporteres som CSV.",
      ],
      k: ["statistics analytics revenue csv conversion", "statistik analyse omsætning csv konvertering"],
    },
    {
      c: "insights",
      q: [
        "How do notifications work?",
        "Hvordan fungerer notifikationer?",
      ],
      a: [
        "The bell shows new enquiries, being made responsible for an enquiry, customer or job, follow-ups and deadlines, quotes about to expire, invoices due, sent and paid, new receipts, calendar reminders — and, for administrators, failed emails, form captures and accounting transfers plus a waiting Lead to Cash update. You see the items tied to what you are responsible for; administrators see all of them. Open an item to go to the relevant view, mark everything as read, or clear the list: Clear all in the header, or the × on a single item. Clearing hides items for you only — the underlying tasks, invoices and deadlines are untouched, and colleagues keep seeing theirs.",
        "Klokken viser nye henvendelser, når du gøres ansvarlig for en henvendelse, kunde eller opgave, opfølgninger og frister, tilbud der snart udløber, fakturaer der forfalder, sendes og betales, nye kvitteringer, kalenderpåmindelser — og for administratorer fejlede e-mails, formularopsamlinger og regnskabsoverførsler samt en ventende Lead to Cash-opdatering. Du ser det, der hører til det, du er ansvarlig for; administratorer ser det hele. Åbn en post for at gå til den relevante visning, markér alt som læst, eller ryd listen: Ryd alle i toppen eller × på den enkelte. Rydning skjuler kun for dig — de bagvedliggende opgaver, fakturaer og frister røres ikke, og kolleger ser stadig deres.",
      ],
      k: ["bell unread deadline error", "klokke ulæst frist fejl"],
    },
    {
      c: "insights",
      q: [
        "What is recorded in the audit log?",
        "Hvad registreres i loggen?",
      ],
      a: [
        "The audit log records important changes in plain language, including the action, affected item, user and time. Only WordPress administrators can open it.",
        "Loggen registrerer vigtige ændringer i forståeligt sprog, herunder handling, berørt element, bruger og tidspunkt. Kun WordPress-administratorer kan åbne den.",
      ],
      k: ["history actor change administrator", "historik aktør ændring administrator"],
    },
    {
      c: "data",
      q: ["Where is my data stored?", "Hvor gemmes mine data?"],
      a: [
        "Operational data is stored in dedicated tables in your own WordPress database. Uploaded quote documents and Pro receipts are stored in protected local directories.",
        "Driftsdata gemmes i dedikerede tabeller i din egen WordPress-database. Uploadede tilbudsdokumenter og Pro-kvitteringer gemmes i beskyttede lokale mapper.",
      ],
      k: ["self hosted database local files", "selvhostet database lokale filer"],
    },
    {
      c: "data",
      q: [
        "How are sensitive fields protected?",
        "Hvordan beskyttes følsomme felter?",
      ],
      a: [
        "Sensitive contact and activity fields are encrypted with a key created for the local installation. Passwords, API tokens and encryption keys are excluded from complete data exports.",
        "Følsomme kontakt- og aktivitetsfelter krypteres med en nøgle, der oprettes til den lokale installation. Adgangskoder, API-tokens og krypteringsnøgler udelades fra komplette dataeksporter.",
      ],
      k: ["encryption sodium key credential privacy", "kryptering sodium nøgle legitimationsoplysning privatliv"],
    },
    {
      c: "data",
      q: [
        "How do I make a complete export?",
        "Hvordan laver jeg en komplet eksport?",
      ],
      a: [
        "Use the complete export in the WordPress Lead to Cash administration. The ZIP contains spreadsheet-friendly CSV files, machine-readable JSON and available uploaded documents. Store it securely because operational fields are decrypted in the export.",
        "Brug den komplette eksport i WordPress-administrationen til Lead to Cash. ZIP-filen indeholder regnearksvenlige CSV-filer, maskinlæsbar JSON og tilgængelige uploadede dokumenter. Opbevar den sikkert, fordi driftsfelter er dekrypteret i eksporten.",
      ],
      k: ["backup zip json csv download migrate", "backup zip json csv download flyt"],
    },
    {
      c: "data",
      q: [
        "What happens if I deactivate the plugin?",
        "Hvad sker der, hvis jeg deaktiverer pluginet?",
      ],
      a: [
        "Deactivation preserves Lead to Cash data and capabilities. Reactivating the plugin restores access to the existing records.",
        "Deaktivering bevarer Lead to Cash-data og rettigheder. Når pluginet aktiveres igen, får du adgang til de eksisterende poster.",
      ],
      k: ["disable uninstall preserve records", "deaktiver afinstallér bevar poster"],
    },
    {
      c: "data",
      q: [
        "Can WordPress export or erase a person's data?",
        "Kan WordPress eksportere eller slette en persons data?",
      ],
      a: [
        "Yes. Lead to Cash integrates with WordPress Tools for personal-data export and erasure. Financial and other records that must be retained can be protected from erasure where required.",
        "Ja. Lead to Cash integrerer med WordPress-værktøjerne til eksport og sletning af persondata. Finansielle og andre poster, som skal bevares, kan beskyttes mod sletning, hvor det er nødvendigt.",
      ],
      k: ["gdpr personal data erase privacy tools", "gdpr persondata slet privatliv værktøjer"],
    },
    {
      c: "data",
      q: [
        "Why can some records not be deleted?",
        "Hvorfor kan nogle poster ikke slettes?",
      ],
      a: [
        "Finalised financial documents are deliberately protected: only quote and invoice drafts can be deleted, and a customer with related records must have those removed first. Enquiries are different — they can be archived, which hides them without losing anything, or deleted permanently if you actively choose it.",
        "Færdiggjorte finansielle dokumenter er bevidst beskyttet: kun tilbuds- og fakturakladder kan slettes, og en kunde med tilknyttede poster kræver, at de fjernes først. Henvendelser er anderledes — de kan arkiveres, hvilket skjuler dem uden at miste noget, eller slettes permanent, hvis du aktivt vælger det.",
      ],
      k: ["dependency cannot delete retain bookkeeping", "afhængighed kan ikke slette behold bogføring"],
    },
    {
      c: "enquiries",
      q: [
        "What is the difference between archiving and deleting an enquiry?",
        "Hvad er forskellen på at arkivere og slette en henvendelse?",
      ],
      a: [
        "Archiving hides the enquiry from the enquiries list, the dashboard, notifications and the counters while keeping everything: its data, actions and activity history stay intact and it can be brought back at any time from the Archived filter. Deleting is permanent and removes the enquiry with its notes, actions and history. Both buttons sit at the bottom of the enquiry; archiving is the one to reach for unless you truly want the record gone.",
        "Arkivering skjuler henvendelsen fra listen, dashboardet, notifikationerne og tællerne, men beholder alt: data, handlinger og aktivitetshistorik er intakt, og den kan hentes frem igen når som helst under filteret Arkiverede. Sletning er permanent og fjerner henvendelsen med noter, handlinger og historik. Begge knapper sidder nederst på henvendelsen; arkivering er den, du normalt skal bruge, medmindre posten virkelig skal væk.",
      ],
      k: [
        "archive delete remove hide restore unarchive",
        "arkivér slet fjern skjul gendan afarkivér",
      ],
    },
    {
      c: "enquiries",
      q: [
        "What happens if I delete an enquiry that became a customer?",
        "Hvad sker der, hvis jeg sletter en henvendelse, der er blevet til en kunde?",
      ],
      a: [
        "The customer record itself is kept, but it loses this enquiry and the activity timeline that came with it, so the customer can end up showing zero enquiries. Quotes, jobs, invoices and mileage records are also kept and simply lose their link to the enquiry. Because of that the app asks twice and names the customer before deleting a won enquiry.",
        "Selve kunden bevares, men mister denne henvendelse og den aktivitetshistorik, der fulgte med, så kunden kan ende med at vise nul henvendelser. Tilbud, opgaver, fakturaer og kørselsregistreringer bevares også og mister blot deres forbindelse til henvendelsen. Derfor spørger appen to gange og nævner kunden ved navn, før en vundet henvendelse slettes.",
      ],
      k: [
        "won customer history timeline lost link",
        "vundet kunde historik tidslinje mistet forbindelse",
      ],
    },
    {
      c: "quotes",
      q: [
        "Where do I set the prices used in quotes?",
        "Hvor sætter jeg de priser, der bruges i tilbud?",
      ],
      a: [
        "Settings → Price list. The prices there are used when lines are added to a quote from the price list, and they stay fixed until you change them here. Settings → Quote letter template holds the standard text, phases and checklist a new quote starts from; each quote can still be edited individually afterwards.",
        "Indstillinger → Prisliste. Priserne dér bruges, når linjer tilføjes til et tilbud fra prislisten, og de ligger fast, indtil du ændrer dem her. Indstillinger → Tilbudsskabelon indeholder den standardtekst, de faser og den tjekliste, et nyt tilbud starter med; hvert tilbud kan stadig redigeres individuelt bagefter.",
      ],
      k: [
        "price list catalogue standard prices template letter",
        "prisliste katalog standardpriser skabelon tilbudsbrev",
      ],
    },
    {
      c: "invoices",
      q: [
        "Can I see what the invoice will look like before sending it?",
        "Kan jeg se, hvordan fakturaen kommer til at se ud, før jeg sender den?",
      ],
      a: [
        "Yes. The invoice dialog has a Preview section that shows the invoice exactly as the PDF prints it — logo, colours, sender details, lines, totals and payment information — and it updates while you type. It can be folded away with the button beside it. Settings → Invoice branding shows the same rendering with sample content, so you can judge a logo or colour change without opening an invoice.",
        "Ja. Fakturadialogen har en Forhåndsvisning, der viser fakturaen præcis, som PDF'en printer den — logo, farver, afsenderoplysninger, linjer, totaler og betalingsoplysninger — og den opdateres, mens du skriver. Den kan foldes væk med knappen ved siden af. Indstillinger → Fakturabranding viser samme visning med eksempelindhold, så du kan vurdere et logo eller en farve uden at åbne en faktura.",
      ],
      k: [
        "preview pdf look layout branding sample",
        "forhåndsvisning pdf udseende layout branding eksempel",
      ],
    },
    {
      c: "invoices",
      q: ["How do I set payment terms?", "Hvordan sætter jeg betalingsbetingelser?"],
      a: [
        "Settings → Invoice details holds the default (net cash, net 3, 8 or 30 days) used for new invoices. Each invoice has its own field next to the due date, so a single customer can be given different terms. Choosing a term sets the due date from the invoice date; typing a due date by hand switches the invoice to Custom due date and leaves your date alone. The terms are printed on the invoice PDF.",
        "Indstillinger → Fakturadetaljer indeholder standarden (nettokontant, netto 3, 8 eller 30 dage), som bruges på nye fakturaer. Hver faktura har sit eget felt ved siden af forfaldsdatoen, så den samme kunde kan få forskellige betingelser. Vælger du en betingelse, sættes forfaldsdatoen ud fra fakturadatoen; skriver du selv en forfaldsdato, skifter fakturaen til Egen forfaldsdato og lader din dato stå. Betingelserne printes på faktura-PDF'en.",
      ],
      k: [
        "payment terms due date net cash days credit",
        "betalingsbetingelser forfaldsdato nettokontant dage kredit",
      ],
    },
    {
      c: "invoices",
      q: [
        "Can I put my logo on invoices and quotes?",
        "Kan jeg få mit logo på fakturaer og tilbud?",
      ],
      a: [
        "Yes. Settings → Invoice branding → Logo URL. The logo is fetched from that address and printed in the top-left corner of new invoice and quote PDFs; leave the field empty to keep the plain text header. Finalised documents keep the branding they were created with.",
        "Ja. Indstillinger → Fakturabranding → Logo-URL. Logoet hentes fra den adresse og printes i øverste venstre hjørne af nye faktura- og tilbuds-PDF'er; lad feltet stå tomt for at beholde det rene tekstheader. Færdiggjorte dokumenter beholder den branding, de blev oprettet med.",
      ],
      k: ["logo branding pdf header image", "logo branding pdf header billede"],
    },
    {
      c: "insights",
      q: [
        "Can I change the order of the KPI cards?",
        "Kan jeg ændre rækkefølgen på KPI-kortene?",
      ],
      a: [
        "Yes. Drag the cards on the Overview into the order you want; the order is saved per user, so it does not affect your colleagues. Settings → KPI order has a button that resets it.",
        "Ja. Træk kortene på Overblik i den rækkefølge, du vil have; rækkefølgen gemmes pr. bruger, så den påvirker ikke dine kolleger. Indstillinger → KPI-rækkefølge har en knap, der nulstiller den.",
      ],
      k: ["kpi order drag dashboard reset", "kpi rækkefølge træk dashboard nulstil"],
    },
    {
      c: "start",
      q: [
        "Can each user have their own language?",
        "Kan hver bruger have sit eget sprog?",
      ],
      a: [
        "Yes. Settings → Your language sets the interface language for you alone. The company language under Language and economic profile is something else: it decides currency, VAT, tax ID labels, document prefixes and the language your customers' invoices and quotes are written in.",
        "Ja. Indstillinger → Dit sprog sætter grænsefladens sprog for dig alene. Virksomhedssproget under Sprog og økonomiprofil er noget andet: det bestemmer valuta, moms, CVR-betegnelser, dokumentpræfikser og det sprog, dine kunders fakturaer og tilbud skrives på.",
      ],
      k: [
        "language interface personal danish english locale",
        "sprog grænseflade personlig dansk engelsk lokalitet",
      ],
    },
    {
      c: "data",
      q: [
        "Does sign-in work with two-factor authentication?",
        "Virker login med to-faktor-godkendelse?",
      ],
      a: [
        "Yes, when Nimble Security provides it. The sign-in form asks for the one-time code when the account requires it, and tells you plainly whether the code was wrong or the account is temporarily locked. Sessions are separate from the WordPress admin session and protected with their own security token on every write.",
        "Ja, når Nimble Security leverer den. Login-formularen beder om engangskoden, når kontoen kræver det, og siger tydeligt, om koden var forkert, eller kontoen er midlertidigt låst. Sessioner er adskilt fra WordPress-administrationens session og beskyttet med deres eget sikkerhedstoken ved hver skrivning.",
      ],
      k: [
        "two-factor 2fa otp code login security",
        "to-faktor 2fa otp kode login sikkerhed",
      ],
    },
    {
      c: "series",
      q: [
        "What else is in the Nimble series?",
        "Hvad består Nimble-serien ellers af?",
      ],
      a: [
        "Lead to Cash handles the sales and invoicing flow. Nimble Mileage records driving with GPS or manual trips and handles vehicles and reimbursement. Nimble Operations monitors that the site and the products are healthy. Nimble Security hardens the WordPress installation and adds two-factor authentication. Nimble Backup takes local backups and moves a site to a new server. Each one works on its own; installed together they recognise each other.",
        "Lead to Cash styrer salgs- og faktureringsforløbet. Nimble Mileage registrerer kørsel med GPS eller manuelle ture og håndterer køretøjer og godtgørelse. Nimble Operations overvåger, at sitet og produkterne er sunde. Nimble Security hærder WordPress-installationen og tilføjer to-faktor-godkendelse. Nimble Backup tager lokale backups og flytter et site til en ny server. Hvert produkt virker alene; installeret sammen genkender de hinanden.",
      ],
      k: [
        "series suite products mileage operations security backup",
        "serie suite produkter mileage operations security backup",
      ],
    },
    {
      c: "series",
      q: [
        "Why is it an advantage to keep the products in one series?",
        "Hvorfor er det en fordel at samle produkterne i én serie?",
      ],
      a: [
        "Everything runs on your own WordPress installation, so there is no external service in the middle and no data leaving the site to make the products talk to each other — they exchange information in the same PHP process. They share the same admin patterns and the same design, so a new product is not a new system to learn. And each product answers for itself: Operations can ask Lead to Cash and Mileage how they are doing without being given access to the data inside them.",
        "Alt kører på din egen WordPress-installation, så der er ingen ekstern tjeneste imellem og ingen data, der forlader sitet, for at produkterne kan tale sammen — de udveksler oplysninger i samme PHP-proces. De deler administrationsmønstre og design, så et nyt produkt ikke er et nyt system, man skal lære. Og hvert produkt svarer for sig selv: Operations kan spørge Lead to Cash og Mileage, hvordan de har det, uden at få adgang til data inde i dem.",
      ],
      k: [
        "advantage bundle together integration self-hosted privacy",
        "fordel samlet sammen integration selvhostet privatliv",
      ],
    },
    {
      c: "series",
      q: [
        "How do Lead to Cash and Mileage work together?",
        "Hvordan spiller Lead to Cash og Mileage sammen?",
      ],
      a: [
        "Mileage asks Lead to Cash which jobs and enquiries the driver is responsible for, and shows them as choices when a trip is started, so the driver picks a real customer job instead of typing an address. When the trip is saved, Lead to Cash stores the distance against that job or enquiry, so the driving sits next to the work it belongs to. Only the job reference travels: the GPS track stays in Mileage.",
        "Mileage spørger Lead to Cash, hvilke opgaver og henvendelser chaufføren er ansvarlig for, og viser dem som valg, når en tur startes, så chaufføren vælger en rigtig kundeopgave i stedet for at taste en adresse. Når turen gemmes, registrerer Lead to Cash afstanden på den opgave eller henvendelse, så kørslen ligger ved siden af det arbejde, den hører til. Kun opgavereferencen bevæger sig: GPS-sporet bliver i Mileage.",
      ],
      k: [
        "mileage driving trips gps job context reimbursement",
        "mileage kørsel ture gps opgave kontekst godtgørelse",
      ],
    },
    {
      c: "series",
      q: [
        "What does Nimble Operations see in Lead to Cash?",
        "Hvad ser Nimble Operations i Lead to Cash?",
      ],
      a: [
        "Only health, never content. Lead to Cash answers a fixed set of checks: are the database tables and indexes in place, is the encryption key configured, is a sender set up, and how many emails and form submissions succeeded or failed in the last 24 hours. That last part comes from a small rolling log that stores only channel, outcome and a timestamp for 48 hours. No customer data is read and nothing is decrypted. Operations Pro adds scheduled scans, alerts when something changes, trends over time and safe automatic repairs of problems the products themselves have marked as safe.",
        "Kun sundhed, aldrig indhold. Lead to Cash besvarer et fast sæt tjek: er databasetabeller og indekser på plads, er krypteringsnøglen konfigureret, er der sat en afsender op, og hvor mange e-mails og formularindsendelser lykkedes eller fejlede i de sidste 24 timer. Det sidste kommer fra en lille rullende log, der kun gemmer kanal, udfald og et tidsstempel i 48 timer. Ingen kundedata læses, og intet dekrypteres. Operations Pro tilføjer planlagte scanninger, varsling når noget ændrer sig, trends over tid og sikker automatisk udbedring af de problemer, produkterne selv har markeret som ufarlige.",
      ],
      k: [
        "operations health monitoring alerts telemetry privacy",
        "operations sundhed overvågning varsling telemetri privatliv",
      ],
    },
    {
      c: "series",
      q: [
        "What do Nimble Security and Nimble Backup add?",
        "Hvad tilføjer Nimble Security og Nimble Backup?",
      ],
      a: [
        "Security hardens the WordPress installation and supplies the two-factor authentication that the Lead to Cash sign-in understands, so the same login rules apply to customer data as to the rest of the site. Backup takes complete local backups of files and database — including the Lead to Cash tables — and can move the whole site to another server. Backups are stored on your own server; there is no external storage destination in the plugin.",
        "Security hærder WordPress-installationen og leverer den to-faktor-godkendelse, som Lead to Cash-login forstår, så de samme loginregler gælder for kundedata som for resten af sitet. Backup tager komplette lokale backups af filer og database — inklusive Lead to Cash-tabellerne — og kan flytte hele sitet til en anden server. Backups gemmes på din egen server; der er ingen ekstern lagringsdestination i pluginet.",
      ],
      k: [
        "security backup two-factor hardening restore migration",
        "security backup to-faktor hærdning gendannelse migrering",
      ],
    },
    {
      c: "series",
      q: [
        "Do I have to install all of them?",
        "Skal jeg installere dem alle sammen?",
      ],
      a: [
        "No. Every product works on its own, and Lead to Cash never requires the others. The integrations are dormant until both parts are installed — then they light up by themselves, with no configuration to connect them.",
        "Nej. Hvert produkt virker alene, og Lead to Cash kræver aldrig de andre. Integrationerne ligger stille, indtil begge dele er installeret — så tænder de af sig selv, uden opsætning for at forbinde dem.",
      ],
      k: [
        "standalone separate required optional",
        "alene separat påkrævet valgfri",
      ],
    },
    {
      c: "insights",
      q: [
        "Why does a colleague see different notifications than me?",
        "Hvorfor ser en kollega andre notifikationer end mig?",
      ],
      a: [
        "Because notifications follow responsibility. Enquiries, quotes, jobs and invoices reach the people responsible for the enquiry, customer or job behind them, calendar reminders follow the event's owner, and receipts are shown to everyone but the person who uploaded them. Operational failures and a waiting plugin update go to administrators only, since they are the ones who can act on them. Administrators also see everything else, so nothing is missed while an owner is away.",
        "Fordi notifikationer følger ansvaret. Henvendelser, tilbud, opgaver og fakturaer går til dem, der er ansvarlige for henvendelsen, kunden eller opgaven bag dem, kalenderpåmindelser følger aftalens ejer, og kvitteringer vises til alle andre end den, der uploadede dem. Driftsfejl og en ventende plugin-opdatering går kun til administratorer, da det er dem, der kan handle på det. Administratorer ser desuden alt det øvrige, så intet overses, mens en ansvarlig er væk.",
      ],
      k: [
        "notifications who receives responsible owner administrator differ",
        "notifikationer hvem modtager ansvarlig ejer administrator forskel",
      ],
    },
  ];

  const proItems = [
    {
      c: "forms",
      q: [
        "Where do I configure form integrations?",
        "Hvor konfigurerer jeg formularintegrationer?",
      ],
      a: [
        "In WordPress administration, open Lead to Cash → Form integrations. The hub detects supported form plugins, lists their forms and lets an administrator enable and map each form separately.",
        "Åbn Lead to Cash → Formularintegrationer i WordPress-administrationen. Hubben registrerer understøttede formularplugins, viser deres formularer og lader en administrator aktivere og mappe hver formular separat.",
      ],
      k: ["admin capture mapping connect", "admin opsamling mapping tilslut"],
    },
    {
      c: "forms",
      q: [
        "Which form plugins are supported?",
        "Hvilke formularplugins understøttes?",
      ],
      a: [
        "Native adapters are included for Contact Form 7, WPForms, Gravity Forms, Elementor Pro Forms, Avada Forms, Ninja Forms, Fluent Forms, Formidable Forms and Forminator.",
        "Der findes indbyggede adaptere til Contact Form 7, WPForms, Gravity Forms, Elementor Pro Forms, Avada Forms, Ninja Forms, Fluent Forms, Formidable Forms og Forminator.",
      ],
      k: ["cf7 wpforms gravity elementor avada ninja fluent formidable forminator", "cf7 wpforms gravity elementor avada ninja fluent formidable forminator"],
    },
    {
      c: "forms",
      q: [
        "What fields are required for form capture?",
        "Hvilke felter kræves til formularopsamling?",
      ],
      a: [
        "Map a name plus either an email address or phone number. You can also map work address, subject and message, and select the source and intent. Automatic suggestions should always be reviewed before enabling the form.",
        "Map et navn samt enten e-mailadresse eller telefonnummer. Du kan også mappe arbejdsadresse, emne og besked samt vælge kilde og intention. Automatiske forslag bør altid kontrolleres, før formularen aktiveres.",
      ],
      k: ["required name email phone intent fields", "påkrævet navn email telefon intention felter"],
    },
    {
      c: "forms",
      q: [
        "What if my form system is not listed?",
        "Hvad hvis mit formularsystem ikke står på listen?",
      ],
      a: [
        "Use the secured generic webhook on the same Form integrations page. Send the documented payload and event reference to the generated endpoint. The event reference prevents the same submission from creating duplicate enquiries.",
        "Brug den sikrede generiske webhook på samme side under Formularintegrationer. Send den dokumenterede payload og hændelsesreference til det genererede endpoint. Hændelsesreferencen forhindrer, at samme indsendelse opretter dublerede henvendelser.",
      ],
      k: ["api webhook custom form duplicate", "api webhook special formular dublet"],
    },
    {
      c: "email",
      q: [
        "How do I configure email senders?",
        "Hvordan konfigurerer jeg e-mailafsendere?",
      ],
      a: [
        "In WordPress administration, open the Lead to Cash system settings and add one or more SMTP sender accounts. Test the account and optionally restrict it to selected WordPress users.",
        "Åbn Lead to Cash-systemindstillingerne i WordPress-administrationen, og tilføj én eller flere SMTP-afsenderkonti. Test kontoen, og begræns den eventuelt til udvalgte WordPress-brugere.",
      ],
      k: ["smtp account password host port user", "smtp konto adgangskode server port bruger"],
    },
    {
      c: "email",
      q: [
        "How do I email a quote or invoice?",
        "Hvordan sender jeg et tilbud eller en faktura via e-mail?",
      ],
      a: [
        "Open the saved quote or finalised invoice and choose Send. Select an available sender, verify the recipient, subject and message, then send. The PDF is attached automatically; selected quote documents can also be included.",
        "Åbn det gemte tilbud eller den færdiggjorte faktura, og vælg Send. Vælg en tilgængelig afsender, kontrollér modtager, emne og besked, og send. PDF'en vedhæftes automatisk; valgte tilbudsdokumenter kan også medsendes.",
      ],
      k: ["send pdf attachment recipient subject message", "send pdf vedhæftning modtager emne besked"],
    },
    {
      c: "email",
      q: [
        "When is an invoice marked as Sent?",
        "Hvornår markeres en faktura som Sendt?",
      ],
      a: [
        "Lead to Cash changes the status after WordPress accepts the email for delivery. The activity history records the sender and recipient. A mail-server acceptance is not the same as proof that the recipient opened the message.",
        "Lead to Cash ændrer status, når WordPress har accepteret e-mailen til afsendelse. Aktivitetshistorikken registrerer afsender og modtager. Accept fra mailserveren er ikke det samme som bevis på, at modtageren har åbnet beskeden.",
      ],
      k: ["delivery status wp mail opened tracking", "levering status wp mail åbnet sporing"],
    },
    {
      c: "calendar",
      q: ["What can I add to the calendar?", "Hvad kan jeg lægge i kalenderen?"],
      a: [
        "Create meetings, inspections, follow-ups, internal appointments and other events. Events can have an owner, address, colour, recurrence, reminder and relation to an enquiry, quote, customer, job or invoice.",
        "Opret møder, tilsyn, opfølgninger, interne aftaler og andre begivenheder. Aftaler kan have ansvarlig, adresse, farve, gentagelse, påmindelse og relation til en henvendelse, et tilbud, en kunde, en opgave eller en faktura.",
      ],
      k: ["event meeting inspection reminder recurrence relation", "aftale møde tilsyn påmindelse gentagelse relation"],
    },
    {
      c: "calendar",
      q: [
        "Which calendar views are available?",
        "Hvilke kalendervisninger findes der?",
      ],
      a: [
        "Switch between month, week and day. You can filter by event type and employee, and return to today at any time.",
        "Skift mellem måned, uge og dag. Du kan filtrere efter aftaletype og medarbejder og altid vende tilbage til i dag.",
      ],
      k: ["month week day filter employee", "måned uge dag filter medarbejder"],
    },
    {
      c: "calendar",
      q: [
        "Do enquiry actions appear in the calendar?",
        "Vises henvendelseshandlinger i kalenderen?",
      ],
      a: [
        "The calendar shows the enquiry's Next action deadline as a related follow-up. Individual actions with their type, note and date remain visible in the enquiry timeline.",
        "Kalenderen viser henvendelsens Næste handling som en relateret opfølgning. De enkelte handlinger med type, note og dato forbliver synlige på henvendelsens tidslinje.",
      ],
      k: ["lead action followup schedule", "henvendelse handling opfølgning planlæg"],
    },
    {
      c: "reviews",
      q: [
        "How do review requests work?",
        "Hvordan fungerer anmeldelsesanmodninger?",
      ],
      a: [
        "Reviews shows customers with a completed job or paid invoice who have no recorded request. Create a draft linked to the customer, job or invoice, add the review URL and send it with a configured email account.",
        "Anmeldelser viser kunder med en afsluttet opgave eller betalt faktura, som ikke har en registreret anmodning. Opret en kladde knyttet til kunden, opgaven eller fakturaen, tilføj anmeldelseslinket, og send med en konfigureret e-mailkonto.",
      ],
      k: ["rating request link candidate customer satisfaction", "bedømmelse anmodning link kandidat kundetilfredshed"],
    },
    {
      c: "reviews",
      q: [
        "Can I record the received rating?",
        "Kan jeg registrere den modtagne bedømmelse?",
      ],
      a: [
        "Yes. Update the request when the customer responds and record a whole-number rating from 1 to 5. The review overview then includes it in the statistics.",
        "Ja. Opdatér anmodningen, når kunden svarer, og registrér en heltalsbedømmelse fra 1 til 5. Anmeldelsesoversigten medtager den derefter i statistikken.",
      ],
      k: ["stars score 1 5 completed", "stjerner score 1 5 gennemført"],
    },
    {
      c: "receipts",
      q: ["How do I upload a receipt?", "Hvordan uploader jeg en kvittering?"],
      a: [
        "Open Receipts on a phone or computer, optionally enter a useful name, then take a photo or choose a JPEG, PNG, WebP, HEIC or PDF file. Upload additional receipts one at a time.",
        "Åbn Kvitteringer på en telefon eller computer, angiv eventuelt et sigende navn, og tag derefter et billede eller vælg en JPEG-, PNG-, WebP-, HEIC- eller PDF-fil. Upload flere kvitteringer én ad gangen.",
      ],
      k: ["camera image scan pdf multiple upload", "kamera billede scan pdf flere upload"],
    },
    {
      c: "receipts",
      q: [
        "How are receipts organised?",
        "Hvordan organiseres kvitteringer?",
      ],
      a: [
        "Receipts are grouped by month. Each receipt keeps its chosen name, upload time and transfer status so the inbox can be reviewed systematically.",
        "Kvitteringer grupperes efter måned. Hver kvittering beholder sit valgte navn, uploadtidspunkt og overførselsstatus, så indbakken kan gennemgås systematisk.",
      ],
      k: ["folder month rename inbox status", "mappe måned omdøb indbakke status"],
    },
    {
      c: "receipts",
      q: [
        "Can receipts be transferred to accounting?",
        "Kan kvitteringer overføres til regnskab?",
      ],
      a: [
        "Yes, when an accounting integration is active. Send to accounting uploads the receipt file to the accounting system as a document for approval there: Dinero gets the file plus a purchase voucher in its inbox, Billy the file, e-conomic an attached document. The receipt then shows the reference it was given, or the error if it failed, and can be retried once the connection is corrected. There is also a Mark as transferred manually option for receipts you handled yourself.",
        "Ja, når en regnskabsintegration er aktiv. Send til regnskab uploader kvitteringsfilen til regnskabssystemet som bilag til godkendelse dér: Dinero får filen plus et kassebilag i bilagsindbakken, Billy får filen, e-conomic et vedhæftet dokument. Kvitteringen viser derefter den reference, den fik, eller fejlen hvis det mislykkedes, og kan prøves igen, når forbindelsen er rettet. Der er også en Markér som manuelt overført til kvitteringer, du selv har håndteret.",
      ],
      k: ["dinero billy transfer failure retry", "dinero billy overfør fejl prøv igen"],
    },
    {
      c: "accounting",
      q: [
        "Which accounting systems are listed?",
        "Hvilke regnskabssystemer står på listen?",
      ],
      a: [
        "Dinero, Billy and e-conomic have working adapters: they can be enabled and can transfer invoices and receipts and report payment status. QuickBooks Online, Xero, Sage, FreeAgent and FreshBooks can be set up and their connection reached, but they cannot be enabled yet — they need OAuth login flows that are not built. The settings say so plainly rather than pretending the transfer will work.",
        "Dinero, Billy og e-conomic har fungerende adaptere: de kan aktiveres og kan overføre fakturaer og kvitteringer samt melde betalingsstatus tilbage. QuickBooks Online, Xero, Sage, FreeAgent og FreshBooks kan sættes op, og deres forbindelse kan nås, men de kan endnu ikke aktiveres — de kræver OAuth-login, som ikke er bygget. Indstillingerne siger det ligeud i stedet for at lade som om overførslen virker.",
      ],
      k: ["provider integration xero quickbooks economic", "udbyder integration xero quickbooks economic"],
    },
    {
      c: "accounting",
      q: [
        "How do I test an accounting connection?",
        "Hvordan tester jeg en regnskabsforbindelse?",
      ],
      a: [
        "Choose the provider, enter the company or agreement ID and API credential, save the settings and run the connection test. Do not queue invoices or receipts until the test succeeds.",
        "Vælg udbyder, indtast virksomheds- eller aftale-ID og API-legitimationsoplysning, gem indstillingerne, og kør forbindelsestesten. Sæt ikke fakturaer eller kvitteringer i kø, før testen lykkes.",
      ],
      k: ["api token credential connection test queue", "api token legitimationsoplysning forbindelsestest kø"],
    },
    {
      c: "app",
      q: [
        "How do I install Lead to Cash as an app?",
        "Hvordan installerer jeg Lead to Cash som app?",
      ],
      a: [
        "Open Lead to Cash in a supported browser and select Install app when the option appears. The installed PWA opens the same self-hosted system in a standalone window; it does not create a separate cloud account.",
        "Åbn Lead to Cash i en understøttet browser, og vælg Installér app, når muligheden vises. Den installerede PWA åbner det samme selvhostede system i et selvstændigt vindue; den opretter ikke en separat cloudkonto.",
      ],
      k: ["pwa mobile home screen browser standalone", "pwa mobil hjemmeskærm browser selvstændig"],
    },
    {
      c: "app",
      q: [
        "How do PWA notifications work?",
        "Hvordan fungerer PWA-notifikationer?",
      ],
      a: [
        "Enable notifications from the notification panel and approve the browser prompt. Browser and operating-system permissions must both allow notifications. In-app notifications remain available even when system notifications are disabled.",
        "Aktivér notifikationer fra notifikationspanelet, og godkend browserens forespørgsel. Både browseren og operativsystemet skal tillade notifikationer. Notifikationer i selve værktøjet er stadig tilgængelige, selv om systemnotifikationer er slået fra.",
      ],
      k: ["permission push browser bell denied", "tilladelse push browser klokke afvist"],
    },
    {
      c: "calendar",
      q: [
        "Can I share my calendar with a colleague?",
        "Kan jeg dele min kalender med en kollega?",
      ],
      a: [
        "Yes. Use Share my calendar in the calendar view and pick who may see it, with read or edit rights. Shared calendars appear colour-coded per owner, and events you only have read access to open read-only. Otherwise you see your own calendar; administrators see all of them, and system deadlines are shown to everyone.",
        "Ja. Brug Del min kalender i kalendervisningen og vælg, hvem der må se den, med læse- eller redigeringsret. Delte kalendere vises farvekodet pr. ejer, og aftaler, du kun har læseadgang til, åbnes skrivebeskyttet. Ellers ser du din egen kalender; administratorer ser dem alle, og systemfrister vises for alle.",
      ],
      k: [
        "calendar sharing colleague read edit colours owner",
        "kalender deling kollega læse redigere farver ejer",
      ],
    },
    {
      c: "accounting",
      q: [
        "Can I see in Lead to Cash when an invoice has been paid?",
        "Kan jeg se i Lead to Cash, når en faktura er betalt?",
      ],
      a: [
        "Yes, for the three systems with a real adapter. Lead to Cash asks the accounting system once a day — and immediately when you press Fetch payment status — whether transferred invoices are settled, and marks them paid here when they are. If the accounting system reconciles against the bank, a payment registered there therefore finds its way back to the invoice in Lead to Cash on its own.",
        "Ja, for de tre systemer med en rigtig adapter. Lead to Cash spørger regnskabssystemet en gang i døgnet — og straks når du trykker Hent betalingsstatus — om overførte fakturaer er betalt, og markerer dem betalt her, når de er. Afstemmer regnskabssystemet mod banken, finder en betaling registreret dér altså selv vej tilbage til fakturaen i Lead to Cash.",
      ],
      k: [
        "paid payment status sync bank reconciliation poll",
        "betalt betalingsstatus synkronisering bank afstemning hent",
      ],
    },
    {
      c: "accounting",
      q: [
        "Who can see and change the accounting settings?",
        "Hvem kan se og ændre regnskabsindstillingerne?",
      ],
      a: [
        "Administrators only. API keys and secrets are stored encrypted and are never shown again after they are saved — you can replace a key, but not read it back.",
        "Kun administratorer. API-nøgler og hemmeligheder gemmes krypteret og vises aldrig igen, når de er gemt — du kan udskifte en nøgle, men ikke læse den igen.",
      ],
      k: [
        "permission administrator api key secret encrypted",
        "rettighed administrator api nøgle hemmelighed krypteret",
      ],
    },
  ];

  const items = isProEdition ? commonItems.concat(proItems) : commonItems;

  const normalize = (value) =>
    String(value || "")
      .toLocaleLowerCase(languageIndex ? "da-DK" : "en")
      .normalize("NFD")
      .replace(/[\u0300-\u036f]/g, "")
      .replace(/[^\p{L}\p{N}]+/gu, " ")
      .trim();

  const escapeHtml = (value) =>
    String(value ?? "").replace(
      /[&<>"']/g,
      (character) =>
        ({
          "&": "&amp;",
          "<": "&lt;",
          ">": "&gt;",
          '"': "&quot;",
          "'": "&#039;",
        })[character],
    );

  const categoryOrder = Object.keys(categories).filter((key) =>
    items.some((item) => item.c === key),
  );

  const root = document.createElement("section");
  root.id = "nimble-ltc-faq";
  root.className = "ltc-faq";
  root.innerHTML = `
    <button type="button" class="ltc-faq-trigger" aria-label="${escapeHtml(local(copy.triggerLabel))}" aria-expanded="false" aria-controls="ltc-faq-panel">
      <span class="ltc-faq-trigger-icon" aria-hidden="true">?</span>
      <span>${escapeHtml(local(copy.trigger))}</span>
    </button>
    <aside id="ltc-faq-panel" class="ltc-faq-panel" role="dialog" aria-modal="false" aria-labelledby="ltc-faq-title" hidden>
      <header class="ltc-faq-header">
        <div class="ltc-faq-heading">
          <span class="ltc-faq-mark" aria-hidden="true">?</span>
          <div>
            <div class="ltc-faq-title-row">
              <h2 id="ltc-faq-title">${escapeHtml(local(copy.title))}</h2>
              ${isProEdition ? `<span class="ltc-faq-edition">${escapeHtml(local(copy.pro))}</span>` : ""}
            </div>
            <p>${escapeHtml(local(copy.subtitle))}</p>
          </div>
        </div>
        <button type="button" class="ltc-faq-close" aria-label="${escapeHtml(local(copy.close))}">×</button>
      </header>
      <div class="ltc-faq-search-wrap">
        <label class="ltc-faq-search">
          <span class="screen-reader-text">${escapeHtml(local(copy.searchLabel))}</span>
          <svg aria-hidden="true" viewBox="0 0 24 24"><circle cx="10.8" cy="10.8" r="6.8"></circle><path d="m16 16 5 5"></path></svg>
          <input type="search" autocomplete="off" placeholder="${escapeHtml(local(copy.searchPlaceholder))}">
          <button type="button" class="ltc-faq-search-clear" aria-label="${escapeHtml(local(copy.clear))}" hidden>×</button>
        </label>
      </div>
      <nav class="ltc-faq-categories" aria-label="${escapeHtml(local(copy.searchLabel))}"></nav>
      <div class="ltc-faq-meta" aria-live="polite"></div>
      <div class="ltc-faq-results"></div>
      <footer class="ltc-faq-footer">${escapeHtml(local(copy.privacy))}</footer>
    </aside>
  `;
  document.body.appendChild(root);

  const trigger = root.querySelector(".ltc-faq-trigger");
  const panel = root.querySelector(".ltc-faq-panel");
  const closeButton = root.querySelector(".ltc-faq-close");
  const search = root.querySelector(".ltc-faq-search input");
  const clearButton = root.querySelector(".ltc-faq-search-clear");
  const categoryNav = root.querySelector(".ltc-faq-categories");
  const results = root.querySelector(".ltc-faq-results");
  const meta = root.querySelector(".ltc-faq-meta");
  let activeCategory = "all";
  let previouslyFocused = null;

  const renderCategories = () => {
    const choices = [
      ["all", local(copy.all)],
      ...categoryOrder.map((key) => [key, local(categories[key])]),
    ];
    categoryNav.innerHTML = choices
      .map(
        ([key, label]) =>
          `<button type="button" data-category="${escapeHtml(key)}" class="${activeCategory === key ? "is-active" : ""}" aria-pressed="${activeCategory === key ? "true" : "false"}">${escapeHtml(label)}</button>`,
      )
      .join("");
  };

  const renderResults = () => {
    const query = normalize(search.value);
    clearButton.hidden = !search.value;
    const matches = items.filter((item) => {
      if (activeCategory !== "all" && item.c !== activeCategory) return false;
      if (!query) return true;
      const haystack = normalize(
        [
          local(categories[item.c]),
          local(item.q),
          local(item.a),
          local(item.k || ["", ""]),
        ].join(" "),
      );
      return query.split(" ").every((token) => haystack.includes(token));
    });

    const answerLabel =
      matches.length === 1 ? local(copy.oneAnswer) : local(copy.answers);
    meta.textContent = `${matches.length} ${answerLabel}`;

    if (!matches.length) {
      results.innerHTML = `
        <div class="ltc-faq-empty">
          <span aria-hidden="true">?</span>
          <strong>${escapeHtml(local(copy.noResultsTitle))}</strong>
          <p>${escapeHtml(local(copy.noResultsText))}</p>
          <button type="button" class="ltc-faq-reset">${escapeHtml(local(copy.clear))}</button>
        </div>
      `;
      return;
    }

    const openMatches = Boolean(query && matches.length <= 5);
    results.innerHTML = matches
      .map(
        (item) => `
          <details class="ltc-faq-item"${openMatches ? " open" : ""}>
            <summary>
              <span class="ltc-faq-question">${escapeHtml(local(item.q))}</span>
              <span class="ltc-faq-chevron" aria-hidden="true"></span>
            </summary>
            <div class="ltc-faq-answer">
              <span class="ltc-faq-category-label">${escapeHtml(local(categories[item.c]))}</span>
              <p>${escapeHtml(local(item.a))}</p>
            </div>
          </details>
        `,
      )
      .join("");
  };

  const resetSearch = () => {
    search.value = "";
    activeCategory = "all";
    renderCategories();
    renderResults();
    search.focus();
  };

  const setOpen = (open) => {
    if (open) {
      previouslyFocused = document.activeElement;
      panel.hidden = false;
      trigger.setAttribute("aria-expanded", "true");
      root.classList.add("is-open");
      window.setTimeout(() => search.focus(), 0);
      return;
    }
    panel.hidden = true;
    trigger.setAttribute("aria-expanded", "false");
    root.classList.remove("is-open");
    if (
      previouslyFocused instanceof HTMLElement &&
      document.contains(previouslyFocused)
    ) {
      previouslyFocused.focus();
    } else {
      trigger.focus();
    }
  };

  renderCategories();
  renderResults();

  trigger.addEventListener("click", () => setOpen(panel.hidden));
  closeButton.addEventListener("click", () => setOpen(false));
  search.addEventListener("input", renderResults);
  clearButton.addEventListener("click", resetSearch);
  categoryNav.addEventListener("click", (event) => {
    const button = event.target.closest("[data-category]");
    if (!button) return;
    activeCategory = button.dataset.category || "all";
    renderCategories();
    renderResults();
  });
  results.addEventListener("click", (event) => {
    if (event.target.closest(".ltc-faq-reset")) resetSearch();
  });
  document.addEventListener("keydown", (event) => {
    if (event.key === "Escape" && !panel.hidden) setOpen(false);
  });
})();
