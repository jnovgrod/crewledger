# Changelog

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
