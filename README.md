# CrewLedger

Time entry for small shops and field crews, built into Nextcloud.

- Phone screen for logging hours by job, with a required "work done" note
- Shop or job-site location on every entry, for workers' comp and prevailing wage by state
- Job picker: pinned codes, recent jobs, active jobs, overhead, quotes; closed jobs held as pending until reopened
- Week view and past days

## Setup

Company names, people and jobs are loaded from a JSON file kept on your own server (never in this repo):

    occ crewledger:import /path/to/seed.json

## Tests

    composer install
    composer test
