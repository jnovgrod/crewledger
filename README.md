# CrewLedger

Time entry for small shops and field crews, built into Nextcloud.

- Phone screen for logging hours by job, with a required "work done" note
- Shop or job-site location on every entry, for workers' comp and prevailing wage by state
- Job picker: pinned codes, recent jobs, active jobs, overhead, quotes; closed jobs held as pending until reopened
- Week view and past days
- Quotes: numbered by the app (L26-0412: company letter, year, counter), each with its own folder and a filled-in copy of your estimate template
- Won quotes become jobs: job number, folders, crew chat and Deck card in one step
- Deck cards follow the work: closed jobs' cards are archived, lost quotes' cards after a set number of days

## Setup

Companies, people, jobs and quotes are loaded from a JSON setup file kept on your own computer or
server (never in this repo): Office › **Load setup file**, or `occ crewledger:import /path/to/setup.json`.
Rows are matched (companies by code, people by email or name, jobs and quotes by company + number).
A file loaded again adds what's new and fills empty fields, but keeps anything already in CrewLedger and
lists what it would have changed; tick "Overwrite" (or add `--overwrite`) to let the file win. Nothing is
deleted, and no files or folders are made, moved or renamed. App updates keep all data; the setup file
is only for the first load.

Back up: Office › Back up and load › **Download all data** saves everything as one JSON file (its
companies, people, jobs and quotes load back as a setup file).

    {
      "companies": [{"code": "AB", "name": "Example Fab", "payPeriodDays": 14, "payPeriodAnchor": "2026-01-05",
                     "jobsFolder": "AB Data/Jobs", "deckBoards": "fab: Fabrication; mach: Machining", "lostCardDays": 30}],
      "people":    [{"company": "AB", "firstName": "Sam", "lastName": "Example", "isApprover": true}],
      "jobs": [
        {"company": "AB", "number": "1200-1204", "status": "closed", "customer": "Acme", "description": "brackets",
         "officeFolder": "AB Data/Jobs/2026/1200-1204 Acme brackets", "crewFolder": "AB Shop Files/CNC", "deckCard": 41},
        {"company": "AB", "number": "1276A", "status": "open", "customer": "Acme", "description": "rails"}
      ],
      "quotes": [
        {"company": "AB", "number": "990109-01-XF", "status": "won", "wonJob": "1200-1204", "folder": "AB Data/Jobs/2026/1200-1204 Acme brackets", "deckCard": 41},
        {"company": "AB", "number": "Q99015", "status": "lost", "customer": "Acme", "folder": "AB Estimating/Quotes/2099/Q99015 Acme stairs"}
      ]
    }

- A job number may name several S/Os that share one folder: `1200-1204`, `1296-98`, `1230-1232A`
  (the letter goes on every number) or `1276 1274A`. Each becomes its own job with the same folder links;
  the Deck card goes on the first.
- Quotes keep whatever numbers they already had; status is open, lost or won (a won quote names its job).
- `deckCard` links a card that already exists on the company's Deck board instead of making a new one. The
  card gets CrewLedger's title; its old title is kept in the card's description.
- Folder links that can't be found are listed after loading; the links are kept.

## Quotes

Office › Quotes › **+ New quote**. Only the company and customer are required. The quote gets the
company's next number (one counter per company per year; "change" sets where this year continues),
a folder at `<Quotes folder>/<year>/<number> <customer> - <description>`, any subfolders you list,
and a copy of the estimate template named `<number> Estimate.ods`.

Set these per company on the Companies tab: quote letter, quotes folder, estimate template and
subfolders (paths are as they appear in your Files, e.g. a team folder).

### Filling the estimate template

To have the quote's details written into the copy, give the template's cells these names
(LibreOffice: select the cell, Sheet › Named Ranges and Expressions › Define). Names the template
doesn't have are skipped.

| Name | Value |
|---|---|
| `quote_number` | L26-0412 |
| `quote_company` | Company name |
| `quote_customer` | Customer |
| `quote_description` | Description or part |
| `quote_date` | Date added (date cell) |
| `quote_due` | Due date (date cell) |
| `quote_estimator` | Quoted by |
| `quote_site` | Job site town, state |
| `quote_work_type` | Fabrication, Machining, Fab and machining or Field |
| `quote_sales_ref` | Sales rep's number |

## Won and lost

Open a quote on the Quotes tab and press **Won**, or drag its Deck card into the board's won stack.
CrewLedger then:

1. gives the job the company's next job number (4 digits that continue, e.g. 8866, or year-count,
   e.g. 26-101). A quote ticked "Sales rep's quote" takes the sales rep's own job number instead,
   with the company's prefix (SP26-1234): it's typed on the quote if known, or asked for when Won
   is pressed. Dragging such a card to Won without a number leaves it open and says why on the card;
2. links quote and job both ways (searching either number finds the other);
3. moves the quoting hours logged to the quote onto the job (only the job changes; pay and approvals don't);
4. moves the quote folder to `<Jobs folder>/<year won>/<job> <customer> <description> (<quote>)`
   and leaves a note where it was;
5. reads the estimate's named totals (below) into the job's hour budget, sold value and target margin;
6. makes the crew-side folder `<crew folder>/<job> <customer> <description>`;
7. makes the job's Talk chat with the crew folder shared in;
8. retitles the Deck card "number · customer · description · $" and keeps it in the won stack.

Each step's result shows on the quote. If one fails (no access to a folder, a folder already there),
fix the cause and press **Retry steps that didn't work**: only those run again. The folder move is
checked file by file; if it fails part way, the partial copy goes to the trash and the quote folder
stays as it was.

**Lost** (button, or the lost stack) marks the quote lost; its folder stays in Estimating.

**Quote follow-up** (People tab): someone with this setting sees their own company's quotes on the
Quotes tab, sets follow-up dates and notes ("Follow-up due" filter), and marks quotes won or lost.
They can't add quotes or change their details.

Quote numbers: "Quote letters" (e.g. LT) and "Quote number digits" (3 gives LT26-201, default 4
gives L26-0412) per company.

Company settings: Jobs folder, Crew folders (`fab: Welding; mach: Shop Files`, or one folder; fab and
machining goes with machining), Job numbers, Sales rep job prefix, Deck boards (same form as crew
folders), Deck stacks (new quotes, won, lost; default Quoted, Won, Lost; missing stacks are added).
The next job numbers can be changed on the Quotes tab.

Deck: a card is made for each new quote ("Add Deck cards for open quotes" covers older ones). Only
approvers and the follow-up role can win or lose a quote by moving its card; anyone else's move gets
a comment on the card and changes nothing. An hourly check flags open quotes whose card sits in the
won or lost stack.

### Estimate totals read when won

`est_total_hours` (hour budget), `est_sell_total` (sold value), `est_cost_total` (target margin =
1 − cost ÷ sell; without it, `est_markup` as markup ÷ (1 + markup)); also kept: `est_material`, `est_outside`, `est_equipment`, `est_contingency`,
`est_labor`, `est_units`, `est_hardware_total`, `est_run_cost`. The values are the
ones the spreadsheet saved, so save the estimate after the last change. `est_material`, `est_outside`,
`est_labor`, `est_equipment` and `est_run_cost` are per unit; the totals are for all `est_units`.
Build-up lines whose rate is `est_material_tab` or `est_hardware_total` are totals carried over from
the Material and Hardware tabs; the material list takes the lines on those tabs.

## Tests

    composer install
    composer test
