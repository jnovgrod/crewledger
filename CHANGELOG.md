# Changelog

## 0.8.14 – 2027-01-01
- **CrewLedger asks before it drops what you typed.** Anything in the office that closes or replaces an open panel now asks first when the panel has unsaved changes: the tabs, another row, the "+ New" buttons, Close and Cancel, and picking another job or year. Cancel leaves everything as it was. Before, only links and Back asked.
- **Reloading or closing the browser tab asks too**, with the browser's own question.
- **Buttons inside a panel keep what is typed in its other boxes.** Saving a follow-up, marking a quote won or lost, or marking a receipt paid no longer drops it. Saving a PO keeps the delivery being typed.
- **The Job dashboard is a tab of its own**, beside Jobs, and no longer one of the reports. The same people see the same cards. It keeps its own company, dates and open or closed jobs. Old links to it open the tab.
- **The last job numbers are links:** beside the QuickBooks buttons "Receipts that fit" and "This charge", and under the overtime week's pick list.
- Tab names no longer break over two lines on a laptop; on a narrow window the tabs go on to a second row.
- "Not set" on the job dashboard is readable (it was pale yellow).

## 0.8.13 – 2027-01-01
- **The remaining job, quote and PO numbers open what they name:** in the job and quote panels, on Approve time, Receipts, the PO list and the PO panel, QuickBooks, and the labor, overtime, cross-company, purchasing, commission and quote win rate reports. Most open beside the screen you're on, so its filters and anything typed there stay; the quote and job panels lead to each other's tab, and a PO opens under Purchasing.
- **Back returns to where you clicked**, with the panel that was open there.
- **A link asks before it drops unsaved changes** in the open panel. So does Back.
- A job or quote saved beside another screen shows its new values there at once.
- **Pay rates:** a line under "Starts" says that hours worked before that date keep the old rate, even if they're approved later.
- **Fixed:** the Pay rates tab could stay on "Loading…", depending on which people are ticked Supervisor (since 0.4.8).
- Who can open or change what is unchanged. Time-off codes, and numbers someone can't open, stay plain text.

## 0.8.12 – 2027-01-01
- **Job and quote numbers open what they name.** On the job dashboard the job number opens the job beside the cards, in the same panel as on the Jobs tab. On the Jobs tab the quote number opens the quote, and on the Quotes tab the job number opens the job. The browser's Back button returns to the list.
- **Every quote and job that belong together are linked.** A job that two quotes were won as shows both, and a quote that became several jobs shows each of them (before, only one). The search boxes find them by any of those numbers.
- **Jobs have a Folder column**, as quotes do: "Open" opens the office folder in Files in a new tab, "none" means no folder is linked. If a job's quote is no longer in CrewLedger, the Quote column links to the folder instead.
- A job saved from a report (the dashboard or job profit) shows its new values there at once.
- Who can open or change what is unchanged. People who only follow up quotes see the job number as plain text, as before.

## 0.8.11 – 2027-01-01
- **Receipts and supplier invoices are tied to the supplier on the list.** On the office form and on the phone, suppliers are suggested as the vendor is typed, and picking one ties the receipt to it. A store that isn't on the list can still be typed for anything paid by card, cash or personally.
- **An invoice to pay needs a supplier from the list** (office). If the name typed isn't one, the form offers "Same as …" the likeliest suppliers, any other supplier, or adding it as a new one. Invoices saved earlier with another name can still be changed.
- **CrewLedger learns other ways a supplier's name is written.** One click on "Same as …", on the receipt or under QuickBooks › Bills and card charges › Needs a look, remembers the name for that supplier. From then on receipts, bills and card charges with that name count as that supplier. The names are on the supplier's panel under "Also known as" and can be taken off. Anyone in the office can do both.
- A name that could mean two suppliers is never guessed.
- **Bills find the right QuickBooks vendor** when the vendor is there under one of the supplier's other names, and a payment already made to one of those names is noticed before a bill is sent. When several card charges fit a receipt, those paid to its vendor are listed first; the office still picks.
- Spend by supplier on the Reports tab puts a supplier's other names under the supplier. Receipts are found by the supplier's name as well as by what was typed.
- "Invoice not in yet" now lists only what was bought on terms from the phone, so an invoice the office enters without a number doesn't show there.
- **Upgrade:** receipts whose typed vendor clearly is one supplier of their company are tied to it (and the log says so). What was typed stays, unclear names are left alone, and nothing in QuickBooks changes. New column `aliases` on suppliers.
- Setup files and backups carry the names as `"otherNames": ["…"]`.

## 0.8.10 – 2026-12-31
- **People who only do payroll can use Approve time.** Since 0.8.7 the tab showed for them but stayed on "Loading…", so they couldn't see, close or reopen a pay period. They now see the period and its time; approving and sending back stay with timecard approvers, closing and reopening with payroll. When time is still waiting, they see how many entries are left before the period can close.
- **"Hours with an old job site" shows again** for approvers and payroll on Approve time (since 0.8.7 only administrators could read it, and they don't have that tab). Any of the three office roles can use Fix all.
- **The browser's Back button stays on the office page.** Each office tab, and each report on the Reports tab, is now in the address (for example `…/office#jobs` or `…/office#reports/winrate`), so Back and Forward move between the tabs you opened instead of leaving the office. A link or bookmark with a tab in it opens that tab; `…/office#quickbooks` still opens QuickBooks. A tab someone isn't allowed to see opens their first tab instead.
- **Receipts and supplier invoices without a PO can be changed on the office page again.** Since 0.4.7, saving any change to one (its job, amount, anything) said "That PO isn't open or doesn't exist." and nothing was saved, because the form sent "PO 0" for "no PO". POs stay optional: a receipt without one always saves.
- An invoice still linked to a PO that was cancelled, or is no longer there, saves too; the old link no longer sets the job, and the PO field shows it as "(cancelled)" or "(no longer there)" so it can be cleared. Only picking such a PO is refused.
- **Estimates sent to QuickBooks are dated with the local day.** The server's clock runs on UTC, so an estimate sent after about 7 pm Eastern was dated the next day (on December 31, the next year). It now takes the sending person's time zone, or the server's default time zone when the hourly read sends it. Bills already use the invoice's own date.
- The Jobs tab's button for making job chats and the Reports tab's "Where reports are saved" show only for administrators, the only people allowed to use them since 0.8.7. Before, others saw them and got an error.

## 0.8.9 – 2026-12-31
- **Setup files from before 0.8.7 give approvers their roles again.** A person marked `"isApprover": true` in a setup file gets all three office roles (approves time, payroll, administrator), the same as the 0.8.7 upgrade gave existing approvers. Since 0.8.7 such a person got no office access at all.
- A file that names any of the three roles (a backup download does) is taken as it is, and `"isApprover": false` takes no roles away. Without Overwrite, someone already in CrewLedger keeps their roles and the file's are listed as kept.

## 0.8.4 – 2026-12-27
- **Tell standing jobs apart when entering time.** Every list of jobs shows the job's description beside the customer (its part number when it has no description), so several standing jobs for one customer no longer look the same: the office's Add hours and Change menus, the crew sheets list, office changes and the payroll sheet's Detail tab.
- **Overhead codes say whose they are:** the company's code comes before the name, like "AB Shop" and "CD Shop", for everyone, on the phone, the office page, receipts, purchasing, reports and payroll. Searching for "AB Shop" on the phone finds it.
- **LWOP (time off without pay) can go in with 0 hours and no explanation**, on the phone, on crew sheets, from a time-off request and by the office. It starts at 0 hours; type hours for part of a day. Days entered with 0 hours show as "1 day" on Approve time and the payroll sheet. Everything else still needs hours and a note.
- The payroll sheet's Detail column "Customer" is now "What": the customer and description, or the overhead code's name.

## 0.8.3 – 2026-12-26
- **The material list comes from the job's estimate (.ods).** Its Material and Outside lines and the hardware list are offered with quantities for all the units; one click adds them. A **Material** tab in the file (Shape, Size, Grade, Length, Qty / unit, Unit, Weight, Parts, Note, Supplier type), when it's filled in, takes the place of the build-up's material lines. The file doesn't have to be called "estimate"; with several spreadsheets in the folder the office picks one.
- **Change the .ods and the list follows:** the job shows what's new, different or gone, and **Update the list** brings in the ticked ones. A wording or quantity changed in CrewLedger stays until the estimate changes that same thing. A line already on a PO never changes; it gets a flag. CrewLedger only reads the file.
- **The estimate's notes and prices stay in the office.** Remarks in brackets are left out of what a supplier sees; the wording can be changed.
- **Supplier types** (stainless, laser cutting, hardware...): each line gets one from its words, each supplier can have several. One button ticks all lines of a type, and only suppliers of that type are offered. Ask someone new and CrewLedger can remember what they do. The list of types can be edited (Purchasing > Suppliers).
- **Ask for prices on an open quote**, before the job is won. The list and the requests move to the job when it's won.
- **Drawings on the email:** attach PDF, DWG, DXF, STEP and picture files from the job's folders to a quote request or PO, up to 20 files and 15 MB. Files that look like quotes or costs are marked and ask first.
- The list shows which suppliers were asked about each line.
- **Estimates with Material and Hardware tabs that add up into the build-up** (named totals `est_material_tab` and `est_hardware_total`) are read tab by tab: the carried-over totals are never offered as something to buy, and the build-up's own material lines still count.
- **Target margin at Won** comes from the estimate's total cost and sell price. A job marked up more than 100 % used to get a margin near zero.
- **Job profit:** the estimated material and outside work now covers all the units; it was the amount for one.

## 0.8.2 – 2026-12-26
- **Email purchase orders and quote requests to suppliers** from CrewLedger. **Email to supplier** on a PO, **Email** on a quote request, or **Make and email** when asking several suppliers: one email each, one after the other. The message is filled in (greeting, number, needed by, your name) and can be changed before it goes.
- **It goes from your own mailbox**, connected once in Nextcloud's Mail app, so the copy is in your Sent folder and replies come to you. CrewLedger never sees the password. With more than one mailbox, the one last used for that company is offered first.
- **The PDF is always the PO as it stands:** if the PO changed since its last PDF, a new one is made first and the message says it's a revised PO. A cancelled PO's message and PDF say so. Sending the same PDF again asks first.
- **"Sent" means the mail server took it.** A message that didn't go says why and can be sent again; one CrewLedger can't be sure about says so. The PO shows every email: who, to whom, when and the message. The lists have an **Emailed** column.
- **Quote requests also come as a PDF** beside the editable .odt. If the .odt was changed in Files afterwards, the message offers the changed .odt instead of the PDF.
- A new address typed on a message can be kept on the supplier.
- Quote requests, PO PDFs and deliveries made in the evening are dated today where you are (they could get the next day's date).

## 0.8.1 – 2026-12-26
- **Time off ahead of time:** PTO, LWOP (time off without pay) and holiday can be entered for days still to come, through December 31 of next year: on the phone (Day and Week) and by the office (Approve time › + Add hours). Every other code still refuses future days, and so do crew sheets. PTO left counts what's booked ahead. The person can change it until it's approved with its pay period. Approve time lists **Time off ahead** (later pay periods) with Change and Remove. A pay period that hasn't started can't be closed; closing the current one early names the time off still to come that goes on its payroll sheet.
- **Hours from a time-off request:** after sending a request the phone offers to enter its hours: PTO or LWOP, hours a day, which days. Cancelling the request offers to take them off again (approved ones stay).
- **LWOP:** the code UNP shows as LWOP on the phone, the office page, payroll sheets and reports. The stored code stays UNP, so backups and setup files work as before.
- **Spell check** on "Work done", notes, reasons and descriptions, on the phone and the office page, the same on every device. Misspelled words are underlined; suggestions show under the box. Part and job numbers (anything with a digit) and short all-capitals words are never marked. **It's a shop word** teaches a word to everyone; the office can take one off (Companies tab › Shop words). Names of customers, people, job site towns and (for the office) suppliers count as spelled right. The word list comes from SCOWL and is part of the app; nothing typed is sent anywhere to be checked.
- **Supplier invoices to QuickBooks bills:** **Send to QuickBooks** on an invoice, or **Send all ready** on the QuickBooks tab › **Bills and card charges**; each company can also turn on sending every hour. The bill goes to the supplier's vendor with the invoice number, date, due date, the PO number in the memo, one line on the job, and the PDF or photo attached. The job and the vendor are added to QuickBooks first if they're missing. The line's category is the one picked on the invoice, else the supplier's own, else the company's category for jobs or for overhead.
- **Nothing is counted twice:** a sent invoice isn't sent again; a bill QuickBooks already has with the same vendor and number is linked; and when QuickBooks already has an expense for the same amount to the same payee, CrewLedger stops and offers to link the invoice to it. A bill someone changed, paid or deleted in QuickBooks is left alone. **Update the bill** corrects one nobody has touched.
- **Paid status comes back:** a bill paid in QuickBooks shows the invoice as paid with the payment's date. Invoices with a bill are marked paid only by QuickBooks.
- **Card receipts matched to card charges** by card, exact amount and date (1 day before to 5 days after the receipt). When only one of each fits, the charge gets the job and the photo at the next hourly read; when several fit, the office picks. The charge's category, payee and amount are never changed, and a charge that already has another job is left alone.
- **Month end** (QuickBooks tab › Bills and card charges): charges with no receipt, card receipts with no charge and why, invoices not in QuickBooks yet, and what needs a look; saved as .ods.
- **Approve time** says "Site hours all match their jobs" when they do, and why there's no Fix all button when a job's own state has to be corrected first.
- Connecting a company to a different QuickBooks file also clears the items picked for estimates, the bill categories and card accounts, and any "paid" that came from the old file.
- The first read after this update reads QuickBooks in full again.

## 0.8.0 – 2026-12-20
- **Estimates to QuickBooks:** **Send to QuickBooks** on a job now also makes a QuickBooks **estimate** on the job's sub-customer, numbered as the job, so it can be turned into an invoice in QuickBooks. One line: the part number and rev with the description, qty × unit price (or the sold value as one line when there's no qty and price), on the QuickBooks product or service picked for the job's type of work. The customer PO and due date go in the estimate's message. New jobs sent automatically get their estimate too. A job with no price goes without one, and says why.
- **Items for estimates** on the QuickBooks tab, per company: which QuickBooks product or service each type of work (fabrication, machining, fab and machining, field, anything else) uses. Products and services are read with the customers and suppliers. Set by people who see pay rates.
- **The job panel shows the estimate** (number, amount, status read from QuickBooks). While it's **Pending**, **Update estimate** changes the same estimate; once it's accepted, closed or invoiced in QuickBooks, CrewLedger leaves it alone.
- **The phone tells jobs apart:** saved time on My day, the week and crew sheets shows the job's description (standing jobs of one customer were all alike), and people who work for both companies see the company code before each job and overhead code.
- **Receipts on closed jobs, from the office:** the office receipt form lists closed jobs too (after the open ones, marked "closed") for supplier invoices that come in after the job is invoiced. The phone still lists open jobs only. Receipt lists show the job description too.
## 0.7.5 – 2026-12-20
- **Connecting a company to a different QuickBooks file clears the old file's links:** when a company that was connected to one QuickBooks file (for example Intuit's sandbox company while testing) is connected to another (the real one), its job, customer and supplier links and the figures read from the old file are cleared, so nothing points at the wrong records. The connected page says so, and it's logged. Reconnecting the same file keeps everything. CrewLedger's own jobs, customers and suppliers aren't touched.
- **QuickBooks tab** also shows the **Connect/Reconnect URL** (opens the office straight on the QuickBooks tab) and the **Host domain**, to paste into Intuit's App URLs.
## 0.7.4 – 2026-12-20
- **Office corrections:** on Approve time an approver can **add** hours for anyone, and **change** (date, job, hours, where, work done) or **remove** anyone's hours, crew-sheet lines included. A reason is required. Changed and added hours count as approved by the approver. Changing a crew-sheet line's date, job or where takes it off the crew sheet. Closed pay periods and closed jobs must be reopened first. Every change is logged with what it was before.
- **The person sees it:** their phone shows each change (what it was, what it is now, why and who) with a **Seen** button; when they tap it is recorded. Payroll isn't held up waiting.
- **Marked on payroll:** Approve time shows the change and whether it's been seen; the payroll sheet's Detail tab has an Office change column and lists hours removed by the office (not counted).
- **Salaried people on the payroll sheet** show "Salary" with "–" for hours; their PTO, holiday and unpaid time off still show, and the hour totals are hourly people only.
- **Closing a pay period early has to be confirmed:** before its last day is over, Close pay period says how many days are left and asks "Close it anyway?".
## 0.7.3 – 2026-12-19
- **Invoiced (we have terms) on phone receipts:** suppliers on Purchasing › Suppliers get a **We have terms** tick (and the terms, e.g. Net 30) for each company that buys there. On the phone, a receipt on that company's job can then be marked **Invoiced (we have terms)**: pick the supplier from that company's terms list, photo the counter ticket or packing slip, and type the amount if it shows one. The office Receipts tab lists these as **invoice not in yet**; when the supplier's invoice comes, the office adds its number, due date and final amount to the same receipt, so the cost is counted once. Suppliers without terms (or not active) can't be picked; the phone shows names and terms only, never account numbers.
- Backups and setup files carry each supplier's terms (`"terms": {"LT": "Net 30"}`).
## 0.7.2 – 2026-12-19
- **Payroll sheets go to the payroll reports folder:** closing a pay period saves the payroll sheet (and the sales rep sign-off sheet) in the payroll reports folder set on the Reports tab, in a folder per company and year (e.g. LT/2026). Without that folder, or if the person closing can't add files there, it goes to their own Files › CrewLedger/Payroll as before, and the screen says why.
- **Hours with an old job site:** Approve time lists site hours saved with a place that isn't their job's site now (hours entered before the job's town or state was corrected), with what they were saved as, their dates and the closed pay periods they're in. **Fix all** gives them the job's site and says which pay periods to reopen and close again for new payroll sheets. Jobs whose state isn't a US state are listed to correct on the Jobs tab. Approvers only; logged.
- **States are picked from a list:** job site and shop states are chosen from the US states (nearby ones first) on the office forms and the phone, and anything else is refused, so a county can't be typed in as a state. A saved state that isn't a US state shows as such so it can be corrected.
## 0.7.1 – 2026-12-19
- **Customer PO # at job intake:** + New job asks for it, and so does Won (Quotes tab). It may be left empty; the Jobs list has a Customer PO column that shows “no PO yet” on open jobs until it’s typed in. A job won by moving its Deck card starts with no PO yet.
- **Office staff:** a person setting for office people who work on jobs and quotes (add and edit, Won/Lost, job chats), purchasing, receipts, the QuickBooks tab (not keys or connecting) and the reports without anyone’s time or pay (job profit without labor, quote win rate, quote pipeline, open POs and spend). They never see time, approvals, payroll, people, PTO, pay rates or labor cost.
- **Quotes started on the phone:** foremen (crew leaders) can always start them; others when ticked. The form asks what company, who it’s for (customer, then the contact person and phone), a short description, then photos. What was asked is posted in the quote chat, and the photos are filed in the quote’s Pictures folder and posted in the chat. “Add photos” on each open quote sends more later. Quotes keep the contact and phone (also on the office quote form).
- **A week after closing:** a job closed in the last 7 days still takes time as usual (no “added work” question, not held), shows with the open jobs on the phone marked “closing”, and the office is told until when when closing it. After the week, hours on it are held until it’s reopened, as before.
- **Correcting a job’s site updates its hours:** when a job’s site town or state is changed, every hour recorded as worked at that job site takes the new place, in closed pay periods too. The office is told how many changed and which ones were in pay periods already closed (their payroll sheet went out with the old place). Shop hours aren’t touched; logged.
- **Crew sheets approved or sent back as one:** approving, un-approving or sending back any line acts on the whole sheet, everyone on it; a sheet with a line that can’t be approved (held on a closed job, sent back, closed pay period) isn’t approved in part. Approve time has a Crew sheets list with Approve sheet / Un-approve sheet / Send sheet back; “Approve all without flags” leaves out a sheet with any flagged line.
- Fixed: re-saving a crew sheet after taking off its first line failed.

## 0.7.0 – 2026-12-13
- **QuickBooks Online** (new QuickBooks tab, for the office). Each company connects to its own QuickBooks file through one Intuit developer app: save the app's client ID and secret, paste the redirect, launch and disconnect addresses shown on the tab into the Intuit app, then press **Connect to QuickBooks** and sign in as an admin of that QuickBooks company. Keys, connecting, disconnecting and the per-company settings are for people who see pay rates. The secret and sign-in tokens are stored encrypted.
- **Read every hour** (and on **Read from QuickBooks now**): customers, sub-customers, vendors, invoices, credit memos, sales receipts, payments, bills, vendor credits, checks and card charges, from a "read from" date (default January 1). After the first read only what changed is asked for. Charges still in the bank feed's "For review" list show up once accepted in QuickBooks. Errors show on the tab with Intuit's reference.
- **QuickBooks keeps the customer and vendor lists.** Job customers link to QuickBooks customers by name (case, punctuation and Inc/LLC ignored), jobs to the sub-customer whose name starts with the job number, suppliers to vendors. Names that could match more than one are left for you to pick; you can link or unlink anything by hand.
- **Jobs go to QuickBooks as sub-customers** named "number description" under their customer (Send to QuickBooks on a job or on the tab, Send all open jobs, or "Add new jobs to QuickBooks automatically" per company). A customer QuickBooks doesn't have is added first. Suppliers can be added as vendors. CrewLedger never changes or deletes anything in QuickBooks, and doesn't write bills or charges.
- **Job panel:** what QuickBooks has on the job: invoiced, paid, open balance, job costs tagged with it, and its invoices.
- **Reports:** job profit gets Invoiced and Paid columns (profit still uses the sold value). New, for people who see pay rates, one company at a time: **Company month** (the QuickBooks profit and loss by month next to CrewLedger job hours and paid hours, utilization, gross profit and break-even per job hour) and **Sales rep commission** (payments on the sales rep's jobs in a range, with an optional commission percent per company). Both save to the payroll reports folder.
- The backup includes which QuickBooks names each customer, job and supplier is linked to; never the tokens or what was read.
- Tips for the new screens.

## 0.6.0 – 2026-12-13
- **Tips on the office screens:** a small **?** beside labels, column headings and section headings that need explaining (Labor cost, Pay rates, PTO, Reports, Jobs, Quotes, Purchasing, Companies, People, Back up and load). Hover, tap or tab to it to read what's being asked for and where the number comes from, e.g. a person's own health premium is the carrier's total monthly premium for them, before the split.
- **More reports** on the Reports tab, each saved as .ods:
  - **Quote win rate:** quotes dated in a range, won ÷ (won + lost) by count and by dollars, by company, estimator, type of work, customer and month.
  - **Quote pipeline:** open quotes by age (0–30, 31–60, 61–90, over 90 days) with their value, follow-ups due and past-due quotes.
  - **Overtime:** hours over 40 by person and week, the job each week's premium is charged to, and totals by job. The premium in dollars only for people who see pay rates.
  - **Hours by state and locality:** each person's hours by state and county or city (job site, or the shop's town), for the company that pays them, for withholding. Wages only for people who see pay rates.
  - **Cross-company:** hours one company's people worked on the other company's jobs, receipts one paid on the other's jobs, and equipment on crew sheets, with a monthly intercompany bill each way at cost (labor at job cost per hour for people who see pay rates).
  - **PTO:** the PTO tab's table for a year, by company.
  - Reports with wages or labor cost go to the payroll reports folder; the rest to the reports folder.
- **A quote's date and value:** quotes have a quote date and a quoted value ($). Empty value = the total read from the quote's estimate (read again whenever the estimate changes, and when the quote is marked lost); a won quote counts at its job's sold value. Existing quotes get their date from an old-style quote number (991204-01-…) or their Deck card. Setup files can carry `quoteDate` and `quoteValue`.
- Fixed: a new quote's job code and site county, typed on the Add quote form, weren't saved.
- Company month and the sales rep's commission wait for QuickBooks Online; prevailing-wage forms come with certified payroll.

## 0.5.1 – 2026-12-12
- **The customer's order on each job** (Jobs tab › a job): customer PO number, part number, revision, quantity, unit price, due date and a due-date note (e.g. "Multiple releases"), ship date, partial shipment, and **where it sits** (supplier, outside processor or "outsourced"). The PO number, unit price and the typed sold-value note stay in the office; the phone never gets them.
- **Setup files take these fields too, plus the sold value and hour budget.** A reload fills only empty fields, as before. The sold value is an exception: the order total from the file replaces a value read from the estimate at Won (the estimate's figure stays in its saved totals), but a sold value typed in CrewLedger is kept unless Overwrite is ticked. Loading a sold value is logged.
- **Health premium per person:** a plan entry (Labor cost › a worker › Insurance) can carry that person's own monthly premium, for plans priced per person (e.g. by age). The plan's split still applies: a company % of the person's premium, or the employee's set amount for the tier with the company paying the rest. Empty = the tier's premium. At renewal, add a new line from its date.

## 0.5.0 – 2026-12-12
- **New Reports tab** (office: approvers and admins). Each report runs for one company or all of them combined, for a date range, and saves as a .ods file.
  - **Job profit:** jobs closed in a date range (or open jobs to date), with whole-job figures: approved hours against the hour budget, hours not approved yet, materials and outside costs (receipts and supplier invoices), what's still committed on open POs, labor (each hour × that worker's job cost per hour from the Labor cost tab), the overtime premium, contribution, margin against the target margin, and contribution per hour. Totals per company and combined. Labor and profit are only shown to people who see pay rates; other approvers see hours and materials.
  - **Overtime weeks:** hours over 40 in a week cost half the pay rate more (plus payroll taxes). For each week, pick the job that caused it (a hot job) or spread it over the week's jobs by their hours. Weeks not picked are spread and marked. The choice is kept and logged.
  - **Labor cost by job and person** (people who see pay rates): hours, job cost per hour, labor and overtime per job and person.
  - **Overhead and utilization:** hours per person on jobs, standing jobs, quoting and each overhead code, PTO, holiday and unpaid time; utilization = job hours ÷ (job + overhead hours).
  - **Workers' comp** (people who see pay rates): straight-time wages and hours per comp class, shop vs site, by state, with the rate and an estimated premium; per quarter or policy year. The overtime premium is listed apart. PTO and holiday pay go to the class where the person worked more hours. Salaried pay is split by hours.
  - **Open POs and spend by supplier:** open POs with what's not invoiced and how much has come in; spend by supplier for the range (invoices on a PO count under its supplier).
- **Sold value, hour budget and target margin can be typed on a job** (Jobs tab › the job), for jobs without an estimate or after a change order, with a note. The estimate's figures are kept; every change is logged.
- **Closing a job now records the day it closed.** Jobs closed earlier use their last hours or receipt in the job profit report (marked).
- A purchase from another of the companies (its name as the vendor) is marked and left out of combined totals.
- **Where reports are saved** (Reports tab): a reports folder and a payroll reports folder (the payroll one set only by people who see pay rates), and the name used for all companies together. Reports with wages or labor cost go to the payroll reports folder. Files are never overwritten. Without a folder, a report goes to your own Files › CrewLedger/Reports.
- Backup download holds the overtime choices; merging people moves them.

## 0.4.9 – 2026-12-11
- **New Labor cost tab** (only people who see pay rates), moved out of Pay rates. Four views:
  - **Workers:** each worker's pay, comp classes, insurance, and per hour worked: fringe, payroll taxes, workers' comp, other costs and **job cost**, with the % added on top of pay. Click a worker for the full breakdown per hour and per year, and to set their comp classes, plans and other benefits.
  - **Workers' comp:** each company's class codes with rates per $100 of payroll, from a date (a renewal is added from its date; the old rate stays). Each worker has a **shop class** and a **field class**; wages are split between them by the share of hours on site (typed, or from the worker's shop and site hours over the last 12 months).
  - **Insurance plans:** health, dental and vision plans per company, with tier premiums (employee only, + spouse, + child(ren), family), split either as a **company %** or as a **set amount the employee pays** with the company paying the rest. Each worker is put on a plan and tier (or waived) from a date. The company's share counts as fringe.
  - **Taxes and company costs:** **payroll taxes worked out per worker** on yearly wages up to each wage base: Social Security, Medicare, FUTA (2026 and 2027 figures built in, can be overridden), **state unemployment** at the company's own rate (Maryland and Virginia wage bases built in), Maryland FAMLI where an employer rate is entered. Paid holiday and paid hours. **Other company costs** as a yearly or monthly total **spread over everyone's hours**, or % of wages, or $ per hour.
- **As of** date on every view, to see next year's figures.
- Payroll taxes and workers' comp typed as a % in 0.4.8 are no longer used (listed on the Taxes view to remove); a typed health line is replaced by a plan entry.
- Pay rates tab: pay only, with the fringe per hour column; a link to the person's labor cost.
- Backup download holds the labor cost set-up for people who see pay rates.

## 0.4.8 – 2026-12-10
- **Benefit value per hour, worked out** (Pay rates tab, only people who see pay rates). Per person, dated lines for what the company pays: health insurance ($ per month or year), dental/vision, life/disability, 401(k) or other retirement (% of wages or dollars), other bona fide benefits ($ per hour worked). When a cost changes (health insurance goes up), add it again with the same name from the new date: the numbers change from that date and the old amount stays in the history. Amount 0 = stopped.
- **PTO and paid holidays** are counted as benefits too: PTO hours from the PTO tab and the company's paid holiday hours, at the person's pay rate.
- **Annualization (prevailing-wage fringe):** a year's cost is spread over the hours the person works in the year, on all work (paid hours − PTO − holidays, or a figure typed for the person). The panel shows hours worked so far (from CrewLedger's time entries, PTO, holidays and unpaid time off left out), what that's on track for, and flags when the person is on track to work fewer hours than planned, with the credit at those hours. Projections start once there are 60 days of hours.
- **Two numbers per person:** fringe credit per hour (used by the prevailing-wage check instead of the typed benefit value, once a person has benefits entered) and job cost per hour (pay + benefits + the company's payroll taxes, workers' comp and other job costs, which never count as fringe).
- **Company hours and job costs** (Pay rates tab): paid holiday hours per year, paid hours per year (default 2080), and dated job-cost lines (% of wages or $).
- **Supervisor** (People tab): pay rates can be given only to people ticked Supervisor (the first person who turns them on for themselves is the exception).
- The backup download holds benefit lines for people who see pay rates.

## 0.4.7 – 2026-12-10
- **Purchasing** (office tab "Purchasing", approvers and admins): **By job**, **Purchase orders** and **Suppliers**
- **Supplier list**: one list for every company. Each supplier has a contact, email, phone, address and notes, and a tick for each company that buys there with that company's account number (a supplier that won't ship to a company just isn't ticked for it). Suppliers are never removed, only marked not active. Load them from a spreadsheet (.csv, .ods or .xlsx with a heading row, e.g. a QuickBooks vendor list: name, contact, email, phone, address or street/city/state/zip, account number, notes) or from a `suppliers` list in the setup file; suppliers already on the list only get empty fields filled in unless you tick Overwrite
- **Material list per job** (or per overhead code for stock): shape, size or stock size, grade, length, quantity, unit, weight, part count and note. Add lines one by one or paste them from a spreadsheet. Each line shows which PO it's on
- **Quote requests**: tick material lines, pick one or more suppliers (only those ticked for the job's company), ship to the shop, the job site or another address, date needed and a note. CrewLedger makes an editable .odt for each supplier, with the company logo and address, our account number and the tax-exempt note, filed in the job's office folder › Purchasing. The office emails it. The customer's name isn't on it
- **Purchase orders**, made by the office: number = job + letter (5100-A, 5100-B …; stock: the overhead code, 0099-A), supplier, ship-to (address printed on the PO, editable), PO date, date needed, the supplier's quote number, lines (from the material list, a quote request, or typed) with quantity, unit and unit price (to 4 decimals), and a note. **Make the PDF**: the company's logo, address, PO number, vendor and ship-to, lines and total, the tax-exempt note, the company's terms and who ordered it, filed in the job's office folder › Purchasing (stock and jobs without an office folder: the company's purchasing folder › year). Making it again after a change saves "rev 2" and keeps the earlier one. The office emails it to the supplier. POs are open, closed or cancelled (a PO with material received or invoices linked can't be cancelled; close it). Closed and cancelled POs can't be changed until reopened
- **Receiving**: the office (on the PO) or anyone on the phone (Receipts › "Receive material on a PO") counts what came in on each line; part deliveries are fine, more than ordered is allowed with a note. An optional packing slip photo is filed with the job's purchasing papers (by someone in the office when the person receiving can't see that folder). The phone shows lines and quantities only, no prices. The office can take back a delivery entered by mistake
- **Supplier invoices linked to their PO**: a supplier invoice (or a card receipt for material ordered ahead) can name its PO; it then goes on the PO's job. The PO shows its total and what's been invoiced, and flags an invoice total more than 2% or $50 (whichever is larger) over the PO, or under it once the PO is closed or everything is in. The receipts list and its spreadsheet show the PO number
- New company settings: address for POs and quote requests, logo file, tax-exempt note, terms printed on POs, purchasing folder
- **Download all data** now also holds suppliers (loadable back as a setup file), material lists, quote requests, POs and their lines, and deliveries
- The built-in PDF writer can now place JPEG and PNG pictures (including see-through PNG backgrounds)

## 0.4.6 – 2026-12-10
- **PTO** (vacation and sick time in one balance). The office enters each person's hours for the year on the new **PTO** tab (usable from Jan 1), plus carryover only when the person asks (the tab offers last year's hours left) and adjustments (which may take hours away). Hours used are the person's VAC hours that year. The phone's Time off section shows hours given, used and left (and next year's once entered); picking VAC shows what's left, and saving PTO hours says what's left, or how far over. Going over is allowed. A line entered by mistake can be taken back (it stays in the log)
- **Unpaid time off**: a new code **UNP** next to VAC at every company (added on update and when a setup file is loaded). It's recorded, not paid, not taken from PTO and not counted toward overtime. Payroll sheets show it in an "Unpaid time off" column outside Total; the Vacation column is now "PTO". A VAC code still described as just "Vacation" now reads "PTO (vacation or sick)"
- **Pay rates**: hourly rate or yearly salary from a date, plus benefit value per hour, with cost per hour (salary over 2080 hours). On the new **Pay rates** tab, seen only by people ticked "Sees pay rates", not by approvers or Nextcloud admins as such. The first person (an approver) turns it on for themselves; after that only someone who sees rates can give or take it away. Changes and removals are logged. Payroll sheets don't show rates
- **Prevailing wage per job**: on a job ticked "Prevailing wage job", the office records the wage determination (number and date), contract number, prime contractor and the overtime rule (over 40 a week, or over 8 a day too), and the job's rates: classification, base and fringe per hour, optionally from a date. Another job's rates can be copied in when the same determination comes up again. Each person has a prevailing-wage classification (People tab). People who see pay rates can check pay against the rates for a date range: only site hours count, pay above base counts toward fringe, any shortfall is extra cash owed, pay below base is flagged. When a pay period closes, the payroll sheet gets a "Prevailing wage" tab with the check (or only the site hours, if whoever closes it doesn't see pay rates)
- **Sales rep sign-off sheet**: when a pay period closes, a PDF of the hours on the sales rep's jobs (SP-numbered or ticked "Sales rep's job": date, person, job, hours, work done, totals, signature and date lines; no money) is saved next to the payroll sheet. Approvals show the rep's hours before closing (with a preview) and, once closed, "Print the sheet" and "Mark signed" (optionally adding the signed scan, saved next to the sheet). Payroll isn't held up for it. Reopening the period renames the sheet "replaced" and clears the signature (logged); closing again makes a fresh one. New company setting "Sales rep's name" for the sheet
- **Download all data** now also holds prevailing-wage rates, receipts, time-off requests and PTO hours, and pay rates for people who see them
- Merging two people now also moves their receipts, time-off requests, PTO hours and pay rates

## 0.4.5 – 2026-12-10
- The phone app has three sections at the bottom: **Timesheet** (Crew / My day / Week for foremen, Day / Week for everyone else), **Receipts** and **Time off** (plus Quotes for people who start quotes)
- Phone receipts are simpler: always a receipt, bought by the person entering it, paid by company card unless they pick paid personally or company check or cash; no invoice number or due date (supplier invoices stay in the office)
- **Time off requests** from the phone: first and last day (a date picker) and a reason. Posted by the person in their company's time-off chat (company setting "Time off chat": the chat's link or exact name), so everyone sees who is off when; the person is added to the chat if needed. The phone shows who's off coming up and your own requests; cancelling posts "Not off … after all". Requests are noted, not approved

## 0.4.4 – 2026-12-09
- **+ New job** (Jobs tab) gives the next job number from the company's counter, the same way Won does (leave the number empty; type one only for an odd case, or tick "Sales rep's job" and type his number). It then makes the office folder `<Jobs folder>/<year>/<number> Customer description`, the crew folder, the job chat and a Deck card in Won, and shows how each step went, with "Retry steps that didn't work". Overhead codes and standing jobs are added with "+ Overhead or standing job" (the old form)
- Setup file: `quoteNext` on a company sets where this year's quote numbering starts (e.g. 201 for AB26-201), only while that counter hasn't started; the load lists what it did. Job numbering needs nothing: it continues after the highest job number already loaded
- Jobs tab: a site with a state but no town no longer shows "null, MD"
- **Receipts and supplier invoices** (phone and office "Receipts" tabs). Anyone with a login takes a photo (or picks a file or PDF; several pages are fine), picks the job or overhead code (today's job first), says how it was paid: company card (picked from the company's cards), paid personally, invoice to pay (with invoice number and due date) or company check or cash, and adds vendor, amount and date. The file is filed as "<date> <vendor> <amount>" in the job's office folder › Receipts, or for overhead and jobs without a folder in the company's receipts folder › year › month (a new company setting), by someone in the office when the person adding it can't see that folder. Photos are shrunk on the phone and sent in pieces, so a server's upload limit doesn't matter
- If the server can read text from pictures (Nextcloud Assistant OCR), vendor, date and amount left empty are filled in from the receipt; what someone typed is never replaced
- Office Receipts tab: by company, month, still owed (to pay back / unpaid invoices) or settled, how paid, and search; totals; edit any field; mark an invoice paid or a personal purchase paid back (with the date); download the list as a spreadsheet. The person who added a receipt can change or remove it until the office has paid it; removing takes it off the list and leaves the file where it's filed
- Company settings "Receipts folder" and "Company cards"

## 0.4.3 – 2026-12-09
- Paid by both companies **from a date**: People › "Both companies pay from". Before that date the main company pays for all their hours; from it, each company pays for its own. The People list shows both companies (e.g. "AB + CD")
- Loading a setup file again now ticks a setting the file has ticked if it was unticked here (0.4.2 kept the "no", so "works for both companies" didn't stick for someone already on the list). Active and approver are still never changed by a reload
- Quoting time: hours on a quote go on the company's Quoting code (e.g. 0099) with the quote named, and move to the job if the quote is won. Picking the Quoting code on the phone asks "which quote?" (or "no particular quote"). Company setting "Quoting code"; empty = the overhead code named "Quoting". Approvals and payroll sheets show the quote number next to the code
- Quotes started from the phone: a per-person setting ("Can start quotes and quote chats from the phone"). They give customer, what's wanted, type of work and site; CrewLedger gives the next quote number, makes the quote folder and estimate in Estimating, a Deck card, and a **quote chat** with the office and estimator in it and the quote folder's Pictures folder shared in. They see no prices, estimate or Estimating folder. A "Quotes" tab lists the quotes they started
- Quote chats can also be made by the office (Quotes tab › quote › "Make quote chat"). When the quote is won its chat becomes the job chat; when it's lost the chat is locked
- No money on the phone: sold value, margin, hour budget and estimate totals are left out of what the phone gets
- People › "Same person as someone else on the list?": merges two entries for one person. Their time, crew sheets and quotes move to the one kept; its empty fields are filled from the other; the other is removed. Loading a setup file now finds "Steve Smith (Sr.)" as the "Steve Smith" already on the list (same first and last name, only one such person) instead of adding a second
- Closed jobs' chats: the job's crew folder is now shared into the chat before the chat is locked. 0.4.2 locked it first, so Talk refused the folder ("Room not found") and the chat was left without a job
- A chat left over that way (same name, made by you, no job pointing at it) is taken by the job instead of making another one
- A new job chat is saved to its job straight away, so a later failure can't leave a chat with no job
- Loading a setup file no longer reports "/AB Welding/x" and "AB Welding/x" as different folders
- teams2talk: opens a closed job's chat while it copies the Teams history in, then locks it again

## 0.4.2
- Back up: Office › Back up and load › **Download all data** saves everything CrewLedger keeps (companies, people, jobs, quotes, time, crew sheets, pay periods, number counters) as one JSON file; its companies, people, jobs and quotes load back as a setup file
- Safe reload: loading a setup file adds new rows and fills empty fields, but keeps values already in CrewLedger and lists what the file would have changed; tick "Overwrite" (or `occ crewledger:import --overwrite`) to let the file win
- Crew sheets: one sheet per crew per day with several lines. Each line has its own job, work done, where and hours per person (lines can share a job). "Everyone 2 / 4 / 8 / 10 h" per line, per-person totals, 24 h limit across lines; the whole sheet saves or nothing does. Older one-job sheets open as one line
- Where the work was done, on the phone and crew sheets: every company's shop or the job site, always shown. A job with no site asks for town, state and county once and keeps them on the job
- Job codes: a type-of-work code on jobs and quotes (company list, e.g. SS, PM) and the site county, kept with the site state for reports. The job number itself stays as it is; with the company's state and locality numbers CrewLedger also knows the full reference (99-095-PM-12), and the picker finds a job by it. Copied to the job when a quote is won
- People who work for both companies: their job picker shows every company's jobs and overhead codes, and each company pays for its own hours: their time on another company's jobs and overhead goes on that company's approvals and payroll sheet, under that company's pay periods (vacation and holiday stay with their employer)

## 0.4.1 – unreleased
First release since 0.1.2: includes everything in 0.2.0, 0.3.0 and 0.4.0 below, which weren't released on their own.

- Setup file: jobs take an office folder, crew folders and a Deck card; a new quotes list takes quotes in any number format (old or new), with company, customer, description, type of work, status (open / lost / won), folder, won job and Deck card
- Job numbers may carry a letter (1234A), be a sales rep's number (SP99-123), or name several S/Os sharing one folder ("1200-1204", "1296-98", "1230-1232A", "1276 1274A"); each S/O becomes its own job linked to the same folder
- Loading never makes, moves, renames or deletes files; folder links that can't be found are listed. Loading the same file again changes nothing
- Existing Deck cards named in the setup file are linked instead of duplicated: retitled, with their old title kept in the card's description; list and archive state unchanged. "Add Deck cards for open quotes" only makes cards for quotes without one
- Deck archive: closing a job archives its card, reopening it brings the card back; winning a lost quote brings its card back into Won; lost quotes' cards are archived after a number of days (company setting, default 30, 0 = never), once, by the hourly background job
- Jobs tab: office folder and crew folders can be edited (linked only)
- Standing jobs' office folders belong in <jobs folder>/Standing (noted when loading if elsewhere)

## 0.4.0 – unreleased
- Won flow: Won button on a quote, or its Deck card moved to the won stack, makes the job: next job number (serial 8866, yearly 26-101), or for a quote ticked "Sales rep's quote" the rep's own job number typed in at Won (SP26-1234), quote ↔ job link, quoting hours moved, quote folder moved into Jobs with a note left behind, estimate totals read into hour budget / sold value / target margin, crew-side folder, Talk job chat, Deck card retitled
- Each Won step's result is kept; failed steps can be retried on their own; the folder move is checked file by file and a partial copy is cleaned up
- Lost button and Deck lost stack
- Quote follow-up role (per person): Quotes tab for their company, follow-up date and notes, Won and Lost; no adding or editing quotes
- Follow-up date and notes on quotes, "Follow-up due" filter
- Deck card per quote ("number · customer · description · $") on the company's board for the type of work; Quoted/Won/Lost stacks added if missing; hourly check for cards moved without CrewLedger seeing it
- Companies: quote number digits (LT26-201 with 3), jobs folder (office side, by year won), crew folders, job numbering, sales rep job prefix, Deck boards, Deck stacks
- Quotes tab shows and changes the next job numbers; Jobs tab shows each job's quote; searching a quote number finds its job, also in the phone job picker
- Talk job chats now share the crew-side folder instead of making "<job> - Crew" folders

## 0.3.0 – unreleased
- Quotes tab on the office page: add a quote with company and customer (description, due date, quoted by, type of work, job site and sales rep's number optional)
- Quote numbers handed out by the app, one counter per company per year (L26-0412); the office can set where a year's numbering continues
- Each new quote gets a folder in the company's quotes folder, filed by year, with optional subfolders and a copy of the estimate template
- The estimate copy gets the quote number, company, customer, dates and estimator written into named cells
- Companies: quote letter, quotes folder, estimate template and quote subfolders
- Jobs tab no longer lists quotes

## 0.2.0 – unreleased
- Talk chats for jobs: one chat per job with the company's crew group in it, a "<job> - Crew" folder shared into it, read-only once the job is closed
- Companies: job folders location, crew group, and an option to make a chat for each new job automatically
- Office: make, link or unlink a job's chat; make chats for all open jobs; chat column on the Jobs list
- Phone: "Open job chat" link on the picked job
- tools/teams2talk.py: move Microsoft Teams channels into Talk and CrewLedger job chats

## 0.1.2 – 2026-12-02
- Phone time entry with job picker, shop or job-site location, day and week views
- Edit your own entries until approved; sent-back time shows the office's note
- Foreman crew sheets: crew and hours, lunch, weather delay, equipment, notes
- Office page: jobs, people, companies, loading a setup file
- Approvals: flags, approve, send back with a note, reopen held jobs
- Close a pay period into a payroll spreadsheet (regular, overtime, vacation, holiday, by state); reopen with a reason

### Security (independent review against OWASP ASVS 4.0.3 L1 and Nextcloud's app security guidelines)
- Setup import no longer links Nextcloud accounts by email and never replaces an existing link
- Payroll sheets are only written to the approver's own, unshared folder; reopening renames the sheet where it was saved
- Pay periods can only be closed, reopened or reviewed on a real period start date; the closed-period lock covers every day of the period
- Company codes, states and pay-period settings are validated; text fields have length limits; control characters are stripped
- Foremen can only put crew-enabled people on sheets; overhead, vacation and holiday codes must belong to the person's own company
- Crew-only people can't enter their own time; internal job notes are hidden from crews; account emails are shown only to Nextcloud admins
- Approvers see a flag on their own time; crew sheet edits keep the earlier version in the audit log
