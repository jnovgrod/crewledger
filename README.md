# CrewLedger

Time entry for small shops and field crews, built into Nextcloud.

- Phone screen for logging hours by job, with a required "work done" note
- Shop or job-site location on every entry, for workers' comp and prevailing wage by state
- Job picker: pinned codes, recent jobs, active jobs, overhead, quotes; closed jobs held as pending until reopened
- Week view and past days
- Quotes: numbered by the app (L26-0412: company letter, year, counter), each with its own folder and a filled-in copy of your estimate template

## Setup

Company names, people and jobs are loaded from a JSON file kept on your own server (never in this repo):

    occ crewledger:import /path/to/seed.json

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

`est_total_hours` (hour budget), `est_sell_total` (sold value), `est_markup` (target margin =
markup ÷ (1 + markup)); also kept: `est_material`, `est_outside`, `est_equipment`, `est_contingency`,
`est_cost_total`, `est_labor`, `est_units`, `est_hardware_total`, `est_run_cost`. The values are the
ones the spreadsheet saved, so save the estimate after the last change.

## Tests

    composer install
    composer test
