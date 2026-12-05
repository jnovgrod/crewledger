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

## Tests

    composer install
    composer test
