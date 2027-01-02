/**
 * SPDX-FileCopyrightText: 2026 Jordan Novgrod
 * SPDX-License-Identifier: AGPL-3.0-or-later
 *
 * Office setup page (desktop): jobs, people, companies and loading a setup file.
 */
(function () {
	'use strict'

	const { h: h0, api, prepareFile, uploadFile, stateOptions, shownCode, isLwop, jobWhat, nameHits, spell } = window.CrewLedger

	// Tips (0.6.0): labels, column and section headings that have a tip (TIPS, below) get a "?" right
	// after their text. Hover, focus or tap it to read the tip; it opens in one floating box so a
	// panel's edge never cuts it off.
	const TIP_TAGS = { label: true, th: true, h3: true, h4: true, summary: true }
	let tipBox = null
	let tipOwner = null
	const tipText = (raw) => {
		const t = String(raw).replace(/\s+/g, ' ').trim()
		const tab = state.tab || ''
		return (TIPS[tab] && TIPS[tab][t]) || TIPS.all[t] || null
	}
	function hideTip() {
		if (tipBox) tipBox.style.display = 'none'
		if (tipOwner) tipOwner.setAttribute('aria-expanded', 'false')
		tipOwner = null
	}
	function showTip(btn, text) {
		if (!tipBox) {
			tipBox = document.createElement('div')
			tipBox.id = 'clo-tipbox'
			tipBox.className = 'clo-tipbox'
			tipBox.setAttribute('role', 'tooltip')
			document.body.append(tipBox)
			// Scrolling (also the scroll that focusing a "?" causes) moves the box with its "?".
			window.addEventListener('scroll', () => { if (tipOwner && tipOwner.isConnected) placeTip(tipOwner); else hideTip() }, true)
		}
		if (tipOwner && tipOwner !== btn) tipOwner.setAttribute('aria-expanded', 'false')
		tipOwner = btn
		btn.setAttribute('aria-expanded', 'true')
		tipBox.textContent = text
		tipBox.style.display = 'block'
		placeTip(btn)
	}
	function placeTip(btn) {
		const w = Math.min(320, window.innerWidth - 16)
		tipBox.style.width = w + 'px'
		const r = btn.getBoundingClientRect()
		tipBox.style.left = Math.min(Math.max(8, r.left - 8), window.innerWidth - w - 8) + 'px'
		const bh = tipBox.offsetHeight
		tipBox.style.top = (r.bottom + 6 + bh > window.innerHeight - 8 ? Math.max(8, r.top - bh - 6) : r.bottom + 6) + 'px'
	}
	function tipButton(text) {
		return h0('button', {
			type: 'button', class: 'clo-tip', 'aria-label': 'What is this?', 'aria-describedby': 'clo-tipbox', 'aria-expanded': 'false', title: '',
			onmouseenter: (e) => showTip(e.currentTarget, text),
			onmouseleave: (e) => { if (document.activeElement !== e.currentTarget) hideTip() },
			onfocus: (e) => showTip(e.currentTarget, text),
			onblur: hideTip,
			onclick: (e) => { e.preventDefault(); e.stopPropagation(); e.currentTarget.focus(); showTip(e.currentTarget, text) },
			onkeydown: (e) => { if (e.key === 'Escape') { hideTip(); e.stopPropagation() } },
		}, '?')
	}
	const h = (tag, attrs, ...kids) => {
		const el = h0(tag, attrs, ...kids)
		if (TIP_TAGS[tag]) {
			for (const node of el.childNodes) {
				if (node.nodeType === 3 && node.textContent.trim() !== '') {
					const tip = tipText(node.textContent)
					if (tip) {
						// Keep the text and its "?" together (labels stack their parts in a column).
						const wrap = h0('span', { class: 'clo-tiplabel' })
						el.replaceChild(wrap, node)
						wrap.append(node, tipButton(tip))
					}
					break
				}
			}
		}
		return el
	}

	const KIND_LABEL = { job: 'Job', standing: 'Standing job', quote: 'Quote', overhead: 'Overhead', timeoff: 'Time off' }
	const ENTRY_LABEL = { self: 'Enters own time', crew: 'Foreman sheet', none: 'Crew only, no login' }
	const yesNo = (v) => (v ? 'Yes' : '')
	const WORK_LABEL = { fab: 'Fabrication', mach: 'Machining', mix: 'Fab and machining', field: 'Field' }
	const QUOTE_STATUS = { open: 'Open', won: 'Won', lost: 'Lost' }

	const state = {
		appr: { companyId: null, periods: [], start: null, review: null, busy: false, msg: '', err: '', backId: null, backNote: '', confirm: null, reason: '' },
		tab: 'approve', data: null, error: '', editing: null, draft: null, errors: [], saving: false, flash: '',
		filter: { company: '', status: 'open', q: '' }, file: null, fileName: '', result: null,
		qfilter: { company: '', status: 'open', q: '' },
		rf: { company: '', month: new Date(Date.now() - new Date().getTimezoneOffset() * 60000).toISOString().slice(0, 7), status: 'all', how: '', q: '' }, rrows: null, rfiles: [], notes: [], counterEdit: null, counterValue: '',
		steps: null,
		ptoTab: { year: new Date().getFullYear(), company: '', data: null, err: '', sel: null, add: null },
		ratesTab: { data: null, err: '', sel: null, draft: null, grant: '' },
		pwJob: null,
		pur: { view: 'job', jobId: '', data: null, sel: [], rfq: null, pasting: false, paste: '', msg: '', err: '', pos: null, pf: { company: '', status: 'open', supplier: '', q: '' }, suppliers: null, sq: '', imp: { file: null, companyIds: [], overwrite: false, result: null }, po: null, recv: {} },
	}
	const isOffice = () => state.data && state.data.role !== 'followup'
	// Office staff (0.7.1): jobs, quotes, purchasing, receipts, reports without pay, QuickBooks; no time or people.
	const isStaff = () => !!state.data && state.data.role === 'staff'
	// Granular manager roles (0.8.8): gate tabs and sections by specific role.
	const canApprove = () => state.data && state.data.myRoles && state.data.myRoles.isTcApprover
	const canPayroll = () => state.data && state.data.myRoles && state.data.myRoles.isPayrollMgr
	const canAdmin = () => state.data && state.data.myRoles && state.data.myRoles.isAdministrator
	const today = () => {
		const d = new Date()
		return `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`
	}
	const jobById = (id) => (id ? state.data.jobs.find((x) => x.id === id) : null)
	const money = (v) => (v === null || v === undefined ? '' : '$' + Number(v).toLocaleString(undefined, { maximumFractionDigits: 0 }))
	const followUpDue = (j) => j.kind === 'quote' && j.status === 'open' && j.followupDate && j.followupDate <= today()
	const parseSteps = (j) => { try { return JSON.parse(j.wonSteps || '{}') || {} } catch (e) { return {} } }
	const STEP_LABEL = { hours: 'Quoting hours moved', folder: 'Quote folder moved to Jobs', estimate: 'Estimate totals read', crew: 'Crew folder made', chat: 'Job chat made', card: 'Deck card updated' }

	const companyName = (id) => {
		const c = state.data.companies.find((x) => x.id === id)
		return c ? c.code : '—'
	}
	const companyOptions = () => state.data.companies.map((c) => [c.id, `${c.code} · ${c.name}`])
	const personName = (id) => {
		const p = state.data.people.find((x) => x.id === Number(id))
		return p ? p.displayName : ''
	}
	const estimatorOptions = () => [['', '—']].concat(state.data.people
		.filter((p) => p.active || p.id === Number(state.draft && state.draft.estimatorId))
		.map((p) => [p.id, p.displayName]))
	const fmtDay = (iso) => (iso ? new Date(iso + 'T12:00:00').toLocaleDateString(undefined, { month: 'short', day: 'numeric', year: 'numeric' }) : '')
	const filesUrl = (path) => OC.generateUrl('/apps/files/?dir=/' + encodeURIComponent(path).replace(/%2F/g, '/'))

	// Form definitions: [field, label, type, options|hint]
	const FORMS = {
		job: () => [
			['companyId', 'Company', 'select', companyOptions()],
			['number', 'Number', 'text', 'Your job, quote or overhead number'],
			['kind', 'Type', 'select', Object.entries(KIND_LABEL)],
			['status', 'Status', 'select', [['open', 'Open'], ['closed', 'Closed (invoiced)'], ['won', 'Quote won'], ['lost', 'Quote lost']]],
			['customer', 'Customer', 'text'],
			['jobCode', 'Job code', 'text', 'Type of work code from the company’s list, e.g. PM or SS. Kept with the site’s state and county for reports; not added to the job number'],
			['siteCounty', 'Site county or city', 'text', 'From the company’s locality list, e.g. South County'],
			['description', 'Description', 'text', 'Part number, scope or building'],
			['sitePlace', 'Job site town', 'text', 'Leave empty for shop-only work'],
			['siteState', 'Job site state', 'select', stateOptions(state.draft && state.draft.siteState, '— (no site)')],
			['salesRef', 'Sales reference', 'text', 'Sales rep’s job number'],
			['prevailing', 'Prevailing wage job', 'check'],
			...(state.draft && state.draft.prevailing ? [
				['pwDetermination', 'Wage determination number', 'text', 'e.g. the number on the determination in the contract'],
				['pwDeterminationDate', 'Determination date', 'date'],
				['pwContract', 'Contract number', 'text'],
				['pwPrime', 'Prime contractor', 'text'],
				['pwOtRule', 'Overtime on this job', 'select', [['', 'Over 40 h a week (usual)'], ['daily8', 'Over 8 h a day or 40 h a week']]],
			] : []),
			// The customer's order (0.5.1; the old S/O log's columns). PO and price stay in the office.
			...(state.draft && ['job', 'standing'].includes(state.draft.kind) ? [
				['customerPo', 'Customer PO number', 'text'],
				['partNumber', 'Part number', 'text', 'Or what’s being made, if there’s no part number'],
				['partRev', 'Revision', 'text'],
				['qty', 'Quantity', 'text', 'e.g. 800'],
				['unitPrice', 'Unit price ($)', 'text', 'e.g. 8.10. The job’s sold value (the order total) is under Sold value and budget below.'],
				['dueDate', 'Due date', 'date'],
				['dueNote', 'Due date note', 'text', 'e.g. Multiple releases'],
				['shipDate', 'Ship date', 'date'],
				['partialShipment', 'Partial shipment', 'text', 'e.g. shipped 270 of 800'],
				['whereNote', 'Where it sits', 'text', 'Supplier, outside processor or “outsourced”. For work sent out, a PO to that supplier also tracks it (Purchasing).'],
			] : []),
			['pinned', 'Pin to top of job picker', 'check'],
			['folderPath', 'Office folder (in your Files)', 'text', 'Linked only; CrewLedger doesn’t move or rename it. Standing jobs: Data/Jobs/Standing/…'],
			['crewFolders', 'Crew folders (in your Files)', 'textarea', 'One per line. Linked only, shared into the job chat.'],
			['notes', 'Notes', 'textarea'],
		],
		receipt: () => {
			const RK = { receipt: 'Receipt', invoice: 'Supplier invoice' }
			const RP = { card: 'Company card', personal: 'Paid personally', invoice: 'Invoice to pay', company: 'Company check or cash' }
			const job = jobById(Number(state.draft.jobId))
			const co = job ? state.data.companies.find((c) => c.id === job.companyId) : null
			// 0.8.0: closed (invoiced) jobs too, after the open ones, for supplier invoices that come in late
			const jobs = state.data.jobs.filter((j) => ['job', 'standing', 'overhead'].includes(j.kind))
				.sort((a, b) => ((a.status === 'open' ? 0 : 1) - (b.status === 'open' ? 0 : 1)) || (a.companyId - b.companyId) || String(a.number).localeCompare(String(b.number), undefined, { numeric: true }))
			const jobText = (j) => `${companyName(j.companyId)} ${j.number} ` + jobWhat(j, companyName(j.companyId)) + (j.status === 'open' ? '' : ' (closed)')
			return [
				['jobId', 'Job or overhead code', 'select', [['', 'Pick one…']].concat(jobs.map((j) => [j.id, jobText(j)]))],
				job && job.status !== 'open' ? ['_closedNote', '', 'note', 'This job is closed. The receipt still counts toward its cost (job profit includes it).'] : null,
				['kind', 'Type', 'select', Object.entries(RK)],
				['paidHow', 'How it was paid', 'select', Object.entries(RP)],
				state.draft.paidHow === 'card' ? ['card', 'Card', 'text', co && co.cards ? 'This company’s cards: ' + co.cards : 'Last 4 digits or the card’s name'] : null,
				['vendor', 'Vendor', 'vendor', co ? co.id : null],
				['amount', 'Amount', 'text', 'e.g. 123.45'],
				['docDate', 'Date on it', 'date'],
				['invoiceNumber', 'Invoice number', 'text'],
				state.draft.paidHow === 'invoice' ? ['dueDate', 'Due', 'date'] : null,
				['poId', 'PO it’s for (optional)', 'select', [['', '— none —']].concat((state.openPos || []).filter((p) => !job || p.companyId === job.companyId || String(p.id) === String(state.draft.poId))
					.concat(state.draft.poId && !(state.openPos || []).some((p) => String(p.id) === String(state.draft.poId)) ? [{ id: state.draft.poId, number: (state.draft.poNumber || 'PO') + ({ cancelled: ' (cancelled)', missing: ' (no longer there)' }[state.draft.poStatus] || ''), supplierName: '' }] : [])
					.map((p) => [p.id, `${p.number} ${p.supplierName || ''}`])), 'Links the invoice to its purchase order (the job becomes the PO’s job), so it’s checked against what was ordered.'],
				['personId', 'Who bought it / added it', 'select', [['', '—']].concat(state.data.people.map((p) => [p.id, p.displayName]))],
				['note', 'Note', 'textarea'],
				// 0.8.1: the QuickBooks account, when this invoice's isn't the usual one
				state.draft.id && state.draft.paidHow === 'invoice' && state.rqbo && state.rqbo.id === state.draft.id && state.rqbo.data && state.rqbo.data.connected
					? ['qboAccount', 'QuickBooks category', 'select', [['', 'The usual one' + (state.rqbo.data.account && state.rqbo.data.account.name && state.rqbo.data.account.from !== 'invoice' ? ': ' + state.rqbo.data.account.name : '')]].concat(state.rqbo.data.accounts.map((a) => [a.id, a.name + (a.type === 'Cost of Goods Sold' ? '' : ' · ' + a.type.toLowerCase())]))] : null,
			].filter(Boolean)
		},
		newjob: () => {
			const c = state.data.companies.find((x) => x.id === Number(state.draft.companyId))
			const next = state.data.jobNext && c && state.data.jobNext[c.id] ? state.data.jobNext[c.id].job : null
			const rep = c && c.salesRefPrefix
			return [
				['companyId', 'Company', 'select', companyOptions()],
				state.draft.salesRep
					? ['number', 'Sales rep’s job number', 'text', `His job number, e.g. 1234 or 26-1234; it becomes ${rep || ''}26-1234.`]
					: ['number', 'Job number', 'text', next ? `Leave empty for the next number: ${next}. Type one only for an odd case.` : 'Leave empty for the next number.'],
				rep ? ['salesRep', `Sales rep’s job (number ${rep} + his job number)`, 'check'] : null,
				['customer', 'Customer', 'text'],
				['customerPo', 'Customer PO #', 'text', 'Leave empty if there’s no PO yet: the job shows “no PO yet” on the Jobs list until it’s typed in.'],
				['description', 'Description', 'text', 'Part number, scope or building'],
				['workType', 'Type of work', 'select', [['', '—']].concat(Object.entries(WORK_LABEL)), 'Decides the crew folder and Deck board'],
				['jobCode', 'Job code', 'text', 'Type of work code from the company’s list, e.g. PM or SS'],
				['sitePlace', 'Job site town', 'text', 'Leave empty for shop-only work'],
				['siteState', 'Job site state', 'select', stateOptions(state.draft && state.draft.siteState, '— (no site)')],
				['siteCounty', 'Site county or city', 'text', 'From the company’s locality list'],
				['prevailing', 'Prevailing wage job', 'check'],
				['notes', 'Notes', 'textarea'],
			].filter(Boolean)
		},
		quote: () => [
			['companyId', 'Company', 'select', companyOptions()],
			['customer', 'Customer', 'text'],
			['quoteContact', 'Contact at the customer', 'text', 'Who we talk to about this quote'],
			['quoteContactPhone', 'Contact’s phone', 'text'],
			['jobCode', 'Job code', 'text', 'Type of work code, e.g. PM or SS; it goes on the job when the quote is won'],
			['siteCounty', 'Site county or city', 'text', 'From the company’s locality list'],
			['description', 'Description or part', 'text', 'Part number, scope or building'],
			['dueDate', 'Due', 'date'],
			['quoteDate', 'Quote date', 'date', 'Empty = the date in an old-style quote number, else the day the quote was added to CrewLedger.'],
			['quoteValue', 'Quoted value ($)', 'text', 'Empty = the total in the quote’s estimate. Type it when the quote wasn’t made with the estimate template, or the estimate isn’t the price sent.'],
			['estimatorId', 'Quoted by', 'select', estimatorOptions()],
			['workType', 'Type of work', 'select', [['', '—']].concat(Object.entries(WORK_LABEL))],
			['sitePlace', 'Job site town', 'text', 'Leave empty for shop work'],
			['siteState', 'Job site state', 'select', stateOptions(state.draft && state.draft.siteState, '— (no site)')],
			['salesRep', 'Sales rep’s quote (the job takes the sales rep’s own job number, e.g. SP26-1234)', 'check'],
			['salesRef', 'Sales rep’s job number', 'text', 'Only for a sales rep’s quote, and only if you already have it; otherwise you’re asked for it when the quote is won.'],
			['notes', 'Notes', 'textarea'],
		].concat(state.draft && state.draft.id ? [
			['status', 'Status', 'select', state.draft.status === 'won' ? [['won', 'Won']] : [['open', 'Open'], ['lost', 'Lost (or no response)']], 'Use the Won button below to win a quote.'],
		] : []),
		person: () => [
			['firstName', 'First name', 'text'],
			['lastName', 'Last name', 'text'],
			['displayName', 'Name shown', 'text', 'Helps tell apart two people with the same name'],
			['companyId', 'Paid by (main company)', 'select', companyOptions()],
			['uid', 'Nextcloud account', 'select', [['', 'No account']].concat(state.data.accounts.map((a) => [a.uid, `${a.displayName}${a.email ? ' · ' + a.email : ''}`]))],
			['email', 'Email', 'text'],
			['entryMode', 'How time is entered', 'select', Object.entries(ENTRY_LABEL)],
			['payType', 'Pay type', 'select', [['', '—'], ['hourly', 'Hourly'], ['salary', 'Salary']]],
			['role', 'Role', 'text', 'e.g. welder, ironworker, office'],
			['pwClass', 'Prevailing-wage classification', 'text', 'Their usual trade on prevailing-wage jobs, e.g. Ironworker or Millwright; must match a classification in the job’s rates'],
			['onPayroll', 'On payroll', 'check'],
			['isForeman', 'Foreman (fills in crew sheets)', 'check'],
			['canBeCrew', 'Can be put on a crew sheet', 'check'],
			['isTcApprover', 'Approves timecards', 'check'],
			['isPayrollMgr', 'Manages payroll and pay periods', 'check'],
			['isAdministrator', 'Administers people, companies and system setup', 'check'],
			['supervisor', 'Supervisor (can be given pay rates on the Pay rates tab)', 'check'],
			['quoteFollowup', 'Quote follow-up: sees their company’s quotes, sets follow-up, marks won or lost (can’t add or edit quotes)', 'check'],
			['multiCompany', 'Paid by both companies: each company pays for its own hours, and their job picker shows both companies’ jobs and overhead (vacation and holiday stay with the main company)', 'check'],
			['multiCompanyFrom', 'Both companies pay from', 'date', 'Before this date the main company pays for all their hours. Leave empty for “now”.'],
			['officeStaff', 'Office staff: jobs, quotes, purchasing, receipts, QuickBooks and reports without pay on this office page; never time, approvals, payroll or people', 'check'],
			['startQuotes', 'Can start quotes and quote chats from the phone (sees no prices or estimates). Foremen can always.', 'check'],
			['active', 'Active', 'check'],
		],
		company: () => [
			['code', 'Short code', 'text', 'e.g. LT, EPI'],
			['name', 'Name', 'text'],
			['shopPlace', 'Shop town', 'text'],
			['shopState', 'Shop state', 'select', stateOptions(state.draft && state.draft.shopState)],
			['payPeriodDays', 'Pay period', 'select', [[7, 'Weekly'], [14, 'Every 2 weeks']]],
			['payPeriodAnchor', 'First day of any pay period', 'date', 'Any past period start; the rest follow from it'],
			['jobsFolder', 'Jobs folder, office side (in your Files)', 'text', 'e.g. Data/Jobs. A won quote’s folder moves to <this>/<year won>/.'],
			['crewFolders', 'Crew folders', 'text', 'Where the crew-side job folder goes, shared into the job chat. One folder, or by type of work: “fab: Welding; mach: Shop Files”. Fab and machining goes with machining.'],
			['jobNumbering', 'Job numbers', 'select', [['serial', '4 digits, continuing (8866)'], ['yearly', 'Year and count (26-101)']]],
			['salesRefPrefix', 'Sales rep job prefix', 'text', 'e.g. SP. A quote marked “sales rep’s quote” becomes job SP + the rep’s job number, typed in when it’s won. Leave empty if none.'],
			['salesRepName', 'Sales rep’s name', 'text', 'Printed on the sign-off sheet of hours on the sales rep’s jobs, made when a pay period closes. Empty = “Sales rep”.'],
			['deckBoards', 'Deck boards', 'text', 'Board for this company’s quote cards, or by type of work: “fab: Fabrication; mach: Machining”.'],
			['deckStacks', 'Deck stacks', 'text', 'New quotes, won, lost, separated by commas. Empty = Quoted, Won, Lost. Missing stacks are added.'],
			['jobCodes', 'Job codes (type of work)', 'text', 'e.g. SS = Structural steel; PM = Plant maintenance. Empty = any letters.'],
			['stateCodes', 'State numbers (for the full job number)', 'text', 'e.g. VA = 1; MD = 2'],
			['localityCodes', 'Locality numbers', 'text', 'e.g. 1 = Some City; 2 = Some County. A county not on the list is 0.'],
			['receiptsFolder', 'Receipts folder', 'text', 'Where receipts for overhead (and jobs without an office folder) are filed, by year and month, e.g. “Data/Receipts”. Job receipts go in the job’s office folder › Receipts.'],
			['poAddress', 'Address for POs and quote requests', 'textarea', 'Printed under the logo, and used as “ship to our shop”: street, town, phone, email.'],
			['poLogo', 'Logo file for POs (in your Files)', 'text', 'A .png or .jpg, e.g. Data/Logos/logo.png'],
			['poTaxExempt', 'Tax-exempt note on POs', 'text', 'e.g. “Tax exempt: resale certificate no. …”'],
			['poTerms', 'Terms printed on POs', 'textarea', 'Your purchase terms and conditions; printed small at the bottom of each PO.'],
			['purchasingFolder', 'Purchasing folder', 'text', 'Where quote requests, POs and packing slips for stock (overhead codes) and jobs without an office folder are filed, by year. Empty = the receipts folder › year › Purchasing. A job’s go in its office folder › Purchasing.'],
			['cards', 'Company cards', 'text', 'One per card, separated by ; e.g. “1234 Amex; 5678 Visa shop”. Shown as choices when a receipt was paid by card.'],
			['timeoffChat', 'Time off chat', 'text', 'The chat where time-off requests from the phone are posted: paste the chat’s link, or type its exact name (e.g. “Time off”).'],
			['quotingCode', 'Quoting code', 'text', 'The overhead code quoting time goes on, e.g. 0099. Time on a quote is logged there with the quote named, and moves to the job if the quote is won. Empty = the overhead code named “Quoting”.'],
			['lostCardDays', 'Archive lost Deck cards after (days)', 'text', 'Empty = 30. 0 = never. A closed job’s card is archived when it closes and comes back if it’s reopened.'],
			['crewGroup', 'Crew group', 'text', 'Nextcloud group kept in step with this company’s people; everyone in it joins each job chat. Leave empty for the default.'],
			['talkAuto', 'Make a Talk chat for each new job automatically', 'check'],
			['quotePrefix', 'Quote letters', 'text', 'Quote numbers look like L26-0412 or LT26-201. Leave empty to use the first letter of the short code.'],
			['quoteDigits', 'Quote number digits', 'select', [['', '4 (L26-0412)'], [3, '3 (LT26-201)'], [5, '5'], [6, '6']]],
			['quotesFolder', 'Quotes folder (in your Files)', 'text', 'e.g. Estimating/Quotes. Each quote gets a folder under its year here.'],
			['estimateTemplate', 'Estimate template (in your Files)', 'text', 'e.g. Estimating/Quoting Tools/Estimate_Template.ods. Copied into each new quote folder.'],
			['quoteSubfolders', 'Subfolders in each quote folder', 'text', 'Optional, separated by commas, e.g. Drawings, Pictures'],
		],
	}

	// --- tips (0.6.0): a "?" beside labels, column and section headings, explaining what's asked for.
	// Matched by the label's text, on the current tab first, then on any tab. Text only: no names.
	const TIPS = {
		all: {
			// jobs and quotes
			'Customer PO #': 'The customer’s purchase order number for this job. Asked for when a job is made; leave it empty if there’s no PO yet and the Jobs list shows “no PO yet” until it’s typed in.',
			'Customer PO': 'The customer’s PO number. “no PO yet” marks open jobs still waiting for one.',
			'Job code': 'The company’s type-of-work code, e.g. PM or SS (Companies › Job codes). With the site’s state and county it makes the full reference used for reports and searching; it isn’t added to the job number.',
			'Site county or city': 'The county (or independent city) where the job is. It decides the locality number in the full reference and the locality on the Hours by state and locality report. Use the name as it’s written in the company’s locality list.',
			'Job site town': 'The town where the crew works on site. Leave it empty for shop-only work; the crew then picks the shop as where they worked.',
			'Job site state': 'Picked from the list of US states. Hours worked on site count in this state for workers’ comp, withholding and prevailing wage; changing it changes the job’s site hours too.',
			'We have terms': 'We buy from this supplier on account and they invoice us. The phone then offers “Invoiced (we have terms)” for this supplier on that company’s jobs; the office adds the supplier’s invoice number, due date and final amount to that same receipt when the invoice comes.',
			'Hours with an old job site': 'Hours saved with a place that isn’t their job’s site now, usually because the job’s town or state was corrected after they were entered. Fix all gives them the job’s site, closed pay periods included; then reopen and close those periods to get new payroll sheets.',
			'Sales reference': 'The sales rep’s own job number for this job, if it’s one of his. Used on the sales rep sign-off sheet.',
			'Prevailing wage job': 'Tick if the contract requires prevailing (Davis-Bacon or state) wages. You can then enter the wage determination and the rates for each classification on this job.',
			'Wage determination number': 'The number printed on the wage determination in the contract (e.g. a state or federal determination number). Kept for certified payroll.',
			'Determination date': 'The date (or modification date) of that wage determination.',
			'Overtime on this job': 'The overtime rule in the contract: usually over 40 hours a week; some contracts also pay overtime over 8 hours in a day.',
			'Customer PO number': 'The customer’s purchase order number for this job, from their PO. Office only; it isn’t shown on the phone.',
			'Part number': 'The customer’s part number (or what’s being made if there’s none). Shown on the job and in searches.',
			'Revision': 'The part’s revision letter or number from the drawing or PO, e.g. C.',
			'Quantity': 'How many pieces the order is for. A plain number.',
			'Unit price ($)': 'The price per piece on the customer’s PO. Office only. The job’s total (sold value) is entered under Sold value and budget.',
			'Due date note': 'For a due date that isn’t one date, e.g. “Multiple releases” or “End of June”.',
			'Ship date': 'When it shipped (or the last shipment).',
			'Partial shipment': 'What has shipped so far when not all of it has, e.g. “270 of 800 on Mar 3”.',
			'Where it sits': 'Where the work is right now when it isn’t in our shop: the supplier, galvanizer or outside processor. For work sent out, also make a PO to that supplier (Purchasing) so it’s tracked with dates and receiving.',
			'Pin to top of job picker': 'Puts this job at the top of the crew’s job list on the phone. Use it for the few jobs most people are on.',
			'Office folder (in your Files)': 'The job’s folder on the office side, as the path appears in your Files. CrewLedger only links it: nothing is moved or renamed.',
			'Crew folders (in your Files)': 'Folders the crew uses for this job (drawings, programs), one per line. Linked only, and shared into the job chat.',
			'Quote date': 'The day the quote was made or sent. Used for the quote win rate by month and the pipeline’s age. Empty = the date in an old-style quote number, else the day it was added to CrewLedger.',
			'Quoted value ($)': 'The price we quoted, in dollars. Leave it empty and CrewLedger reads the total from the quote’s estimate (the est_sell_total cell). Type it for quotes made without the estimate template, or when the price sent differs from the estimate. Won quotes use the job’s sold value instead.',
			'Quoted by': 'The estimator who priced the quote. Used for win rate by estimator.',
			'Type of work': 'Fabrication, machining, both, or field work. Decides which crew folder and Deck board a won job uses, and groups the win rate.',
			'Sales rep’s job number': 'His job number, e.g. 26-1234. The job becomes the sales rep prefix + that number (e.g. SP26-1234).',
			// sold value and budget
			'Invoiced': 'From QuickBooks: invoices on the job’s sub-customer, less credit memos, plus sales receipts. Profit still uses the sold value.',
			'Paid': 'From QuickBooks: customer payments applied to the job’s invoices, plus sales receipts.',
			'QuickBooks': 'What QuickBooks has on this job’s sub-customer, read hourly: invoices, payments and costs tagged with the job. Changes are made in QuickBooks.',
			'Open balance': 'Invoiced and not paid yet, from QuickBooks.',
			'Job costs in QuickBooks': 'Bill, check and card-charge lines tagged with this job in QuickBooks. Compare with the receipts in CrewLedger.',
			'Sold value and budget': 'What the job sold for, the hours it was priced at, and the margin aimed for. Normally read from the estimate when the quote is won; type them for jobs without an estimate or after a change order. Every change is logged.',
			'Note (e.g. change order)': 'Why the figures were typed or changed, e.g. “CO #2 added handrail”. Kept in the log with the change.',
			'Folder': 'The office folder in Files: the quote’s in Estimating, or the job’s once it’s won. “none” means no folder is linked; open the quote or job to see or set it. Opening a folder needs access to it in Nextcloud.',
			// receipts
			'How it was paid': 'Company card: nothing to pay back. Paid personally: the person is paid back (tracked until marked paid back). Invoice to pay: a supplier bill, tracked until paid. Company check or cash: already paid.',
			'PO it’s for (optional)': 'If this is the supplier’s invoice (or a receipt) for a purchase order, pick the PO. The receipt then takes the PO’s job, and the PO shows what’s been invoiced against what was ordered.',
		},
		receipts: {
			'Vendor': 'Where it was bought. Type a few letters and pick the supplier: the receipt is then tied to it, whatever way the name is spelled. An invoice to pay needs a supplier from the list; for a card or cash receipt any store can be typed.',
			'Same as a supplier on the list?': 'If this is another way of writing a supplier you already have, one click ties the receipt to it. CrewLedger remembers the name, so the next receipt or bill with it finds the supplier on its own. Names can be taken off under Purchasing › Suppliers.',
		},
		people: {
			'Name shown': 'How the person appears on lists, sheets and reports. Use it to tell apart two people with the same name, e.g. “Sr.” and “Jr.”.',
			'Paid by (main company)': 'The company that employs and pays this person. Their PTO and holidays stay with this company.',
			'Nextcloud account': 'The login this person uses. Without one, they can still be put on a foreman’s crew sheet.',
			'How time is entered': 'Enters own time: they log their hours on the phone. Foreman sheet: their foreman enters hours for the crew. Crew only, no login: only ever on a crew sheet.',
			'Pay type': 'Hourly or salary. Salaried people get no overtime premium in reports.',
			'Prevailing-wage classification': 'Their trade on prevailing-wage jobs, e.g. Ironworker. It must match a classification in the job’s rates for the pay check to find their required rate.',
			'On payroll': 'Untick for people who aren’t paid through payroll (e.g. an owner or a helper paid another way). They’re left out of PTO lists and planned costs.',
			'Both companies pay from': 'For someone paid by both companies: from this date each company pays for the hours on its own jobs. Before it, the main company pays for everything (and bills the other on the cross-company report).',
			'Approves timecards': 'Can approve and send back time entries and crew sheets on the Approve tab. Does not include closing pay periods or managing PTO.',
			'Manages payroll and pay periods': 'Can close and reopen pay periods, manage PTO balances, and see the payroll sheet. Does not include approving individual time entries.',
			'Administers people, companies and system setup': 'Can add and edit people, companies, number counters, and use backup and load. The only role that can change system settings.',
		},
		companies: {
			'Short code': 'A few letters for the company, e.g. LT. Shown in lists and used in file names.',
			'First day of any pay period': 'Any past day a pay period started on. The rest of the periods are counted from it, weekly or every 2 weeks.',
			'Jobs folder, office side (in your Files)': 'Where job folders live, e.g. Data/Jobs. A won quote’s folder moves to this folder › the year it was won.',
			'Crew folders': 'Where the crew-side job folder is made, shared into the job chat. One folder, or by type of work, e.g. “fab: Welding; mach: Shop Files”.',
			'Job numbers': 'How new job numbers continue: 4 digits counting up (8866), or year and count (26-101).',
			'Sales rep job prefix': 'Letters put in front of the sales rep’s own job number, e.g. SP. Leave empty if the company has no outside sales rep.',
			'Deck boards': 'The Deck board new quote cards go on, or one board per type of work.',
			'Deck stacks': 'The lists on the board for new quotes, won and lost, in that order. Missing ones are added.',
			'State numbers (for the full job number)': 'The digit for each state in the full job reference, e.g. VA = 1; MD = 2.',
			'Locality numbers': 'The digit for each county or city in the full job reference. A county not on the list counts as 0.',
			'Address for POs and quote requests': 'Printed under the logo on POs and quote requests, and used when a PO ships to our shop: street, town, phone, email.',
			'Tax-exempt note on POs': 'The exemption wording and certificate number printed on POs and quote requests, so suppliers don’t charge sales tax.',
			'Company cards': 'The company’s cards, e.g. “1234 Amex; 5678 Visa shop”, offered when a receipt was paid by card. Only the last 4 digits; never the full number.',
			'Time off chat': 'The Talk chat where time-off requests from the phone are posted, so everyone sees who’s off. Paste the chat’s link or type its exact name.',
			'Quoting code': 'The overhead code that time spent quoting goes on. Hours logged on a quote are kept on this code with the quote named, and move to the job if it’s won.',
			'Crew group': 'A Nextcloud group kept in step with this company’s people; everyone in it is added to each job chat.',
			'Quote letters': 'The letters at the start of quote numbers, e.g. LT makes LT26-201.',
			'Estimate template (in your Files)': 'The estimate spreadsheet copied into each new quote folder. CrewLedger reads its named totals (hours, sell total, markup) when the quote is won, and its sell total for quote reports.',
		},
		pto: {
			'Hours for the year': 'PTO hours given for the calendar year (vacation and sick in one balance), usable from Jan 1.',
			'Carried over': 'Hours left from last year that the person asked to keep.',
			'Adjusted': 'Hours added or taken off during the year, with a note why.',
			'Used': 'All PTO hours dated this year, approved or not.',
			'Left': 'Given (hours for the year + carried over + adjusted) minus used. Going over is allowed.',
			'LWOP': 'Time off without pay (the code is stored as UNP). It doesn’t come out of PTO.',
			'Time off asked for': 'Requests made from the phone, from today on.',
		},
		rates: {
			'Who sees pay rates': 'Only people ticked here see pay, benefits, labor cost and reports with wages. After the first person, only supervisors can be given it.',
			'Fringe / h': 'Benefits per hour worked that count toward the fringe on prevailing-wage jobs: worked out from the Labor cost tab, or the typed value if there’s none.',
			'Benefit value per hour ($), typed': 'A rough per-hour figure for benefits, used only until this person has benefits or a plan on the Labor cost tab. Then the worked-out figure is used.',
			'Starts': 'The first day this rate (or line) applies. Earlier dates keep the earlier rate, so past reports stay right.',
		},
		labor: {
			'Pay / h': 'The hourly rate, or salary ÷ 2080.',
			'Comp class': 'The person’s workers’ comp class codes: one for shop work, one for field work.',
			'Taxes / h': 'Employer payroll taxes per hour worked: Social Security, Medicare, federal and state unemployment (and Maryland FAMLI if a rate is entered).',
			'Comp / h': 'Workers’ comp per hour worked: wages × the class rate per $100, split between the shop and field class.',
			'Other / h': 'The person’s share of other company costs per hour worked.',
			'Job cost / h': 'What an hour of this person’s work really costs: wages + benefits + payroll taxes + comp + other costs, per hour worked. Reports use it for labor on jobs.',
			'Per hour': 'Per hour worked (paid hours minus PTO and holidays), not per hour paid.',
			'Shop class': 'The comp class code for this person’s shop work, from the policy (Workers’ comp view).',
			'Field class': 'The comp class code for this person’s work on job sites.',
			'% of hours on site': 'Share of their hours worked on site, to split wages between the shop and field class. Leave empty to use their actual shop and site hours over the last 12 months.',
			'Hours worked a year': 'Hours they actually work in a year, which benefits are spread over. Leave empty to use paid hours minus PTO and holidays.',
			'Own premium': 'This person’s own monthly premium on the plan, when the carrier prices each person (e.g. by age). “tier’s” means the plan’s tier premium is used.',
			'This person’s premium ($ / month)': 'The total monthly premium the carrier charges for this person (and their dependents on the tier), from the bill: before the company/employee split. The plan’s split is then applied to it. Leave empty to use the tier’s premium.',
			'Tier': 'Who’s covered: employee only, + spouse, + child(ren), or family. Decides the premium (unless this person has their own) and, for a set employee amount, what they pay.',
			'Plan': 'The insurance plan they’re on, or “waived” if they turned it down.',
			'Other benefits': 'What the company pays for this person besides plan premiums, e.g. a 401(k) match or life insurance. Only what the company pays; never the employee’s share.',
			'Class code': 'The workers’ comp class code from the policy, e.g. 5040.',
			'Rate per $100': 'The comp rate for this class from the policy: dollars per $100 of wages.',
			'Premium / month': 'The carrier’s monthly premium for this tier, before the split.',
			'Premium split': 'How the premium is shared: the company pays a percentage, or the employee pays a set amount a month and the company the rest.',
			'Company pays %': 'The company’s share of the premium, in percent. 50 = half.',
			'Employee pays $ / month': 'What the employee pays each month for this tier; the company pays the rest of the premium.',
			'Employer rate %': 'The company’s rate for this tax and year, from the state’s rate notice (state unemployment) or the law.',
			'Wage base $': 'Wages per worker per year the tax applies to. Above it, no more tax that year.',
			'Paid holiday hours a year': 'Holiday hours the company pays each year, e.g. 64 for 8 holidays.',
			'Paid hours a year (empty = 2080)': 'Hours a full-time person is paid in a year. 2080 = 40 hours × 52 weeks.',
			'Other company costs': 'Costs of having people that aren’t pay, benefits, taxes or comp, e.g. uniforms or training. Spread over everyone’s hours or per person. Never counted as fringe.',
		},
		reports: {
			'Hours / budget': 'Approved hours on the job against the hours it was priced at.',
			'Materials': 'Receipts and supplier invoices on the job.',
			'Committed': 'Open POs’ totals not yet invoiced: money already promised to suppliers.',
			'Labor': 'Approved hours × each worker’s job cost per hour (Labor cost tab).',
			'Contribution': 'Sold − materials − labor − overtime premium: what the job left toward overhead and profit.',
			'Margin': 'Contribution ÷ sold, compared with the target margin from the estimate.',
			'Utilization': 'Hours on jobs and standing jobs ÷ all hours worked (jobs + quoting + overhead). PTO and holidays aren’t counted.',
			'Overtime weeks': 'For each person’s week over 40 hours, pick the job that caused it (a hot job) to carry the overtime premium, or leave it spread over the week’s jobs.',
			'Charge it to': 'The job that takes this week’s overtime premium, or “spread” to share it by hours.',
			'Est. premium': 'Wages ÷ 100 × the class rate. An estimate for the comp audit; the insurer’s figure may differ.',
			'Win rate': 'Won ÷ (won + lost). Open quotes don’t count either way.',
			'Win rate by $': 'Won dollars ÷ (won + lost dollars), using quotes that have a value.',
			'No value': 'Quotes with no dollar figure: no typed value, no readable estimate total, and (if won) no sold value on the job.',
			'Age': 'Days since the quote date.',
			'Per hour': 'Contribution ÷ approved hours on the job.',
			'Overtime': 'Approved hours over 40 in a Monday–Sunday week (PTO, holiday and LWOP left out).',
			'Premium': 'Overtime hours × half the pay rate × (1 + the employer’s payroll taxes): the extra the overtime cost.',
			'County or city': 'Where the hours were worked: the job site’s county (or town), or the shop’s town for shop hours.',
			'Intercompany bill, at cost': 'What each company owes the other for the month: hours its people worked and receipts it paid on the other company’s jobs, at cost (no markup).',
			'For (owes it)': 'The company the work or materials were for; it owes the company that paid.',
			'Reports folder': 'Where reports without wages are saved, as the folder appears in your Files (e.g. the shared reports folder).',
			'Payroll reports folder': 'Where reports with wages or labor cost are saved, and the payroll sheets from closing a pay period (in company › year folders). Only people who see pay rates can set it; share that folder with them only.',
			'Name for all companies together': 'What the companies together are called on combined reports, e.g. the holding company’s short name.',
			'Paid in range': 'Customer payments dated in the range on the job’s invoices in QuickBooks, plus sales receipts: the commission basis.',
			'Income': 'From the QuickBooks profit and loss: income and other income for the month.',
			'Cost of goods sold': 'From the QuickBooks profit and loss: job costs booked to cost of goods sold accounts.',
			'Overhead': 'From the QuickBooks profit and loss: expenses and other expenses (everything below gross profit).',
			'Job hours': 'CrewLedger hours on this company’s jobs and standing jobs, by anyone.',
			'Paid hours': 'CrewLedger hours paid to this company’s people, PTO and holidays included, LWOP left out.',
			'Break-even / job hour': 'Overhead ÷ job hours: what each job hour has to bring in above its direct costs to cover overhead.',
			'Gross / job hour': 'Gross profit ÷ job hours.',
			'Sales rep commission (%)': 'Percent of the payments on the sales rep’s jobs. Leave empty to show the basis only.',
		},
		qbo: {
			'Intuit app keys': 'The client ID and secret of the app made at developer.intuit.com. One app connects every company. Development keys only reach sandbox test companies; production keys reach the real QuickBooks files.',
			'Redirect URI': 'Paste this into the Intuit app (Settings › Redirect URIs). QuickBooks sends people back here after they sign in; it must match exactly.',
			'Launch URL': 'Intuit asks for it when the app gets production keys: where people start. It opens the CrewLedger office.',
			'Disconnect URL': 'Intuit asks for it too: the page shown after someone disconnects CrewLedger from inside QuickBooks.',
			'Connect/Reconnect URL': 'Intuit sends people here when a connection has to be made again: it opens this QuickBooks tab.',
			'Host domain': 'Your Nextcloud server’s name, for Intuit’s App URLs (no https://).',
			'Client secret': 'Kept encrypted and never shown again. Type a new one only to replace it.',
			'Accounts for bills and cards': 'The QuickBooks category a supplier invoice’s bill posts to, and which QuickBooks account each company card is. Materials for jobs usually go to a cost of goods sold account, shop and office supplies to an expense account.',
			'Charges with no receipt': 'Charges on the company cards that QuickBooks has accepted, dated this month, with no CrewLedger receipt tied to them.',
			'Card receipts with no charge': 'Company card receipts dated this month that aren’t tied to a QuickBooks charge. A match needs the same card, the exact amount and a charge dated from 1 day before to 5 days after the receipt.',
			'Read QuickBooks from': 'Invoices, payments, bills and expenses dated from this day on are read. Changing it reads everything again.',
			'Items for estimates': 'Each estimate line needs a QuickBooks product or service. Pick one per type of work (from the job); “Anything else” covers the rest. Jobs without a type of work use “Anything else”.',
			'Add new jobs to QuickBooks automatically': 'Open jobs made after this is turned on are added as sub-customers at the next hourly read. Jobs made before stay as they are; send those with the buttons below.',
			'In QuickBooks': 'The QuickBooks customer, sub-customer or vendor this is linked to. Invoiced, paid and costs per job come from what is linked.',
			'Customer in CrewLedger': 'Customer names as typed on jobs. Names that differ only in case, punctuation or Inc/LLC count as the same.',
		},
		purchasing: {
			'Material list': 'What the job needs to buy. It comes from the job’s estimate (.ods): its Material tab if filled in, else the Material lines of the cost build-up, plus outside work and hardware. When the estimate changes, what’s different shows here and you press Update.',
			'Supplier type': 'Who sells or does this. The buttons above tick all lines of one type, and only suppliers of that type are offered.',
			'Asked': 'Suppliers who were sent a quote request with this line.',
			'Types of supplier': 'The kinds of supplier a material line or supplier can have.',
			'Sells': 'What this supplier sells or does. Set it here, or let CrewLedger remember it when you ask them for a quote.',
			'Quote requests': 'Price requests sent to suppliers for the ticked material, as an .odt you can edit and a PDF to email, both filed in the job’s Purchasing folder. No customer name on them.',
			'Purchase orders': 'Orders to suppliers. Each gets a PDF, emailed to the supplier from here; receiving and the supplier’s invoices are tracked against it.',
			'Overwrite what’s already on the list with the sheet’s values': 'Normally suppliers already on the list only get empty fields filled in. With this ticked, the sheet’s contact, address and account numbers replace what’s on the list.',
			'Buys here': 'Which companies buy from this supplier, with their account number there. A supplier not ticked for a company isn’t offered to it.',
			'Also known as': 'Other ways this supplier’s name has been typed or printed. Receipts, bills and card charges with these names count as this supplier. They’re added with “Same as …” on a receipt. Taking one off doesn’t change receipts already tied to the supplier.',
			'Invoiced': 'Supplier invoices linked to this PO so far.',
			'Material received': 'Record what came in, line by line, with the packing slip. Part deliveries are fine.',
			'Supplier invoices and receipts': 'Bills linked to this PO. Over the PO total by more than 2% or $50 is flagged.',
		},
		quotes: {
			'Follow up': 'The date to chase the customer about this quote. Quotes due for follow-up are flagged.',
			'Contact at the customer': 'The person who asked for the quote. Quotes started on the phone fill it in and post it in the quote chat.',
		},
		load: {
			'Back up': 'Downloads everything as one file for your own backup. Nothing changes. Do it before loading a setup file.',
			'Overwrite what’s already in CrewLedger with the file (only if you mean to undo changes made since)': 'Normally a setup file only adds new rows and fills empty fields. With this ticked, the file’s values replace what’s in CrewLedger, including anything typed since. Download all data first.',
			'Load a setup file': 'Adds companies, people, jobs and quotes from a setup file. Anything already in CrewLedger is kept, and what the file would change is listed. Tick Overwrite only to let the file win over what’s been typed here.',
		},
		approve: {
			'Crew sheets': 'A foreman’s sheet for one day is approved or sent back whole, with every line and everyone on it. A sheet with a flagged line is left out of “Approve all without flags”.',
			'Time off ahead': 'PTO and holidays entered for future pay periods. They come up for approval with their own pay period, not this one.',
			'Prevailing-wage rates': 'The trade classifications and hourly rates required on this prevailing-wage job, loaded from the job’s rate table.',
			'Prevailing-wage rates on this job': 'Base and fringe rates by classification. Pay above the base counts toward the fringe obligation; any shortfall is extra cash owed to the worker.',
			'Check pay against these rates': 'Compares what each worker was actually paid against the required prevailing-wage rates, counting site hours only. Shop hours are excluded.',
		},
	}

	// 0.8.10: each tab, and each report on Reports, is in the address (office#jobs, office#reports/winrate),
	// so the browser's Back and Forward move between them and a link can open one. Since 0.7.5
	// office#quickbooks (Intuit's Connect/Reconnect URL) opens the QuickBooks tab; it still does.
	const TAB_HASH = { qbo: 'quickbooks', load: 'backup', rates: 'pay-rates', labor: 'labor-cost' }
	const tabHash = () => '#' + (TAB_HASH[state.tab] || state.tab) + (state.tab === 'reports' && state.reports ? '/' + state.reports.view : '')
	const tabFromHash = (hash) => {
		const [t, v] = String(hash || '').replace(/^#/, '').split('/')
		const k = Object.keys(TAB_HASH).find((x) => TAB_HASH[x] === t) || t
		if (k === 'reports' && v === 'dashboard') return { tab: 'dashboard', view: '' } // a report until 0.8.14
		const known = ['approve', 'quotes', 'jobs', 'dashboard', 'receipts', 'purchasing', 'people', 'pto', 'rates', 'labor', 'reports', 'qbo', 'companies', 'load']
		return { tab: known.includes(k) ? k : '', view: /^[a-z]+$/.test(v || '') ? v : '' }
	}
	let hashPush = false // false: the next address change replaces the current one (first load, Back or Forward)
	// 0.8.13: a followed link is a step of its own, so Back returns to where it was clicked. Each step remembers
	// the panel open on it ({ panel: { kind, id } }); "beside" marks a panel opened beside the same tab, which
	// has no address of its own. Closing that panel takes its step away again.
	let followed = null // the link being followed, until its step is made
	let skipPop = false // the next popstate is our own (a closed panel's step taken away)
	let restoring = false
	const here = () => window.history.state || {}
	function syncHash() {
		if (!state.data) return
		const want = tabHash()
		const url = window.location.pathname + window.location.search + want
		if (window.location.hash !== want) {
			if (hashPush && (followed || !here().beside)) window.history.pushState(followed ? { panel: followed } : null, '', url)
			else window.history.replaceState(null, '', url)
		} else if (followed) {
			window.history.pushState({ panel: followed, beside: true }, '', url)
		} else if (here().beside && !state.editing && !restoring && !skipPop) {
			skipPop = true
			window.history.back()
		}
		followed = null
		hashPush = true
	}

	// Has the open panel something typed or changed that isn't saved? (0.8.13)
	let panelKind = null
	let panelOf = null
	let panelWas = ''
	let panelTyped = false
	const panelClean = () => { panelKind = state.editing; panelOf = state.draft; panelWas = JSON.stringify(state.draft || null); panelTyped = false }
	// 0.8.14: some panels keep what is typed outside state.draft. Each such form is compared with how it was first shown.
	const OWN_FORMS = ['rate', 'pto', 'labor', 'supmail']
	const formWas = new WeakMap()
	const formText = (f) => JSON.stringify(f === PU().mail ? [f.to, f.subject, f.body, f.account, f.pick, f.saveAddress] : f)
	const panelForms = () => ({ rate: () => [R().draft], pto: () => [P().add], labor: () => [LC().d.settings, LC().d.enr, LC().d.ben], supmail: () => [PU().mail], po: () => [PU().recv] }[state.editing] || (() => []))().filter(Boolean)
	const panelWatch = () => {
		if (state.editing !== panelKind || state.draft !== panelOf) panelClean()
		for (const f of panelForms()) if (!formWas.has(f)) formWas.set(f, formText(f))
	}
	const draftSame = () => JSON.stringify(state.draft || null) === panelWas
	const formsSame = () => panelForms().every((f) => !formWas.has(f) || formWas.get(f) === formText(f))
	const panelDirty = () => !!state.editing && (!formsSame() || (!OWN_FORMS.includes(state.editing) && (panelTyped || !draftSame())))
	const leavePanel = () => !panelDirty() || window.confirm('The open panel has changes that aren’t saved. Leave it and lose them?')
	/** What a click does when it closes or replaces the open panel: asks first if something there isn't saved (0.8.14). */
	const leaving = (fn) => (...a) => { if (leavePanel()) fn(...a) }
	const closePanel = leaving(() => { state.editing = null; render() })
	// These boxes have their own button and hold nothing of the panel's own.
	const OWN_BUTTON = ['clo-link', 'clo-merge', 'clo-r-paid']
	for (const t of ['input', 'change']) document.addEventListener(t, (e) => { if (e.target.closest && e.target.closest('.clo-panel') && !OWN_BUTTON.includes(e.target.id)) panelTyped = true }, true)
	// Reloading or closing the browser tab, or leaving CrewLedger: the browser's own question.
	window.addEventListener('beforeunload', (e) => { if (panelDirty()) { e.preventDefault(); e.returnValue = '' } })
	/**
	 * The server's row after a button in the panel did its own save: what is typed in other fields stays, still unsaved.
	 * saved: the fields that went with it. clean: nothing typed elsewhere in the panel is left.
	 */
	function freshDraft(row, saved = {}, clean = false) {
		const d = state.draft
		const was = JSON.parse(panelWas || 'null') || {}
		const typed = panelTyped
		const keep = {}
		for (const k of Object.keys(d)) if (!(k in saved) && JSON.stringify(d[k]) !== JSON.stringify(was[k])) keep[k] = d[k]
		Object.assign(d, row)
		panelClean()
		Object.assign(d, keep)
		panelTyped = typed && !clean
	}

	const panelRef = () => (['job', 'quote', 'receipt', 'po'].includes(state.editing) && state.draft && state.draft.id ? { kind: state.editing, id: state.draft.id } : null)
	function showPanel({ kind, id }) {
		if (kind === 'po') { purOpenPo(id); return }
		const row = kind === 'receipt' ? (state.rrows || []).find((x) => x.id === id) : jobById(id)
		if (!row) { render(); return }
		edit(kind, kind === 'quote' ? { ...row, estimatorId: row.estimatorId ?? '', workType: row.workType ?? '' } : row)
	}
	/** Follow a link: on another tab, or (no tab) beside what is on the screen, which keeps its filters and anything typed there. */
	function follow(ref, tab, first) {
		if (!leavePanel()) return
		if (first) first()
		window.history.replaceState({ ...here(), panel: panelRef() }, '')
		if (tab) { state.tab = tab; state.editing = null }
		followed = ref
		if (ref.kind === 'po') render() // the step is made now; the PO is read after
		showPanel(ref)
	}
	/** After a job or quote is saved beside another screen: read that screen again. */
	function refreshBehind() {
		if (state.tab === 'reports') rpLoad()
		if (state.tab === 'dashboard') dashLoad()
		if (state.tab === 'receipts') loadReceipts()
		if (state.tab === 'approve') apprInit()
		if (state.tab === 'purchasing') { if (PU().view === 'job') purLoadJob(); else if (PU().view === 'pos') purLoadPos() }
		if (state.tab === 'qbo') { if (QB().view === 'money') qbMonth(); else qbMatch() }
	}

	window.addEventListener('popstate', (e) => {
		if (skipPop) {
			skipPop = false
			window.history.replaceState({ ...here(), panel: null }, '')
			if (here().beside && !state.editing) { skipPop = true; window.history.back() }
			return
		}
		if (!state.data) return
		const back = (e.state && e.state.panel) || null
		if (!leavePanel()) {
			const url = window.location.pathname + window.location.search + tabHash()
			window.history.pushState({ panel: panelRef(), beside: window.location.hash === tabHash() }, '', url)
			return
		}
		restoring = true
		goBack()
		if (back) showPanel(back)
		restoring = false
	})
	function goBack() {
		const { tab, view } = tabFromHash(window.location.hash)
		hashPush = false
		if (tab === 'reports' && view && RP().view !== view) {
			const T = RP()
			T.view = view
			if ((view === 'month' || view === 'commission') && T.company === 'all' && T.meta && T.meta.companies.length) T.company = String(T.meta.companies[0].id)
			T.data = null; T.err = ''; T.msg = null
			state.editing = null
			if (tab === state.tab) { if (T.meta) rpLoad(); else render(); return }
		}
		if (tab && tab !== state.tab) openTab(tab)
		else { state.editing = null; render() }
	}

	async function load() {
		const fromHash = tabFromHash(window.location.hash)
		if (fromHash.tab) {
			state.tab = fromHash.tab
			if (fromHash.tab === 'reports' && fromHash.view) RP().view = fromHash.view
		}
		const r = await api('GET', '/office/setup')
		if (!r.ok) {
			state.error = (r.data && r.data.message) || 'Could not load setup.'
		} else {
			state.data = r.data
			if (!isOffice()) state.tab = 'quotes'
			else if (isStaff() && !['quotes', 'jobs', 'dashboard', 'receipts', 'purchasing', 'reports', 'qbo'].includes(state.tab)) state.tab = 'jobs'
		}
		render()
		if (state.data && isOffice() && state.tab === 'approve' && !A().review) apprInit()
	}

	function edit(kind, row) {
		state.editing = kind
		state.errors = []
		state.notes = []
		if (row) {
			state.draft = { ...row }
		} else {
			const firstCo = state.data.companies[0] ? state.data.companies[0].id : null
			state.draft = {
				job: { companyId: firstCo, kind: 'overhead', status: 'open', pinned: false, prevailing: false },
				newjob: { companyId: firstCo, salesRep: false, prevailing: false, workType: '' },
				receipt: { kind: 'invoice', paidHow: 'invoice', jobId: '', docDate: new Date(Date.now() - new Date().getTimezoneOffset() * 60000).toISOString().slice(0, 10), personId: (state.data.me && state.data.me.personId) || '' },
				quote: { companyId: state.qfilter.company ? Number(state.qfilter.company) : firstCo, estimatorId: '', workType: '', salesRep: false },
				person: { companyId: firstCo, entryMode: 'self', onPayroll: true, active: true, uid: '' },
				company: { payPeriodDays: 7, jobNumbering: 'serial' },
			}[kind]
		}
		render()
		const first = document.querySelector('.clo-panel input, .clo-panel select')
		if (first) first.focus()
		if (kind === 'receipt') {
			state.vmatch = null
			loadSupplierNames()
			// Open POs to link a supplier invoice to (0.4.7).
			api('GET', '/office-pos?status=open').then((r) => { state.openPos = r.ok ? r.data.pos : []; if (state.editing === 'receipt') render() })
		}
	}

	async function save() {
		state.saving = true
		render()
		const kind = state.editing
		if (kind === 'receipt') {
			const d = state.draft
			const uploads = []
			if (!d.id) {
				if (!state.rfiles.length) { state.saving = false; state.errors = ['Add the scan, PDF or photo.']; render(); return }
				for (const f of state.rfiles) {
					const token = await uploadFile(await prepareFile(f))
					if (!token) { state.saving = false; state.errors = ['A file didn’t upload. Try again.']; render(); return }
					uploads.push({ token, name: f.name })
				}
			}
			const body = { jobId: d.jobId ? Number(d.jobId) : null, kind: d.kind, paidHow: d.paidHow, card: d.card, vendor: d.vendor, supplierId: d.supplierId || null, amount: d.amount, docDate: d.docDate, invoiceNumber: d.invoiceNumber, dueDate: d.dueDate, note: d.note, personId: d.personId === '' ? null : d.personId, poId: d.poId ? Number(d.poId) : null }
			if (d.id && d.paidHow === 'invoice') body.qboAccount = d.qboAccount || ''
			const r = d.id ? await api('POST', '/receipt-update', { id: d.id, data: body }) : await api('POST', '/receipts', { data: Object.assign(body, { uploads }) })
			state.saving = false
			if (!r.ok) { state.errors = (r.data && (r.data.errors || [r.data.message])) || ['Could not save.']; render(); return }
			state.rfiles = []
			state.draft = { ...r.data.receipt }
			state.rqbo = null
			state.notes = r.data.notes || []
			state.flash = d.id ? 'Saved' : 'Added'
			await loadReceipts()
			setTimeout(() => { state.flash = ''; render() }, 2500)
			return
		}
		if (kind === 'newjob') {
			const r = await api('POST', '/office-new-job', { data: state.draft })
			state.saving = false
			if (!r.ok) {
				state.errors = (r.data && (r.data.errors || [r.data.message])) || ['Could not add the job.']
				render()
				return
			}
			state.data.jobs.push(r.data.job)
			if (r.data.jobNext) state.data.jobNext = r.data.jobNext
			// Open the new job so its number and how each step went are seen.
			state.editing = 'job'
			state.draft = { ...r.data.job }
			state.errors = []
			state.flash = 'Added job ' + r.data.job.number
			render()
			setTimeout(() => { state.flash = ''; render() }, 4000)
			return
		}
		const newQuote = kind === 'quote' && !state.draft.id
		const r = newQuote
			? await api('POST', '/office-quote', { data: state.draft })
			: await api('POST', '/office/' + (kind === 'quote' ? 'job' : kind), { data: state.draft })
		state.saving = false
		if (!r.ok) {
			state.errors = (r.data && (r.data.errors || [r.data.message])) || ['Could not save.']
			render()
			return
		}
		const row = newQuote ? r.data.row : { ...r.data }
		const saveNotes = (!newQuote && row.saveNotes) || []
		delete row.saveNotes
		const list = { job: 'jobs', quote: 'jobs', person: 'people', company: 'companies' }[kind]
		const i = state.data[list].findIndex((x) => x.id === row.id)
		if (i >= 0) state.data[list][i] = row
		else state.data[list].push(row)
		if (r.data.quoteNext) state.data.quoteNext = r.data.quoteNext
		if (newQuote) {
			// Keep the new quote open so its number and any folder notes are seen.
			state.flash = 'Added quote ' + row.number
			state.draft = { ...row, estimatorId: row.estimatorId ?? '', workType: row.workType ?? '' }
			state.notes = r.data.notes || []
			render()
			setTimeout(() => { state.flash = ''; render() }, 4000)
			return
		}
		if (kind === 'company') refreshNext()
		state.flash = 'Saved ' + (row.number || row.displayName || row.code)
		if (kind === 'job' || kind === 'quote') refreshBehind() // opened from another screen: show the change there (0.8.12)
		if (saveNotes.length) {
			// Keep the panel open so what the save changed elsewhere is read.
			state.draft = { ...row }
			state.notes = saveNotes
			render()
			setTimeout(() => { state.flash = ''; render() }, 2500)
			return
		}
		state.editing = null
		render()
		setTimeout(() => { state.flash = ''; render() }, 2500)
	}


	// --- approvals ---------------------------------------------------------------
	const A = () => state.appr
	const fmtH = (n) => (Math.round(Number(n) * 100) / 100).toFixed(2).replace(/\.?0+$/, '') || '0'
	const fmtDate = (iso) => new Date(iso + 'T12:00:00').toLocaleDateString(undefined, { weekday: 'short', month: 'short', day: 'numeric' })

	async function apprInit() {
		const a = A()
		if (!a.companyId && state.data.companies.length) a.companyId = state.data.companies[0].id
		if (!a.companyId) return
		const [r, sh] = await Promise.all([api('GET', '/periods/' + a.companyId), api('GET', '/office-site-hours')])
		a.periods = r.ok ? r.data : []
		a.siteHours = sh.ok ? sh.data : null
		if (!a.start || !a.periods.some((p) => p.start === a.start)) {
			// default to the most recent period that has ended, else the current one
			const today = new Date().toISOString().slice(0, 10)
			const ended = a.periods.find((p) => p.end < today)
			a.start = (a.periods[0] && a.periods[0].status !== 'closed' && !ended) ? a.periods[0].start : (ended || a.periods[0] || {}).start
		}
		await apprLoad()
	}

	async function apprLoad() {
		const a = A()
		if (!a.start) { render(); return }
		const r = await api('GET', `/approvals/${a.companyId}/${a.start}`)
		a.review = r.ok ? r.data : null
		a.err = r.ok ? '' : ((r.data && r.data.message) || 'Could not load time.')
		render()
	}

	async function apprDo(path, body, okMsg) {
		const a = A()
		a.busy = true
		a.err = ''
		render()
		const r = await api('POST', path, body)
		a.busy = false
		if (!r.ok) {
			a.err = (r.data && ((r.data.errors && r.data.errors.join(' ')) || r.data.message)) || 'That didn’t work.'
		} else {
			a.msg = typeof okMsg === 'function' ? okMsg(r.data) : okMsg
			setTimeout(() => { a.msg = ''; render() }, 3000)
		}
		a.backId = null
		a.backNote = ''
		a.confirm = null
		a.reason = ''
		const pr = await api('GET', '/periods/' + a.companyId)
		if (pr.ok) a.periods = pr.data
		await apprLoad()
		return r.ok
	}

	// Site hours saved with an old place: hours entered before their job's site was corrected (0.7.2).
	function siteHoursBlock() {
		const a = A()
		const s = a.siteHours
		if (!s) return null
		if (!s.jobs.length && !s.badStates.length && !a.siteNotes) return h('p', { class: 'clo-hint', id: 'clo-sites-ok' }, '✓ Site hours all match their jobs.')
		const fixable = s.jobs.filter((j) => j.siteOk)
		return h('div', { class: 'clo-sheets' },
			h('h3', {}, 'Hours with an old job site'),
			s.jobs.length ? h('p', { class: 'clo-hint' }, 'These hours were saved with a place that isn’t their job’s site now (the job was corrected after they were entered). Payroll’s By state tab and the reports use the place saved on each hour.') : null,
			s.jobs.length ? h('table', { class: 'clo-table' },
				h('thead', {}, h('tr', {}, ['Job', 'Site now', 'Saved as', 'Hours', 'Dates', 'Closed pay periods'].map((t) => h('th', {}, t)))),
				h('tbody', {}, s.jobs.map((j) => h('tr', {},
					h('td', {}, jobLink(j.jobId, `${j.company} ${j.number}`), j.customer ? ` · ${j.customer}` : ''),
					h('td', { class: j.siteOk ? '' : 'clo-warn' }, j.site + (j.siteOk ? '' : ' (not a US state: fix the job first)')),
					h('td', {}, j.was.map((w) => `${w.place}: ${fmtH(w.hours)} h`).join('; ')),
					h('td', {}, fmtH(j.hours)),
					h('td', {}, j.from === j.to ? j.from : `${j.from} – ${j.to}`),
					h('td', {}, j.closed.map((c) => `${c.company} from ${c.start}`).join(', ') || '—'))))) : null,
			fixable.length ? h('button', { class: 'primary', disabled: a.busy, onclick: async () => {
				a.busy = true; render()
				const r = await api('POST', '/office-site-hours/fix', { jobIds: fixable.map((j) => j.jobId) })
				a.busy = false
				if (r.ok) {
					a.siteHours = { jobs: r.data.jobs, badStates: r.data.badStates }
					const periods = [...new Set(fixable.flatMap((j) => j.closed.map((c) => `${c.company} pay period from ${c.start}`)))]
					a.siteNotes = r.data.notes.concat(periods.length ? ['To get new payroll sheets with the right states, reopen and close again: ' + periods.join(', ') + '.'] : [])
				} else {
					a.siteNotes = [(r.data && r.data.message) || 'That didn’t work.']
				}
				await apprLoad()
			} }, `Fix all: give ${fixable.length === 1 ? 'this job’s' : 'these ' + fixable.length + ' jobs’'} hours the job’s site`) : null,
			s.jobs.length > fixable.length ? h('p', { class: 'clo-hint', id: 'clo-nofix' }, (fixable.length ? 'Fix all leaves out ' : 'There’s no Fix all button yet because the job itself has to be corrected first: ')
				, listed(s.jobs.filter((j) => !j.siteOk).map((j) => jobLink(j.jobId, `${j.company} ${j.number}`))), (fixable.length ? ': correct the job first.' : '.') + ' Its site state isn’t a US state. Open it on the Jobs tab and pick the state from the list; its hours follow.') : null,
			s.badStates.length ? h('div', { class: 'clo-note' },
				h('strong', {}, 'Jobs with a state that isn’t a US state: '),
				s.badStates.flatMap((j, i) => [i ? '; ' : '', jobLink(j.jobId, `${j.company} ${j.number}`), ` (${j.site})`]),
				'. Open each on the Jobs tab and pick the state from the list; its hours follow.') : null,
			a.siteNotes ? h('div', { class: 'clo-note', role: 'status' }, a.siteNotes.map((n) => h('div', {}, n)),
				h('button', { onclick: () => { a.siteNotes = null; render() } }, 'OK')) : null)
	}

	// Crew sheets are approved, sent back and un-approved as one (0.7.1).
	function sheetsBlock(rv, closed) {
		const a = A()
		if (!rv.sheets || !rv.sheets.length) return null
		const btns = (sh) => {
			if (closed) return null
			const id = sh.entryIds[0]
			const key = 'sheet' + sh.sheetId
			if (a.backId === key) {
				return h('div', { class: 'clo-sendback' },
					h('textarea', { id: 'clo-backnote', rows: 2, placeholder: 'What needs fixing? The foreman sees this on the sheet.', oninput: (ev) => { a.backNote = ev.target.value } }, a.backNote),
					h('div', { class: 'clo-actions' },
						h('button', { class: 'primary', disabled: a.busy, onclick: () => {
							if (!a.backNote.trim()) { a.err = 'Say what needs fixing before sending it back.'; render(); return }
							apprDo('/approvals/send-back', { id, note: a.backNote }, 'Crew sheet sent back')
						} }, 'Send the sheet back'),
						h('button', { onclick: () => { a.backId = null; a.backNote = ''; render() } }, 'Cancel')))
			}
			const out = []
			if (sh.status === 'submitted') out.push(h('button', { class: 'primary', disabled: a.busy, onclick: () => apprDo('/approvals/approve', { ids: [id] }, (d) => d.skipped && d.skipped.length ? d.skipped.join(' ') : 'Crew sheet approved') }, 'Approve sheet'))
			if (sh.status === 'approved') out.push(h('button', { disabled: a.busy, onclick: () => apprDo('/approvals/unapprove', { id }, 'Crew sheet un-approved') }, 'Un-approve sheet'))
			if (sh.status !== 'sent_back') out.push(h('button', { onclick: () => { a.backId = key; a.backNote = ''; render(); const t = document.getElementById('clo-backnote'); if (t) t.focus() } }, 'Send sheet back'))
			return h('div', { class: 'clo-btns' }, out)
		}
		return h('section', { class: 'clo-card' },
			h('div', { class: 'clo-card-head' }, h('h3', {}, 'Crew sheets'), h('span', { class: 'clo-hint' }, 'Each sheet is approved or sent back as a whole; its lines also show under each person.')),
			h('table', { class: 'clo-table clo-entries' },
				h('thead', {}, h('tr', {}, ['Date', 'Foreman', 'Jobs', 'Crew', 'Hours', 'Status', ''].map((c) => h('th', {}, c)))),
				h('tbody', {}, rv.sheets.map((sh) => h('tr', { class: sh.flags.length ? 'flag' : '' },
					h('td', {}, fmtDate(sh.date)),
					h('td', {}, h('strong', {}, sh.foreman || '?')),
					h('td', {}, sh.jobLabels.map((x, i) => h('div', {}, jobLink((sh.jobIds || [])[i], x)))),
					h('td', {}, sh.people.join(', ')),
					h('td', {}, fmtH(sh.hours)),
					h('td', {}, h('span', { class: 'clo-st ' + sh.status }, STATUS[sh.status] || sh.status), sh.flags.map((f) => h('div', { class: 'clo-flag' }, f)),
						sh.reviewNote && sh.status === 'sent_back' ? h('div', { class: 'clo-hint' }, 'You: ' + sh.reviewNote) : null),
					h('td', {}, btns(sh)))))))
	}

	// --- Office corrections (0.7.4): add, change or remove anyone's hours, with a reason -------------
	function correctionForm(person) {
		const a = A()
		const c = a.corr
		const d = c.d
		const set = (k) => (ev) => { d[k] = ev.target.value; render() }
		if (c.mode === 'remove') {
			return h('div', { class: 'clo-sendback' },
				h('textarea', { id: 'clo-corr-reason', rows: 2, placeholder: 'Why are these hours being removed? The person sees this on their phone.', oninput: (ev) => { d.reason = ev.target.value } }, d.reason || ''),
				h('div', { class: 'clo-actions' },
					h('button', { class: 'primary', disabled: a.busy, onclick: () => corrSave(`/office-hours/${c.entryId}/remove`, { reason: d.reason || '' }, 'Removed') }, 'Remove these hours'),
					h('button', { onclick: () => { a.corr = null; render() } }, 'Cancel')))
		}
		const jobs = state.data.jobs.filter((j) => ['job', 'standing', 'overhead', 'timeoff'].includes(j.kind)
			&& (j.status === 'open' || j.id === Number(d.jobId))
			&& (person.multiCompany || j.companyId === person.companyId))
		const job = jobById(Number(d.jobId))
		const needSite = d.location === 'site' && job && !job.siteState
		const lwop = isLwop(job)
		return h('div', { class: 'clo-sendback clo-correct' },
			h('div', { class: 'clo-hint' }, c.mode === 'add' ? `Add hours for ${person.displayName} (they count as approved by you). PTO, LWOP and holiday can be for a day still to come: pick the code first.` : 'Change these hours (they count as approved by you)'),
			h('div', { style: 'display:flex;flex-wrap:wrap;gap:8px;align-items:center' },
				h('input', { type: 'date', 'aria-label': 'Date', value: d.workDate || '', max: job && job.kind === 'timeoff' ? `${new Date().getFullYear() + 1}-12-31` : today(), onchange: set('workDate') }),
				h('select', { 'aria-label': 'Job', style: 'max-width:min(100%, 560px)', onchange: set('jobId') },
					h('option', { value: '' }, 'Pick the job or code…'),
					jobs.map((j) => h('option', { value: j.id, selected: Number(d.jobId) === j.id }, `${shownCode(j.number)} ${jobWhat(j, companyName(j.companyId))}`.trim()))),
				h('input', { type: 'number', step: '0.25', min: lwop ? '0' : '0.25', max: '24', style: 'width:80px', 'aria-label': 'Hours', placeholder: lwop ? '0' : 'Hours', value: d.hours ?? '', oninput: (ev) => { d.hours = ev.target.value } }),
				h('select', { 'aria-label': 'Where', onchange: set('location') },
					[['shop', 'Shop'], ['site', 'Job site']].map(([v, l]) => h('option', { value: v, selected: d.location === v }, l))),
				needSite ? [h('input', { 'aria-label': 'Job site town', placeholder: 'Town', value: d.sitePlace || '', oninput: (ev) => { d.sitePlace = ev.target.value } }),
					h('select', { 'aria-label': 'Job site state', onchange: set('siteState') }, stateOptions(d.siteState).map(([v, l]) => h('option', { value: v, selected: v === (d.siteState || '') }, l)))] : null),
			h('input', { 'aria-label': 'Work done', 'data-spell': 'on', placeholder: lwop ? 'Note (optional)' : 'Work done', style: 'width:100%;margin-top:6px', value: d.note || '', oninput: (ev) => { d.note = ev.target.value } }),
			h('textarea', { id: 'clo-corr-reason', rows: 2, style: 'margin-top:6px', placeholder: lwop && c.mode === 'add' ? 'Reason (optional for LWOP). The person sees it on their phone.' : 'Why is the office ' + (c.mode === 'add' ? 'adding' : 'changing') + ' these hours? The person sees this on their phone.', oninput: (ev) => { d.reason = ev.target.value } }, d.reason || ''),
			c.crew && c.mode === 'change' ? h('div', { class: 'clo-hint' }, 'This is a crew sheet line. Changing its date, job or where takes it off the crew sheet; hours and work done stay on it.') : null,
			h('div', { class: 'clo-actions' },
				h('button', { class: 'primary', disabled: a.busy, onclick: () => {
					const entry = { workDate: d.workDate, jobId: Number(d.jobId) || 0, hours: Number(d.hours), note: d.note || '', location: d.location, reason: d.reason || '' }
					if (needSite) { entry.sitePlace = d.sitePlace || ''; entry.siteState = d.siteState || '' }
					corrSave(c.mode === 'add' ? '/office-hours' : `/office-hours/${c.entryId}`, c.mode === 'add' ? { personId: c.personId, entry } : { entry }, c.mode === 'add' ? 'Hours added' : 'Changed')
				} }, c.mode === 'add' ? 'Add hours' : 'Save change'),
				h('button', { onclick: () => { a.corr = null; render() } }, 'Cancel')))
	}
	async function corrSave(path, body, done) {
		const a = A()
		a.busy = true; a.err = ''; render()
		const r = await api('POST', path, body)
		a.busy = false
		if (!r.ok) {
			a.err = (r.data && (r.data.errors || []).join(' ')) || (r.data && r.data.message) || 'That didn’t work.'
			render(); return
		}
		a.corr = null
		a.msg = done
		setTimeout(() => { a.msg = ''; render() }, 3000)
		await apprLoad()
	}
	const corrStart = (mode, row, e) => {
		const a = A()
		a.corr = { mode, personId: row.person.id, entryId: e ? e.id : null, crew: !!(e && e.crew),
			d: e ? { workDate: e.workDate, jobId: e.jobId, hours: e.hours, note: e.note, location: e.location, reason: '' }
				: { workDate: '', jobId: '', hours: '', note: '', location: 'shop', reason: '' } }
		render()
		setTimeout(() => { const t = document.getElementById('clo-corr-reason'); if (t && mode === 'remove') t.focus() }, 0)
	}
	const changeNote = (c) => {
		const what = { add: 'Added', change: 'Changed', remove: 'Removed' }[c.action] || 'Changed'
		return `${what} by ${c.changedByName || c.changedBy}: ${c.reason}` + (c.seenAt ? ' · seen' : ' · not seen yet')
	}

	// Time off already entered for days after this pay period (0.8.1): to look at and correct; it's
	// approved with its own pay period.
	function aheadBlock(rv) {
		if (!rv.ahead || !rv.ahead.length) return null
		return h('section', { class: 'clo-card' },
			h('div', { class: 'clo-card-head' }, h('h3', {}, 'Time off ahead'), h('span', { class: 'clo-hint' }, 'Entered for later pay periods. It comes up for approval with its own pay period.')),
			h('table', { class: 'clo-table clo-entries' },
				h('thead', {}, h('tr', {}, ['Date', 'Person', 'Time off', 'Hours', 'Reason', 'Status', ''].map((c) => h('th', {}, c)))),
				h('tbody', {}, rv.ahead.map((e) => h('tr', {},
					h('td', {}, fmtDate(e.workDate)), h('td', {}, h('strong', {}, e.person.displayName)), h('td', {}, e.job ? jobLink(e.job.id, `${shownCode(e.job.number)} ${jobWhat(e.job)}`) : '?'), h('td', {}, fmtH(e.hours)), h('td', {}, e.note),
					h('td', {}, h('span', { class: 'clo-st ' + e.status }, e.status === 'submitted' ? 'Entered' : STATUS[e.status] || e.status)),
					h('td', {}, A().corr && A().corr.entryId === e.id ? correctionForm(e.person) : h('div', { class: 'clo-btns' },
						h('button', { onclick: () => corrStart('change', e, e) }, 'Change'), h('button', { onclick: () => corrStart('remove', e, e) }, 'Remove'))))))))
	}

	function entryActions(e, closed, row) {
		const a = A()
		if (closed) return null
		if (a.corr && a.corr.entryId === e.id) return correctionForm(row.person)
		const fix = row ? [h('button', { onclick: () => corrStart('change', row, e) }, 'Change'), h('button', { onclick: () => corrStart('remove', row, e) }, 'Remove')] : []
		if (e.crew) {
			// Crew sheet lines are handled on the sheet; a line held on a closed job can still reopen it.
			return e.status === 'pending_reopen' && e.job
				? h('div', { class: 'clo-btns' }, h('button', { class: 'primary', disabled: a.busy, onclick: () => apprDo('/approvals/reopen-job', { jobId: e.job.id }, (d) => `Reopened ${e.job.number}; ${d.released} held entries released`) }, 'Reopen job ' + e.job.number))
				: h('div', { class: 'clo-btns' }, h('span', { class: 'clo-hint' }, 'On the crew sheet above'), fix)
		}
		if (a.backId === e.id) {
			return h('div', { class: 'clo-sendback' },
				h('textarea', { id: 'clo-backnote', rows: 2, placeholder: 'What needs fixing? The person sees this on their phone.', oninput: (ev) => { a.backNote = ev.target.value } }, a.backNote),
				h('div', { class: 'clo-actions' },
					h('button', { class: 'primary', disabled: a.busy, onclick: () => {
						if (!a.backNote.trim()) { a.err = 'Say what needs fixing before sending it back.'; render(); return }
						apprDo('/approvals/send-back', { id: e.id, note: a.backNote, revision: e.revision }, 'Sent back')
					} }, 'Send back'),
					h('button', { onclick: () => { a.backId = null; a.backNote = ''; render() } }, 'Cancel')))
		}
		const btns = []
		if (e.status === 'submitted') btns.push(h('button', { class: 'primary', disabled: a.busy, onclick: () => apprDo('/approvals/approve', { ids: [e.id], revisions: { [e.id]: e.revision } }, 'Approved') }, 'Approve'))
		if (e.status === 'pending_reopen' && e.job) {
			btns.push(h('button', { class: 'primary', disabled: a.busy, onclick: () => apprDo('/approvals/reopen-job', { jobId: e.job.id }, (d) => `Reopened ${e.job.number}; ${d.released} held entries released`) }, 'Reopen job ' + e.job.number))
		}
		if (e.status === 'approved') btns.push(h('button', { disabled: a.busy, onclick: () => apprDo('/approvals/unapprove', { id: e.id, revision: e.revision }, 'Un-approved') }, 'Un-approve'))
		if (e.status !== 'sent_back') btns.push(h('button', { onclick: () => { a.backId = e.id; a.backNote = ''; render(); const t = document.getElementById('clo-backnote'); if (t) t.focus() } }, 'Send back'))
		return h('div', { class: 'clo-btns' }, btns, fix)
	}

	const STATUS = { submitted: 'Waiting', approved: 'Approved', sent_back: 'Sent back', pending_reopen: 'Held: closed job' }

	function personCard(row, closed) {
		const p = row.person
		const t = row.totals
		const flagged = row.flags.length || row.entries.some((e) => e.flags.length)
		return h('section', { class: 'clo-card' + (flagged ? ' flagged' : '') },
			h('div', { class: 'clo-card-head' },
				h('h3', {}, p.displayName),
				h('span', { class: 'clo-hint' }, p.payType === 'salary' ? 'Salary' : ''),
				h('div', { class: 'clo-totals' },
					[['Regular', t.regular], ['OT', t.overtime], ['PTO', t.vacation], ['HOL', t.holiday], ['Total', t.total]].concat(t.unpaid || t.unpaidDays ? [['LWOP', [t.unpaid ? fmtH(t.unpaid) : '', t.unpaidDays ? t.unpaidDays + (t.unpaidDays === 1 ? ' day' : ' days') : ''].filter(Boolean).join(' + ')]] : []).map(([l, v]) =>
						h('span', { class: l === 'OT' && v > 0 ? 'ot' : '' }, h('small', {}, l), ' ', h('strong', {}, typeof v === 'string' ? v : fmtH(v)))))),
			row.flags.map((f) => h('div', { class: 'clo-flag' }, f)),
			row.entries.length ? h('table', { class: 'clo-table clo-entries' },
				h('thead', {}, h('tr', {}, ['Date', 'Job', 'Hours', 'Where', 'Work done', 'Status', ''].map((c) => h('th', {}, c)))),
				h('tbody', {}, row.entries.map((e) => h('tr', { class: e.flags.length ? 'flag' : '' },
					h('td', {}, fmtDate(e.workDate)),
					h('td', {}, h('strong', {}, e.job ? jobLink(e.job.id, shownCode(e.job.number)) : '?'), e.quoteNumber && e.job && e.job.kind === 'overhead' ? h('span', {}, ' · ', jobLink(e.quoteId, e.quoteNumber)) : null, h('div', { class: 'clo-hint' }, e.job ? jobWhat(e.job, companyName(e.job.companyId)) : '')),
					h('td', {}, fmtH(e.hours)),
					h('td', {}, (e.location === 'site' ? 'Site' : 'Shop') + (e.locState ? ` · ${e.locPlace || ''}, ${e.locState}` : '')),
					h('td', {}, e.note,
						e.crew ? h('div', { class: 'clo-hint' }, [
							'Crew sheet: ' + (e.crew.foreman || '?'),
							e.crew.lunch ? null : 'no lunch',
							e.crew.weatherDelay ? 'weather delay' : null,
							e.crew.equipment.length ? 'equipment: ' + e.crew.equipment.map((q) => `${q.name}${q.kind === 'rental' ? ' (rental)' : ''}${q.hours ? ' ' + q.hours + ' h' : ''}`).join(', ') : null,
						].filter(Boolean).join(' · ')) : null,
						e.crew && e.crew.extraNote ? h('div', { class: 'clo-hint' }, 'Note: ' + e.crew.extraNote) : null,
						e.reviewNote && e.status === 'sent_back' ? h('div', { class: 'clo-hint' }, 'You: ' + e.reviewNote) : null,
						e.officeChange ? h('div', { class: 'clo-warn' }, changeNote(e.officeChange)) : null),
					h('td', {}, h('span', { class: 'clo-st ' + e.status }, STATUS[e.status] || e.status), e.flags.map((f) => h('div', { class: 'clo-flag' }, f))),
					h('td', {}, entryActions(e, closed, row)))))) : null,
			(row.removed || []).length ? h('div', { class: 'clo-hint' }, h('strong', {}, 'Removed by the office: '),
				row.removed.map((c) => `${fmtDate(c.workDate)} ${(c.before && c.before.job) || ''} ${fmtH((c.before && c.before.hours) || 0)} h (${changeNote(c)})`).join('; ')) : null,
			!closed ? (A().corr && A().corr.mode === 'add' && A().corr.personId === row.person.id
				? correctionForm(row.person)
				: h('button', { style: 'margin-top:8px', onclick: () => corrStart('add', row, null) }, '+ Add hours for ' + row.person.displayName)) : null)
	}

	// --- Prevailing wage per job (0.4.6) -----------------------------------------------------
	const PW = () => state.pwJob
	async function pwLoad(jobId) {
		const r = await api('GET', '/office-pw?jobId=' + jobId)
		state.pwJob = { jobId, data: r.ok ? r.data : null, err: r.ok ? '' : ((r.data && r.data.message) || 'Couldn’t load the rates.'), add: { classification: '', base: '', fringe: '', effectiveFrom: '' }, copyFrom: '', check: null, from: addDaysIso(today(), -27), to: today() }
		render()
	}
	const addDaysIso = (iso, n) => { const d = new Date(iso + 'T12:00:00'); d.setDate(d.getDate() + n); return d.toISOString().slice(0, 10) }
	function pwSection() {
		const d = state.draft
		const T = PW()
		if (!T || T.jobId !== d.id) { pwLoad(d.id); return h('div', { class: 'clo-chat' }, h('h4', {}, 'Prevailing-wage rates'), h('p', {}, 'Loading…')) }
		if (!T.data) return h('div', { class: 'clo-err' }, T.err)
		const A2 = T.add
		const done = (r, msg) => {
			if (!r.ok) { T.err = ((r.data && (r.data.errors || [r.data.message])) || ['That didn’t work.']).join(' '); render(); return false }
			T.err = ''
			if (draftSame()) panelClean()
			if (r.data.rates) T.data.rates = r.data.rates
			state.flash = msg
			setTimeout(() => { state.flash = ''; render() }, 2500)
			render()
			return true
		}
		const inp = (k, label, ph, type = 'text') => h('label', { class: 'clo-mini' }, h('span', {}, label),
			h('input', { type, value: A2[k], placeholder: ph || '', 'aria-label': label, oninput: (e) => { A2[k] = e.target.value } }))
		return h('div', { class: 'clo-chat' },
			h('h4', {}, 'Prevailing-wage rates on this job'),
			h('p', { class: 'clo-hint' }, 'From the job’s wage determination: base and fringe per hour for each classification. Leave “from” empty unless a rate changes part way through the job. Each person’s classification is on the People tab. Only site hours count.'),
			T.data.rates.length ? h('table', { class: 'clo-table clo-entries' },
				h('thead', {}, h('tr', {}, ['Classification', 'Base', 'Fringe', ''].map((c) => h('th', {}, c)))),
				h('tbody', {}, T.data.rates.map((r) => h('tr', {},
					h('td', {}, r.classification, r.effectiveFrom ? h('div', { class: 'clo-hint' }, 'from ' + fmtDay(r.effectiveFrom)) : null),
					h('td', {}, usd(r.base)), h('td', {}, usd(r.fringe)),
					h('td', {}, h('button', { 'aria-label': 'Remove this rate', onclick: async () => {
						if (!confirm(`Remove the ${r.classification} rate? It’s kept in the log.`)) return
						done(await api('POST', '/office-pw-rate-remove', { id: r.id }), 'Rate removed')
					} }, '✕')))))) : h('p', { class: 'clo-hint' }, 'No rates on this job yet.'),
			h('div', { class: 'clo-minirow' },
				inp('classification', 'Classification', 'Ironworker'), inp('base', 'Base / h', '45.50'), inp('fringe', 'Fringe / h', '22.10'), inp('effectiveFrom', 'From (optional)', '', 'date'),
				h('button', { onclick: async () => {
					if (done(await api('POST', '/office-pw-rate', { data: { jobId: d.id, ...A2 } }), 'Rate added')) { T.add = { classification: '', base: '', fringe: '', effectiveFrom: '' }; render() }
				} }, 'Add rate')),
			T.data.copyFrom.length ? h('div', { class: 'clo-minirow' },
				h('select', { 'aria-label': 'Copy rates from another job', onchange: (e) => { T.copyFrom = e.target.value } },
					[h('option', { value: '' }, 'Same determination as another job? Copy its rates…')].concat(T.data.copyFrom.map((j) =>
						h('option', { value: String(j.id), selected: String(T.copyFrom) === String(j.id) }, `${companyName(j.companyId)} ${j.number} ${j.customer || ''}${j.determination ? ' · ' + j.determination : ''} (${j.rates} rates)`)))),
				h('button', { disabled: !T.copyFrom, onclick: async () => {
					const r = await api('POST', '/office-pw-copy', { fromJobId: Number(T.copyFrom), toJobId: d.id })
					done(r, r.ok ? `Copied ${r.data.copied} rates` : '')
				} }, 'Copy')) : null,
			T.data.seesRates ? [
				h('h4', { style: 'margin-top:12px' }, 'Check pay against these rates'),
				h('div', { class: 'clo-minirow' },
					h('label', { class: 'clo-mini' }, h('span', {}, 'From'), h('input', { type: 'date', value: T.from, onchange: (e) => { T.from = e.target.value } })),
					h('label', { class: 'clo-mini' }, h('span', {}, 'To'), h('input', { type: 'date', value: T.to, onchange: (e) => { T.to = e.target.value } })),
					h('button', { onclick: async () => {
						const r = await api('GET', `/office-pw-check?jobId=${d.id}&from=${T.from}&to=${T.to}`)
						T.check = r.ok ? r.data : { error: (r.data && r.data.message) || 'Couldn’t check.' }
						render()
					} }, 'Check')),
				T.check ? (T.check.error ? h('div', { class: 'clo-err' }, T.check.error) : [
					h('p', { class: 'clo-hint' }, `${fmtH(T.check.siteHours)} site hours${T.check.otherHours ? ` (${fmtH(T.check.otherHours)} shop hours not counted)` : ''}. Pay above base counts toward fringe; any shortfall is extra cash owed.`),
					T.check.rows.length ? h('table', { class: 'clo-table clo-entries clo-fit' },
						h('thead', {}, h('tr', {}, h('th', {}, 'Person'), h('th', { style: 'width:56px' }, 'Site h'), h('th', { style: 'width:76px' }, 'Owed'))),
						h('tbody', {}, T.check.rows.map((r) => h('tr', {},
							h('td', {}, r.person, h('div', { class: 'clo-hint' }, (r.classification || 'no classification') + (r.required !== null ? ` · needs ${usd(r.required)}/h, paid ${usd(r.paid)}/h` : '')),
								r.notes.map((n) => h('div', { class: 'clo-warn' }, n))),
							h('td', {}, fmtH(r.hours)),
							h('td', {}, r.owed ? h('strong', { class: 'clo-warn' }, usd(r.owed)) : (r.required !== null ? 'none' : '—')))))) : h('p', { class: 'clo-hint' }, 'No site hours on this job in those dates.'),
				]) : null,
			] : h('p', { class: 'clo-hint' }, 'Checking pay against these rates is for people who see pay rates.'),
			T.err ? h('div', { class: 'clo-err' }, T.err) : null)
	}

	// --- Sales rep sign-off sheet (0.4.6) ------------------------------------------------------
	function signoffBar(rv, closed) {
		const s = rv.signoff
		if (!s) return null
		const a = A()
		const url = OC.generateUrl(`/apps/crewledger/signoff/${a.companyId}/${a.start}`)
		const jobs = listed(s.jobs.map((n) => { const j = state.data.jobs.find((x) => x.companyId === a.companyId && x.number === n && x.kind !== 'quote'); return j ? jobLink(j.id, n) : n }))
		if (!closed) {
			return h('div', { class: 'clo-note' }, `${s.repName} sign-off: ${fmtH(s.hours)} h on `, jobs, ' this period. The sheet is made when the period closes. ',
				h('a', { class: 'clo-back', href: url, target: '_blank', rel: 'noopener' }, 'Preview ↗'))
		}
		if (!s.path) return null
		return h('div', { class: 'clo-note' },
			h('strong', {}, `${s.repName} sign-off: `), `${fmtH(s.hours)} h on `, jobs, '. ',
			h('a', { class: 'clo-back', href: url, target: '_blank', rel: 'noopener' }, 'Print the sheet ↗'),
			s.signedAt
				? [h('div', {}, `Signed · marked by ${s.signedBy} on ${new Date(s.signedAt * 1000).toLocaleDateString()}`,
					s.scanPath ? [' · ', h('a', { class: 'clo-back', href: url + '?scan=1', target: '_blank', rel: 'noopener' }, 'signed copy ↗')] : null, ' ',
					h('button', { onclick: () => { if (confirm('Mark the sign-off sheet as not signed? The scan stays in Files.')) apprDo('/approvals/signoff-unsigned', { companyId: a.companyId, start: a.start }, 'Marked not signed') } }, 'Not signed after all'))]
				: h('div', { class: 'clo-minirow' },
					h('span', {}, 'Not signed yet. Payroll isn’t held up for it. '),
					h('input', { type: 'file', accept: '.pdf,image/*', 'aria-label': 'Signed scan', onchange: (e) => { a.scan = e.target.files[0] || null } }),
					h('button', { class: 'primary', disabled: a.busy, onclick: async () => {
						let token = null
						if (a.scan) {
							a.busy = true; render()
							token = await uploadFile(await prepareFile(a.scan))
							a.busy = false
							if (!token) { a.err = 'The scan didn’t upload. Try again.'; render(); return }
						}
						await apprDo('/approvals/signoff-signed', { companyId: a.companyId, start: a.start, token, fileName: a.scan ? a.scan.name : null }, a.scan ? 'Marked signed; scan saved next to the sheet' : 'Marked signed')
						a.scan = null
					} }, a.scan ? 'Add scan and mark signed' : 'Mark signed')))
	}

	function viewApprove() {
		const a = A()
		if (!state.data.companies.length) return h('div', { class: 'clo-note' }, 'Add a company first.')
		const rv = a.review
		const closed = rv && rv.status === 'closed'
		const toolbar = h('div', { class: 'clo-toolbar' },
			h('select', { 'aria-label': 'Company', onchange: async (e) => { a.companyId = Number(e.target.value); a.start = null; a.review = null; await apprInit() } },
				state.data.companies.map((c) => h('option', { value: String(c.id), selected: a.companyId === c.id }, `${c.code} · ${c.name}`))),
			h('select', { 'aria-label': 'Pay period', onchange: async (e) => { a.start = e.target.value; a.confirm = null; await apprLoad() } },
				a.periods.map((p) => h('option', { value: p.start, selected: a.start === p.start }, `${fmtDate(p.start)} – ${fmtDate(p.end)}${p.status === 'closed' ? ' · closed' : p.status === 'reopened' ? ' · reopened' : ''}`))),
			rv ? h('span', { class: 'clo-count' }, `${rv.counts.submitted} waiting · ${rv.counts.approved} approved · ${rv.counts.sentBack} sent back · ${rv.counts.pending} held`) : null,
			a.msg ? h('span', { class: 'clo-flash', role: 'status' }, a.msg) : null)
		if (!rv) return [toolbar, siteHoursBlock(), a.err ? h('div', { class: 'clo-err' }, a.err) : h('p', {}, 'Loading…')]

		// A crew sheet with any flagged line is left for a look, whole.
		const flaggedSheets = new Set((rv.sheets || []).filter((sh) => sh.flags.length || sh.status !== 'submitted').map((sh) => sh.sheetId))
		const clean = rv.people.flatMap((r) => r.entries).filter((e) => e.status === 'submitted' && e.flags.length === 0 && !(e.crew && flaggedSheets.has(e.crew.sheetId)))
		const remaining = rv.counts.submitted + rv.counts.sentBack + rv.counts.pending
		const people = [...rv.people].sort((x, y) => {
			const fx = (x.flags.length || x.entries.some((e) => e.flags.length)) ? 0 : 1
			const fy = (y.flags.length || y.entries.some((e) => e.flags.length)) ? 0 : 1
			return fx - fy
		})

		let closeBar
		if (closed) {
			closeBar = h('div', { class: 'clo-closebar closed' },
				h('strong', {}, 'This pay period is closed.'),
				rv.filePath ? [' Payroll sheet: ', h('a', { class: 'clo-back', href: OC.generateUrl('/apps/files/?dir=/' + encodeURIComponent(rv.filePath.split('/').slice(0, -1).join('/')).replace(/%2F/g, '/')) }, rv.filePath)] : null,
				canPayroll() ? (a.confirm === 'reopen'
					? h('div', { class: 'clo-sendback' },
						h('p', {}, h('strong', {}, 'Are you sure? '), 'Reopening lets you change approved time. The current payroll sheet is renamed “replaced”, and a new one is made when you close again. This is logged.'),
						h('textarea', { id: 'clo-reason', rows: 2, placeholder: 'Reason for reopening (required)', oninput: (ev) => { a.reason = ev.target.value } }, a.reason),
						h('div', { class: 'clo-actions' },
							h('button', { class: 'clo-danger', disabled: a.busy, onclick: () => {
								if (!a.reason.trim()) { a.err = 'Give a reason for reopening.'; render(); return }
								apprDo('/approvals/reopen', { companyId: a.companyId, start: a.start, reason: a.reason }, 'Pay period reopened')
							} }, 'Yes, reopen it'),
							h('button', { onclick: () => { a.confirm = null; render() } }, 'Cancel')))
					: h('button', { onclick: () => { a.confirm = 'reopen'; a.reason = ''; render() } }, 'Reopen pay period…')) : null)
		} else {
			// Closing before the last day of the period has to be confirmed (0.7.4).
			const todayIso = new Date(Date.now() - new Date().getTimezoneOffset() * 60000).toISOString().slice(0, 10)
			const early = todayIso <= rv.end
			const earlyDays = early ? Math.round((new Date(rv.end + 'T12:00') - new Date(todayIso + 'T12:00')) / 86400000) + 1 : 0
			closeBar = h('div', { class: 'clo-closebar' },
				canApprove() ? h('button', { class: 'primary', disabled: a.busy || clean.length === 0, onclick: () => apprDo('/approvals/approve', { ids: clean.map((e) => e.id) }, (d) => `Approved ${d.approved}`) },
					`Approve all without flags (${clean.length})`) : null,
				canPayroll() ? (a.confirm === 'close'
					? [h('span', { class: early ? 'clo-warn' : '' }, early ? ` This pay period runs until ${fmtDay(rv.end)}, ${earlyDays === 1 ? 'today' : earlyDays + ' more days counting today'}. ${(rv.toCome || []).length ? 'Time off still to come will be on this payroll sheet: ' + rv.toCome.join('; ') + '. ' : ''}Close it anyway? ` : ' Close and make the payroll sheet? '),
						h('button', { class: 'primary', disabled: a.busy, onclick: () => apprDo('/approvals/close', { companyId: a.companyId, start: a.start, early }, (d) => 'Closed. Sheet saved to ' + d.filePath + (d.note ? ' — ' + d.note : '')) }, early ? 'Yes, close it early' : 'Yes, close it'),
						h('button', { onclick: () => { a.confirm = null; render() } }, 'Cancel')]
					: h('button', { disabled: a.busy || remaining > 0, title: remaining > 0 ? 'Approve or resolve every entry first' : '', onclick: () => { a.confirm = 'close'; render() } }, 'Close pay period')) : null,
				(canApprove() || canPayroll()) && remaining > 0 ? h('span', { class: 'clo-hint' }, `${remaining} left to approve or resolve before closing`) : null)
		}
		return [toolbar, siteHoursBlock(), closeBar, signoffBar(rv, closed), a.err ? h('div', { class: 'clo-err', role: 'alert' }, a.err) : null,
			canApprove() ? sheetsBlock(rv, closed) : null, canApprove() ? people.map((r) => personCard(r, closed)) : null, canApprove() ? aheadBlock(rv) : null]
	}

	// --- views -----------------------------------------------------------------
	// Boxes for words get the spell check (0.8.1); names, addresses, paths, codes and lists don't.
	const SPELL = ['notes', 'note', 'description', 'dueNote', 'whereNote', 'poTerms', 'poTaxNote', 'taxNote', 'followupNotes', 'reason']
	const spellOf = (name) => (SPELL.includes(name) ? 'on' : 'off')

	function field([name, label, type, extra]) {
		const v = state.draft[name]
		const set = (val) => { state.draft[name] = val; if ((state.editing === 'newjob' && (name === 'companyId' || name === 'salesRep')) || name === 'prevailing') render() }
		const id = 'clo-f-' + name
		if (type === 'note') return h('p', { class: 'clo-hint' }, extra)
		if (type === 'vendor') return vendorField(id, label, extra)
		if (type === 'check') {
			return h('label', { class: 'clo-check' },
				h('input', { type: 'checkbox', checked: !!v, onchange: (e) => set(e.target.checked) }), ' ', label)
		}
		let input
		if (type === 'select') {
			input = h('select', { id, onchange: (e) => { set(e.target.value); render() } },
				extra.map(([val, text]) => h('option', { value: String(val), selected: String(v ?? '') === String(val) }, text)))
		} else if (type === 'textarea') {
			input = h('textarea', { id, rows: 3, 'data-spell': spellOf(name), oninput: (e) => set(e.target.value) }, v || '')
		} else {
			input = h('input', { id, type: type === 'date' ? 'date' : 'text', 'data-spell': type === 'date' ? null : spellOf(name), value: v ?? '', oninput: (e) => set(e.target.value) })
		}
		return h('div', { class: 'clo-field' },
			h('label', { for: id }, label), input,
			type !== 'select' && extra ? h('span', { class: 'clo-hint' }, extra) : null)
	}

	// 0.8.11: the vendor of a receipt: suppliers are suggested while typing and picking one ties the receipt
	// to it. A name that fits none gets "Same as …?"; CrewLedger then remembers it for that supplier. Only
	// this field changes while typing.
	async function loadSupplierNames() {
		const r = await api('GET', '/office-suppliers')
		state.supNames = r.ok ? r.data.suppliers.filter((s) => s.active).map((s) => ({ id: s.id, name: s.name, also: s.aliases, companies: Object.keys(s.buysFor || {}) })) : []
		if (state.editing === 'receipt') render()
	}
	let vendorTimer = null
	function vendorField(id, label, companyId) {
		const d = state.draft
		const list = (state.supNames || []).filter((s) => !companyId || s.companies.includes(String(companyId)))
		const invoice = d.paidHow === 'invoice'
		const under = h('div', { class: 'clo-vendor', role: 'status' })
		const box = h('input', { id, type: 'text', autocomplete: 'off', value: d.vendor ?? '', placeholder: invoice ? 'Type a few letters and pick the supplier' : 'Supplier or store',
			oninput: (e) => { d.vendor = e.target.value; d.supplierId = null; d.supplierName = null; paint(null); look() } })
		const pick = (s) => { d.supplierId = s.id; d.supplierName = s.name; d.vendor = s.name; box.value = s.name; state.errors = []; paint(null) }
		const fail = (r) => { state.errors = errsOf(r, 'That didn’t work.'); render() }
		// one click: remember the typed name for the supplier. A saved receipt is tied at once.
		const same = async (s) => {
			const name = String(d.vendor || '').trim()
			const row = d.id && (state.rrows || []).find((x) => x.id === d.id)
			const saved = row && (row.vendor || '') === name
			const r = await api('POST', '/office-supplier-name', { supplierId: s.id, name, receiptId: saved ? d.id : null })
			if (!r.ok) { fail(r); return }
			pick(s)
			state.flash = `“${name}” is remembered as ${s.name}`
			setTimeout(() => { state.flash = ''; render() }, 3000)
			if (saved) { state.rqbo = null; await loadReceipts() }
			await loadSupplierNames()
		}
		const addNew = async () => {
			const name = String(d.vendor || '').trim()
			const r = await api('POST', '/office-supplier', { data: { name, active: true, buysFor: { [companyId]: '' } } })
			if (!r.ok) { fail(r); return }
			pick(r.data.supplier)
			state.flash = `Added ${name} to the supplier list`
			setTimeout(() => { state.flash = ''; render() }, 3000)
			await loadSupplierNames()
		}
		const small = (text, on) => h('button', { type: 'button', disabled: state.saving, onclick: on }, text)
		const paint = (m) => {
			const typed = String(d.vendor || '').trim()
			if (d.supplierId) {
				const name = d.supplierName || (list.find((s) => s.id === d.supplierId) || {}).name || ''
				under.replaceChildren(h('span', { class: 'clo-hint' }, '✓ On the supplier list' + (name && name !== typed ? ' as ' + name : '')))
				return
			}
			const hits = nameHits(list, typed)
			const out = hits.length ? [h('div', { class: 'clo-picks', role: 'group', 'aria-label': 'Suppliers that fit' }, hits.map((s) => small(s.name, () => pick(s))))] : []
			if (m && m.name === typed && m.supplier) out.push(h('span', { class: 'clo-hint' }, '✓ That’s ' + m.supplier.name + ' on the supplier list'))
			else if (m && m.name === typed && (m.suggestions.length || invoice)) {
				const rest = list.filter((s) => !m.suggestions.some((x) => x.id === s.id))
				out.push(h('h4', {}, 'Same as a supplier on the list?'),
					h('p', { class: 'clo-hint' }, `“${typed}” isn’t on the supplier list.` + (invoice ? ' An invoice to pay needs a supplier from the list.' : '')),
					h('div', { class: 'clo-picks' },
						m.suggestions.map((s) => small(`Same as ${s.name}`, () => same(s))),
						invoice && rest.length ? h('select', { 'aria-label': 'Same as another supplier', onchange: (e) => { const s = rest.find((x) => String(x.id) === e.target.value); if (s) same(s) } },
							h('option', { value: '' }, 'Same as another one…'), rest.map((s) => h('option', { value: String(s.id) }, s.name))) : null,
						invoice ? small('Add it as a new supplier', addNew) : null))
			}
			under.replaceChildren(...out)
		}
		const look = () => {
			clearTimeout(vendorTimer)
			const name = String(d.vendor || '').trim()
			if (d.supplierId || name.length < 2 || !companyId) return
			vendorTimer = setTimeout(async () => {
				const r = await api('GET', '/office-supplier-match?' + new URLSearchParams(Object.assign({ name, companyId }, d.poId ? { poId: d.poId } : {})))
				if (!r.ok || state.draft !== d || d.supplierId || String(d.vendor || '').trim() !== name) return
				state.vmatch = { ...r.data, name, companyId, poId: d.poId || '' }
				// the page may have been drawn again meanwhile; then it's drawn from state.vmatch
				if (under.isConnected) paint(state.vmatch)
				else render()
			}, 350)
		}
		const V = state.vmatch
		const fits = V && V.name === String(d.vendor || '').trim() && V.companyId === companyId && V.poId === (d.poId || '')
		paint(fits ? V : null)
		if (!fits) look()
		return h('div', { class: 'clo-field' }, h('label', { for: id }, label), box, under)
	}

	const chatUrl = (token) => OC.generateUrl('/call/' + token)

	async function jobChat(mode, token) {
		state.saving = true
		state.errors = []
		render()
		const r = await api('POST', '/office-job-chat', { jobId: state.draft.id, mode, token: token || '' })
		state.saving = false
		if (!r.ok) {
			state.errors = (r.data && (r.data.errors || [r.data.message])) || ['Talk didn’t answer.']
		} else {
			const i = state.data.jobs.findIndex((x) => x.id === r.data.id)
			if (i >= 0) state.data.jobs[i] = r.data
			freshDraft({ talkToken: r.data.talkToken, folderPath: r.data.folderPath })
			state.flash = mode === 'unlink' ? 'Chat unlinked' : 'Job chat ready'
			setTimeout(() => { state.flash = ''; render() }, 2500)
		}
		render()
	}

	function chatSection() {
		const d = state.draft
		if (state.editing === 'quote' && d.id && state.data.talk && d.status !== 'won') {
			return h('div', { class: 'clo-chat' },
				h('h4', {}, 'Quote chat'),
				d.talkToken
					? h('p', {}, h('a', { class: 'clo-back', href: chatUrl(d.talkToken), target: '_blank', rel: 'noopener' }, 'Open the quote chat ↗'),
						h('span', { class: 'clo-hint' }, ' The quote folder’s Pictures folder is shared in. If the quote is won it becomes the job chat.'))
					: [h('p', { class: 'clo-hint' }, 'No chat. A quote chat has the office and the estimator in it and the quote folder’s Pictures folder shared in (not the estimate). If the quote is won it becomes the job chat.'),
						h('div', { class: 'clo-actions' }, h('button', { disabled: state.saving, onclick: () => quoteAction('/office-quote-chat', { jobId: d.id }, () => 'Quote chat made') }, 'Make quote chat'))])
		}
		if (state.editing !== 'job' || !d.id || !state.data.talk) return null
		return h('div', { class: 'clo-chat' },
			h('h4', {}, 'Job chat'),
			d.talkToken
				? [h('p', {}, h('a', { class: 'clo-back', href: chatUrl(d.talkToken), target: '_blank', rel: 'noopener' }, 'Open the Talk chat ↗')),
					d.folderPath ? h('p', { class: 'clo-hint' }, 'Files: ', h('a', { class: 'clo-back', href: OC.generateUrl('/apps/files/?dir=/' + encodeURIComponent(d.folderPath).replace(/%2F/g, '/')), target: '_blank', rel: 'noopener' }, d.folderPath)) : null,
					h('div', { class: 'clo-actions' },
						h('button', { disabled: state.saving, onclick: () => jobChat('create') }, 'Fix members and folder'),
						h('button', { disabled: state.saving, onclick: () => jobChat('unlink') }, 'Unlink'))]
				: [h('p', { class: 'clo-hint' }, 'No chat yet. Make one, or link a chat you already have (paste its link).'),
					h('div', { class: 'clo-actions' },
						h('button', { class: 'primary', disabled: state.saving, onclick: () => jobChat('create') }, 'Make job chat'),
						h('input', { id: 'clo-link', type: 'text', placeholder: 'Paste chat link', style: 'flex:1;margin:0' }),
						h('button', { disabled: state.saving, onclick: () => jobChat('link', document.getElementById('clo-link').value) }, 'Link'))])
	}

	async function refreshNext() {
		const r = await api('GET', '/office/setup')
		if (r.ok) {
			state.data.quoteNext = r.data.quoteNext
			state.data.jobNext = r.data.jobNext
			render()
		}
	}

	async function quoteFolder() {
		state.saving = true
		state.errors = []
		render()
		const r = await api('POST', '/office-quote-folder', { jobId: state.draft.id })
		state.saving = false
		if (!r.ok) {
			state.errors = (r.data && (r.data.errors || [r.data.message])) || ['Could not make the folder.']
		} else {
			const i = state.data.jobs.findIndex((x) => x.id === r.data.row.id)
			if (i >= 0) state.data.jobs[i] = r.data.row
			freshDraft({ folderPath: r.data.row.folderPath })
			state.notes = r.data.notes || []
			state.flash = 'Folder ready'
			setTimeout(() => { state.flash = ''; render() }, 2500)
		}
		render()
	}

	function quoteSection() {
		const d = state.draft
		if (state.editing !== 'quote') return null
		if (!d.id) {
			const next = state.data.quoteNext && state.data.quoteNext[d.companyId]
			return h('p', { class: 'clo-hint' }, next ? `Gets the next number, ${next}, and a folder with a copy of the estimate template.` : '')
		}
		return h('div', { class: 'clo-chat' },
			h('h4', {}, d.status === 'won' ? 'Folder (now the job’s)' : 'Quote folder'),
			d.folderPath
				? h('p', {}, h('a', { class: 'clo-back', href: filesUrl(d.folderPath), target: '_blank', rel: 'noopener' }, d.folderPath + ' ↗'))
				: h('p', { class: 'clo-hint' }, 'No folder yet.'),
			d.status === 'won' || !isOffice() ? null : h('div', { class: 'clo-actions' },
				h('button', { disabled: state.saving, onclick: quoteFolder }, d.folderPath ? 'Add anything missing (estimate, subfolders)' : 'Make folder')),
			d.status === 'won' ? null : h('p', { class: 'clo-hint' }, 'Changing the customer or description later doesn’t rename the folder.'),
			d.status !== 'won' && d.quoteEstValue !== null && d.quoteEstValue !== undefined ? h('p', { class: 'clo-hint' }, `The estimate’s total, last read: ${usd(d.quoteEstValue)}` + (d.quoteValue ? ' (the typed value is used instead).' : '.')) : null)
	}

	// --- follow-up, won, lost ------------------------------------------------------
	function replaceRow(row) {
		if (!row) return
		const i = state.data.jobs.findIndex((x) => x.id === row.id)
		if (i >= 0) state.data.jobs[i] = { ...state.data.jobs[i], ...row }
		else state.data.jobs.push(row)
	}

	async function quoteAction(path, body, okMsg) {
		state.saving = true
		state.errors = []
		state.notes = []
		render()
		const r = await api('POST', path, body)
		state.saving = false
		if (!r.ok) {
			state.errors = (r.data && (r.data.errors || [r.data.message])) || ['That didn’t work.']
			render()
			return null
		}
		replaceRow(r.data.row)
		replaceRow(r.data.quote)
		replaceRow(r.data.job)
		const fresh = jobById(state.draft.id)
		if (fresh) freshDraft(fresh, body, true)
		state.notes = r.data.notes || []
		state.flash = okMsg(r.data)
		setTimeout(() => { state.flash = ''; render() }, 4000)
		render()
		refreshBehind()
		return r.data
	}

	function stepList(job) {
		const steps = parseSteps(job)
		const byHand = !job.quoteId
		return h('ul', { class: 'clo-steps' }, Object.keys(STEP_LABEL).filter((k) => !(byHand && k === 'hours')).map((k) => {
			const st = steps[k]
			const mark = !st ? '…' : (st.ok ? '✓' : '✗')
			return h('li', { class: st && !st.ok ? 'clo-warn' : '' }, `${mark} ${byHand && k === 'folder' ? 'Office folder made' : STEP_LABEL[k]}`, st && st.msg ? h('span', { class: 'clo-hint' }, ' — ' + st.msg) : null)
		}))
	}

	// From one panel to the other: the Quotes and Jobs tabs lead to each other; on any other screen it opens there.
	const panelJob = (j) => (isOffice() ? numberLink(shownCode(j.number), 'Open job ' + j.number, () => openJob(j.id, state.tab === 'quotes' ? 'jobs' : null)) : j.number)
	const panelQuote = (q) => numberLink(q.number, 'Open quote ' + q.number, () => openQuote(q.id, state.tab === 'jobs' ? 'quotes' : null))
	function wonSection() {
		const d = state.draft
		const job = jobById(d.wonJobId)
		const fu = h('div', { class: 'clo-chat' },
			h('h4', {}, 'Follow-up'),
			h('div', { class: 'clo-field' }, h('label', { for: 'clo-fu-date' }, 'Follow up on'),
				h('input', { id: 'clo-fu-date', type: 'date', value: d.followupDate || '', oninput: (e) => { d.followupDate = e.target.value } })),
			h('div', { class: 'clo-field' }, h('label', { for: 'clo-fu-notes' }, 'Follow-up notes'),
				h('textarea', { id: 'clo-fu-notes', rows: 3, oninput: (e) => { d.followupNotes = e.target.value } }, d.followupNotes || '')),
			h('div', { class: 'clo-actions' }, h('button', { disabled: state.saving, onclick: () => quoteAction('/office-quote-followup',
				{ jobId: d.id, followupDate: d.followupDate || '', followupNotes: d.followupNotes || '' }, () => 'Follow-up saved') }, 'Save follow-up')))
		const cardFlag = parseSteps(d).cardIn
		const flag = d.status === 'open' && cardFlag
			? h('div', { class: 'clo-note' }, `The Deck card is in the ${cardFlag} stack but the quote is still open. Mark it ${cardFlag} here to confirm.`) : null
		let close
		if (d.status === 'won') {
			close = h('div', { class: 'clo-chat' }, h('h4', {}, 'Won'),
				job ? [h('p', {}, 'Job ', h('strong', {}, panelJob(job)), job.folderPath ? [' · ', h('a', { class: 'clo-back', href: filesUrl(job.folderPath), target: '_blank', rel: 'noopener' }, 'folder ↗')] : null,
					job.talkToken ? [' · ', h('a', { class: 'clo-back', href: chatUrl(job.talkToken), target: '_blank', rel: 'noopener' }, 'chat ↗')] : null),
				isOffice() && jobsOf(d).length > 1 ? h('p', { class: 'clo-hint' }, 'Also: ', listed(jobsOf(d).filter((j) => j.id !== job.id).map(panelJob))) : null,
				stepList(job),
				h('div', { class: 'clo-actions' }, h('button', { disabled: state.saving, onclick: () => quoteAction('/office-job-finish', { jobId: job.id },
					(r) => (Object.values(r.steps).some((x) => x && x.ok === false) ? 'Some steps still need attention' : 'All steps done')) }, 'Retry steps that didn’t work'))]
					: h('p', { class: 'clo-hint' }, 'Won.'))
		} else {
			const next = state.data.jobNext && state.data.jobNext[d.companyId]
			const sales = !!(d.salesRep && next && next.salesPrefix)
			close = h('div', { class: 'clo-chat' }, h('h4', {}, 'Close out'),
				flag,
				next ? h('p', { class: 'clo-hint' }, `Won makes job ${sales ? next.salesPrefix + (d.salesRef || ' + the sales rep’s job number') : next.job}, moves the quote folder into Jobs, makes the crew folder and job chat, and moves the quoting hours.`) : null,
				h('div', { class: 'clo-actions' },
					h('button', { class: 'primary', disabled: state.saving, onclick: () => {
						let salesNumber = null
						if (sales) {
							salesNumber = window.prompt(`${d.number} is a sales rep’s quote. His job number (e.g. 1234 or 26-1234):`, d.salesRef || '')
							if (salesNumber === null || !salesNumber.trim()) return
						}
						// The customer's PO # is part of making the job (0.7.1); empty = no PO yet.
						const customerPo = window.prompt(`Mark ${d.number} won and make the job.\n\nCustomer PO # (leave empty if there’s no PO yet):`, d.customerPo || '')
						if (customerPo === null) return
						quoteAction('/office-quote-won', { jobId: d.id, salesNumber, customerPo }, (r) => 'Won: job ' + r.job.number + (r.job.customerPo ? '' : ' (no PO yet)'))
					} }, state.saving ? 'Working…' : 'Won'),
					d.status !== 'lost' ? h('button', { disabled: state.saving, onclick: () => quoteAction('/office-quote-lost', { jobId: d.id }, () => d.number + ' marked lost') }, 'Lost') : null))
		}
		return [fu, close]
	}

	function jobWonSection() {
		const d = state.draft
		const byHand = !d.quoteId && parseSteps(d).via === 'new job'
		if (d.kind !== 'job' || (!d.quoteId && !byHand)) return null
		const m = d.targetMargin !== null && d.targetMargin !== undefined ? (d.targetMargin * 100).toFixed(1) + ' %' : '—'
		return h('div', { class: 'clo-chat' }, h('h4', {}, byHand ? 'Added by hand' : ['From quote ', listed(quotesOf(d).map(panelQuote))]),
			h('p', {}, `Hour budget ${d.budgetHours ?? '—'} h · sold ${money(d.soldValue) || '—'} · target margin ${m}`),
			d.crewFolders ? h('p', { class: 'clo-hint' }, 'Crew folder: ', d.crewFolders.split('\n').map((p) => h('a', { class: 'clo-back', href: filesUrl(p), target: '_blank', rel: 'noopener' }, p + ' ↗ '))) : null,
			stepList(d),
			h('div', { class: 'clo-actions' }, h('button', { disabled: state.saving, onclick: () => quoteAction('/office-job-finish', { jobId: d.id }, () => 'Steps re-run') }, 'Retry steps that didn’t work')))
	}

	/** The follow-up role's panel: the quote's details read-only, then follow-up and close-out. */
	function followupPanel() {
		const d = state.draft
		const line = (label, v) => (v ? h('p', {}, h('strong', {}, label + ': '), v) : null)
		return h('aside', { class: 'clo-panel', 'aria-label': 'Quote ' + d.number },
			h('h3', {}, 'Quote ' + d.number),
			state.notes.length ? h('div', { class: 'clo-note', role: 'status' }, state.notes.map((n) => h('div', {}, n))) : null,
			line('Customer', d.customer), line('Job code', d.jobCode), line('Description', d.description), line('Quoted by', personName(d.estimatorId)),
			line('Due', fmtDay(d.dueDate)), line('Type of work', WORK_LABEL[d.workType]), line('Status', QUOTE_STATUS[d.status]),
			d.salesRep ? line('Sales rep’s quote', d.salesRef ? 'job number ' + d.salesRef : 'job number asked for at Won') : null,
			d.folderPath ? h('p', {}, h('a', { class: 'clo-back', href: filesUrl(d.folderPath), target: '_blank', rel: 'noopener' }, 'Quote folder ↗')) : null,
			wonSection(),
			state.errors.length ? h('div', { class: 'clo-err', role: 'alert' }, state.errors.map((e) => h('div', {}, e))) : null,
			h('div', { class: 'clo-actions' }, h('button', { onclick: closePanel }, 'Close')))
	}

	/** Two people on the list who are one person: this one's time, crew sheets and quotes move to the one kept. */
	function mergeSection() {
		const d = state.draft
		const others = state.data.people.filter((p) => p.id !== d.id)
		return h('div', { class: 'clo-field', style: 'border-top:1px solid var(--color-border);padding-top:10px;margin-top:10px' },
			h('label', { for: 'clo-merge' }, 'Same person as someone else on the list?'),
			h('select', { id: 'clo-merge', onchange: (e) => { state.mergeInto = e.target.value; render() } },
				[h('option', { value: '' }, 'Pick the person to keep…')].concat(others.map((p) =>
					h('option', { value: String(p.id), selected: String(state.mergeInto || '') === String(p.id) }, `${p.displayName} · ${companyName(p.companyId)}${p.uid ? ' · ' + p.uid : ''}`)))),
			h('span', { class: 'clo-hint' }, `Everything of “${d.displayName}” (time, crew sheets, quotes) moves to the person you pick, empty fields there are filled from this entry, and this entry is removed. Nothing else changes.`),
			h('div', { class: 'clo-actions' }, h('button', {
				disabled: state.saving || !state.mergeInto,
				onclick: async () => {
					const into = state.data.people.find((p) => String(p.id) === String(state.mergeInto))
					if (!into || !confirm(`Merge “${d.displayName}” into “${into.displayName}”? This entry is removed; its time and sheets move to ${into.displayName}.`)) return
					state.saving = true; state.errors = []; render()
					const r = await api('POST', '/office-people-merge', { fromId: d.id, intoId: into.id })
					state.saving = false
					if (!r.ok) { state.errors = (r.data && (r.data.errors || [r.data.message])) || ['That didn’t work.']; render(); return }
					state.data.people = state.data.people.filter((p) => p.id !== d.id).map((p) => (p.id === into.id ? r.data.person : p))
					state.mergeInto = ''
					state.editing = null
					const n = r.data.moved || {}
					state.flash = `Merged into ${into.displayName}: ${n['cl_entries.person_id'] || 0} time entries, ${n['cl_crew_days.foreman_id'] || 0} crew sheet lines moved`
					setTimeout(() => { state.flash = ''; render() }, 6000)
					render()
				},
			}, 'Merge into that person')))
	}

	// --- PTO (0.4.6): hours given per person and year; used = VAC hours ------------------
	const P = () => state.ptoTab
	const yearNow = () => new Date().getFullYear()
	const hrs = (n) => (n === null || n === undefined ? '' : fmtH(n))

	async function ptoLoad() {
		const r = await api('GET', '/office-pto?year=' + P().year)
		P().data = r.ok ? r.data : null
		P().err = r.ok ? '' : ((r.data && r.data.message) || 'Couldn’t load PTO.')
		render()
	}

	async function ptoOpen(row) {
		state.editing = 'pto'
		state.errors = []
		state.notes = []
		P().sel = { personId: row.personId, displayName: row.displayName, lastYearLeft: row.lastYearLeft, balance: null }
		P().add = { kind: row.hasLines ? 'adjust' : 'allowance', hours: '', note: '' }
		render()
		const r = await api('GET', `/office-pto-person?personId=${row.personId}&year=${P().year}`)
		if (r.ok) P().sel.balance = r.data
		render()
	}

	function viewPto() {
		const T = P()
		if (!T.data && !T.err) { ptoLoad(); return [h('p', {}, 'Loading…')] }
		if (T.err) return [h('div', { class: 'clo-err' }, T.err)]
		const rows = T.data.rows.filter((r) => !T.company || String(r.companyId) === T.company)
		const y = yearNow()
		return [
			h('div', { class: 'clo-toolbar' },
				h('select', { 'aria-label': 'Year', onchange: (e) => { if (!leavePanel()) { e.target.value = String(T.year); return } T.year = Number(e.target.value); T.data = null; state.editing = null; render() } },
					[y - 1, y, y + 1].map((v) => h('option', { value: String(v), selected: T.year === v }, String(v)))),
				h('select', { 'aria-label': 'Company', onchange: (e) => { T.company = e.target.value; render() } },
					h('option', { value: '' }, 'All companies'),
					state.data.companies.map((c) => h('option', { value: String(c.id), selected: T.company === String(c.id) }, c.code))),
				h('span', { class: 'clo-count' }, `${rows.length} people`)),
			h('p', { class: 'clo-hint' }, `PTO covers vacation and sick time. Enter each person’s hours for ${T.year} (usable from Jan 1); carryover only when they ask. Used = their VAC hours in ${T.year}, approved or not. Going over is allowed: the person is told what they have left. Unpaid time off (UNP) isn’t paid and isn’t taken from PTO.`),
			table([
				['Name', (r) => h('strong', {}, r.displayName)],
				['Company', (r) => companyName(r.companyId)],
				['Hours for the year', (r) => (r.hasLines ? hrs(r.allowance) : h('span', { class: 'clo-warn' }, 'not entered'))],
				['Carried over', (r) => (r.carryover ? hrs(r.carryover) : '')],
				['Adjusted', (r) => (r.adjust ? hrs(r.adjust) : '')],
				['Used', (r) => [hrs(r.used), r.used > r.usedApproved ? h('div', { class: 'clo-hint' }, r.usedApproved ? `${hrs(r.used - r.usedApproved)} not approved yet` : 'not approved yet') : null]],
				['Left', (r) => (r.hasLines ? (r.over ? h('span', { class: 'clo-warn' }, hrs(r.left)) : hrs(r.left)) : '')],
				['LWOP', (r) => (r.unpaid ? hrs(r.unpaid) : '')],
				['Time off asked for', (r) => r.ahead.join(', ')],
			], rows.map((r) => ({ ...r, id: r.personId })), leaving(ptoOpen), state.editing === 'pto' && T.sel ? T.sel.personId : null),
		]
	}

	function ptoPanel() {
		const T = P()
		const S = T.sel
		const b = S.balance
		const A = T.add
		const addLine = async (kind, hours, note) => {
			state.saving = true; state.errors = []; render()
			const r = await api('POST', '/office-pto-line', { personId: S.personId, year: T.year, kind, hours: String(hours), note })
			state.saving = false
			if (!r.ok) { state.errors = (r.data && (r.data.errors || [r.data.message])) || ['That didn’t work.']; render(); return }
			S.balance = r.data.balance
			T.add = { kind: 'adjust', hours: '', note: '' }
			state.flash = 'Added'
			setTimeout(() => { state.flash = ''; render() }, 2000)
			await ptoLoad()
		}
		return h('aside', { class: 'clo-panel', 'aria-label': 'PTO for ' + S.displayName },
			h('h3', {}, `PTO ${T.year} · ${S.displayName}`),
			!b ? h('p', {}, 'Loading…') : [
				h('div', { class: 'clo-totals', style: 'margin-bottom:8px' },
					[['Given', b.given], ['Used', b.used], [b.over ? 'Over by' : 'Left', Math.abs(b.left)], ['LWOP', b.unpaid]].map(([l, v]) =>
						h('span', { class: l === 'Over by' ? 'ot' : '' }, h('small', {}, l), ' ', h('strong', {}, fmtH(v))))),
				b.lines.length === 0 ? h('p', { class: 'clo-hint' }, 'No hours entered for this year yet.') : null,
				b.lines.length ? h('table', { class: 'clo-table clo-entries' },
					h('thead', {}, h('tr', {}, ['What', 'Hours', ''].map((c) => h('th', {}, c)))),
					h('tbody', {}, b.lines.map((l) => h('tr', {},
						h('td', {}, l.kindLabel, l.note ? h('div', {}, l.note) : null,
							h('div', { class: 'clo-hint' }, (l.createdBy || '') + (l.createdAt ? ' · ' + new Date(l.createdAt * 1000).toLocaleDateString() : ''))),
						h('td', {}, fmtH(l.hours)),
						h('td', {}, h('button', {
							'aria-label': 'Take this line back',
							onclick: async () => {
								if (!confirm(`Take back “${l.kindLabel} ${fmtH(l.hours)} h”? It’s kept in the log.`)) return
								const r = await api('POST', '/office-pto-remove', { id: l.id })
								if (r.ok) { S.balance = r.data.balance; await ptoLoad() } else { state.errors = (r.data && r.data.errors) || ['That didn’t work.']; render() }
							},
						}, '✕')))))) : null,
				S.lastYearLeft > 0 && !b.lines.some((l) => l.kind === 'carryover') ? h('div', { class: 'clo-note' },
					`${fmtH(S.lastYearLeft)} h were left from ${T.year - 1}. Carry them over only if ${S.displayName} asked. `,
					h('button', { disabled: state.saving, onclick: () => addLine('carryover', S.lastYearLeft, `Left from ${T.year - 1}, asked by the person`) }, `Carry over ${fmtH(S.lastYearLeft)} h`)) : null,
				h('h4', {}, 'Add hours'),
				h('div', { class: 'clo-field' }, h('label', { for: 'clo-pto-kind' }, 'What'),
					h('select', { id: 'clo-pto-kind', onchange: (e) => { A.kind = e.target.value; render() } },
						[['allowance', `Hours for ${T.year}`], ['carryover', `Carried over from ${T.year - 1}`], ['adjust', 'Adjustment (may be negative)']].map(([v, l]) => h('option', { value: v, selected: A.kind === v }, l)))),
				h('div', { class: 'clo-field' }, h('label', { for: 'clo-pto-hours' }, 'Hours'),
					h('input', { id: 'clo-pto-hours', inputmode: 'decimal', value: A.hours, oninput: (e) => { A.hours = e.target.value } }),
					h('span', { class: 'clo-hint' }, 'e.g. 80 for two 40-hour weeks. Quarter hours.')),
				h('div', { class: 'clo-field' }, h('label', { for: 'clo-pto-note' }, 'Note'),
					h('input', { id: 'clo-pto-note', 'data-spell': 'on', value: A.note, oninput: (e) => { A.note = e.target.value } })),
			],
			state.errors.length ? h('div', { class: 'clo-err', role: 'alert' }, state.errors.map((e) => h('div', {}, e))) : null,
			h('div', { class: 'clo-actions' },
				h('button', { class: 'primary', disabled: state.saving || !b, onclick: () => addLine(A.kind, A.hours, A.note) }, state.saving ? 'Saving…' : 'Add'),
				h('button', { onclick: closePanel }, 'Close')))
	}

	// --- Pay rates (0.4.6): only people ticked "Sees pay rates" ---------------------------
	const R = () => state.ratesTab
	const usd = (v, d = 2) => (v === null || v === undefined ? '' : '$' + Number(v).toLocaleString(undefined, { minimumFractionDigits: d, maximumFractionDigits: d }))
	const rateText = (x) => (x ? (x.payType === 'salary' ? usd(x.amount, 0) + ' / year' : usd(x.amount) + ' / h') : '')

	async function ratesLoad() {
		const r = await api('GET', '/office-rates')
		R().data = r.ok ? r.data : null
		R().err = r.ok ? '' : ((r.data && r.data.message) || 'Couldn’t load pay rates.')
		render()
	}

	async function ratesAccess(personId, on) {
		const r = await api('POST', '/office-rates-access', { personId, on })
		if (!r.ok) { R().err = ((r.data && r.data.errors) || ['That didn’t work.']).join(' '); render(); return }
		R().err = ''
		state.data.seesRates = state.data.seesRates || (on && R().data && R().data.myPersonId === personId)
		await ratesLoad()
	}

	function rateOpen(row) {
		state.editing = 'rate'
		state.errors = []
		R().sel = row
		const cur = row.current
		R().draft = { personId: row.personId, effectiveFrom: today(), payType: (cur && cur.payType) || row.payType || 'hourly', amount: '', benefitPerHour: cur && cur.benefitPerHour !== null ? String(cur.benefitPerHour) : '', note: '' }
		render()
	}

	// --- Labor cost (0.4.9): each worker's cost per hour and the company set-up behind it -----------
	// Only people who see pay rates. Views: Workers · Workers’ comp · Insurance plans · Taxes and company costs.
	const LC = () => state.labor || (state.labor = { view: 'workers', data: null, err: '', msg: '', date: '', companyId: '', co: null, person: null, sel: null, d: {} })
	const bhrs = (v) => (v === null || v === undefined || v === '' ? '' : Number(v).toLocaleString(undefined, { maximumFractionDigits: 2 }) + ' h')
	const benAmount = (l) => (l.method === 'pct' ? Number(l.amount) + '%' : usd(l.amount) + (l.method === 'month' ? ' / month' : l.method === 'year' ? ' / year' : ' / hour worked'))
	const errText = (r, dflt) => ((r.data && (r.data.errors || [r.data.message]).filter(Boolean).join(' ')) || dflt || 'That didn’t work.')

	function benLineForm(draft, kinds, methods, onSave, onCancel) {
		const f = (k, label, type = 'text', extra = {}) => h('div', { class: 'clo-field' }, h('label', { for: 'clo-ben-' + k }, label),
			h('input', Object.assign({ id: 'clo-ben-' + k, type, value: draft[k] ?? '', oninput: (e) => { draft[k] = e.target.value } }, extra)))
		return h('div', { class: 'clo-chat' },
			h('h4', {}, draft.id ? 'Change this line' : 'Add a line'),
			Object.keys(kinds).length > 1 ? h('div', { class: 'clo-field' }, h('label', { for: 'clo-ben-kind' }, 'What'),
				h('select', { id: 'clo-ben-kind', onchange: (e) => { draft.kind = e.target.value; if (!draft.nameTyped) draft.name = kinds[draft.kind] || ''; if (draft.kind === 'health' && draft.method === 'pct') draft.method = 'month'; render() } },
					Object.entries(kinds).map(([k, l]) => h('option', { value: k, selected: draft.kind === k }, l)))) : null,
			h('div', { class: 'clo-field' }, h('label', { for: 'clo-ben-name' }, 'Name'),
				h('input', { id: 'clo-ben-name', value: draft.name || '', oninput: (e) => { draft.name = e.target.value; draft.nameTyped = true } }),
				h('span', { class: 'clo-hint' }, 'A line with the same name replaces this one from its start date.')),
			h('div', { class: 'clo-field' }, h('label', { for: 'clo-ben-method' }, 'Entered as'),
				h('select', { id: 'clo-ben-method', onchange: (e) => { draft.method = e.target.value; render() } },
					Object.entries(methods).filter(([k]) => !(draft.kind === 'health' && k === 'pct')).map(([k, l]) => h('option', { value: k, selected: draft.method === k }, l)))),
			f('amount', draft.method === 'pct' ? 'Percent of wages' : 'Amount ($)', 'text', { inputmode: 'decimal', placeholder: draft.method === 'pct' ? 'e.g. 4' : 'e.g. 612.50' }),
			f('effectiveFrom', 'Starts', 'date'),
			f('note', 'Note'),
			h('div', { class: 'clo-actions' },
				h('button', { class: 'primary', disabled: state.saving, onclick: onSave }, state.saving ? 'Saving…' : 'Save'),
				h('button', { onclick: onCancel }, 'Cancel')))
	}

	async function lcLoad() {
		const T = LC()
		const r = await api('GET', '/office-labor' + (T.date ? '?date=' + T.date : ''))
		T.data = r.ok ? r.data : null
		T.err = r.ok ? '' : errText(r, 'Couldn’t load labor costs.')
		if (T.data && !T.companyId && T.data.companies.length) T.companyId = String(T.data.companies[0].id)
		render()
	}
	async function lcLoadPerson() {
		const T = LC()
		if (!T.sel) return
		const r = await api('GET', `/office-labor-person?personId=${T.sel}` + (T.date ? '&date=' + T.date : ''))
		T.person = r.ok ? r.data : null
		T.perr = r.ok ? '' : errText(r)
		render()
	}
	async function lcLoadCompany() {
		const T = LC()
		if (!T.companyId) { T.co = null; render(); return }
		const r = await api('GET', `/office-labor-company?companyId=${T.companyId}` + (T.date ? '&date=' + T.date : ''))
		T.co = r.ok ? r.data : null
		T.err = r.ok ? '' : errText(r)
		render()
	}
	async function lcRefresh() {
		const T = LC()
		await lcLoad()
		if (T.view !== 'workers') await lcLoadCompany()
		if (state.editing === 'labor') await lcLoadPerson()
	}
	// Save or remove one set-up line, then reload what shows it.
	async function lcSave(what, data, after) {
		state.saving = true; render()
		const r = await api('POST', '/office-labor-save', { what, data })
		state.saving = false
		if (!r.ok) { LC().err = errText(r); render(); return false }
		LC().err = ''
		if (after) after()
		await lcRefresh()
		return true
	}
	async function lcRemove(what, id, ask) {
		if (!confirm(ask)) return
		const r = await api('POST', '/office-labor-remove', { what, id })
		if (!r.ok) { LC().err = errText(r); render(); return }
		await lcRefresh()
	}
	function lcOpen(personId) {
		const T = LC()
		state.tab = 'labor'
		T.view = 'workers'
		state.editing = 'labor'
		T.sel = personId
		T.person = null
		T.d = {}
		if (!T.data) lcLoad()
		lcLoadPerson()
		render()
	}
	const lcInput = (obj, k, label, opts = {}) => h('label', { class: 'clo-mini' }, label,
		h('input', Object.assign({ value: obj[k] ?? '', oninput: (e) => { obj[k] = e.target.value } }, opts)))
	const lcCompanyPicker = () => {
		const T = LC()
		return h('select', { 'aria-label': 'Company', onchange: (e) => { T.companyId = e.target.value; T.d = {}; lcLoadCompany() } },
			(T.data ? T.data.companies : []).map((c) => h('option', { value: String(c.id), selected: T.companyId === String(c.id) }, `${c.code} · ${c.name}` + (c.state ? ` (${c.state})` : ''))))
	}

	function viewLabor() {
		const T = LC()
		if (!T.data && !T.err) { lcLoad(); return [h('p', {}, 'Loading…')] }
		const views = [['workers', 'Workers'], ['comp', 'Workers’ comp'], ['plans', 'Insurance plans'], ['taxes', 'Taxes and company costs']]
		const go = (k) => { if (state.editing === 'labor' && !leavePanel()) return; T.view = k; T.d = {}; T.err = ''; if (k !== 'workers' && state.editing === 'labor') state.editing = null; if (k !== 'workers') lcLoadCompany(); render() }
		const body = T.view === 'workers' ? lcWorkers() : !T.co ? [h('p', {}, 'Loading…')] : T.view === 'comp' ? lcComp() : T.view === 'plans' ? lcPlans() : lcTaxes()
		return [
			h('div', { class: 'clo-toolbar' },
				h('div', { class: 'clo-toolbar', role: 'tablist', 'aria-label': 'Labor cost views', style: 'margin:0' }, views.map(([k, l]) =>
					h('button', { class: T.view === k ? 'primary' : '', role: 'tab', 'aria-selected': T.view === k ? 'true' : 'false', onclick: () => go(k) }, l))),
				T.view !== 'workers' ? lcCompanyPicker() : null,
				h('label', { class: 'clo-hint', style: 'margin-left:auto;display:flex;gap:6px;align-items:center' }, 'As of',
					h('input', { type: 'date', value: T.date || today(), style: 'margin:0', onchange: (e) => { T.date = e.target.value === today() ? '' : e.target.value; lcRefresh() } }))),
			T.err ? h('div', { class: 'clo-err', role: 'alert' }, T.err) : null,
			body,
		]
	}

	function lcWorkers() {
		const T = LC()
		const d = T.data
		if (!d) return []
		const ph = (v) => (v === null || v === undefined ? '' : usd(v))
		const open = state.editing === 'labor'
		const cols = [
			['Name', (r) => h('strong', {}, r.name)],
			['Co.', (r) => r.company],
			['Pay / h', (r) => (r.hasPay ? ph(r.payPerHour) : h('span', { class: 'clo-warn' }, 'no pay rate'))],
			['Comp class', (r) => [r.compShop, r.compField].filter(Boolean).join(' / ') || h('span', { class: 'clo-warn' }, 'none')],
			['Insurance', (r) => (r.plans.length ? r.plans.map((x) => h('div', {}, x)) : h('span', { class: 'clo-hint' }, 'none'))],
			['Fringe / h', (r) => (r.hasPay ? ph(r.fringePerHour) : '')],
			['Taxes / h', (r) => (r.hasPay ? ph(r.taxPerHour) : '')],
			['Comp / h', (r) => (r.hasPay ? ph(r.compPerHour) : '')],
			['Other / h', (r) => (r.hasPay ? ph(r.costPerHour) : '')],
			['Job cost / h', (r) => (r.hasPay ? [h('strong', {}, ph(r.jobCostPerHour)), r.burdenPct !== null ? h('div', { class: 'clo-hint' }, `+${r.burdenPct}% on pay`) : null] : '')],
			['', (r) => (r.notes ? h('span', { class: 'clo-flag', title: 'Things to set up' }, `${r.notes} to check`) : '')],
		]
		// With a worker open beside the list, keep the list to what fits.
		const shown = open ? cols.filter(([l]) => ['Name', 'Co.', 'Pay / h', 'Job cost / h'].includes(l)) : cols
		return [
			open ? null : h('p', { class: 'clo-hint' }, 'What each worker costs the company a year and per hour worked: pay, benefits (fringe), payroll taxes, workers’ comp and other company costs. Click a worker to see the breakdown and set their comp classes and insurance.'),
			table(shown, d.people.map((r) => ({ ...r, id: r.personId })), leaving((r) => lcOpen(r.personId)), open ? T.sel : null),
		]
	}

	function laborPanel() {
		const T = LC()
		const P = T.person
		if (!P) return h('aside', { class: 'clo-panel wide' }, T.perr ? h('div', { class: 'clo-err' }, T.perr) : h('p', {}, 'Loading…'))
		const c = P.calc
		const D = T.d
		const groups = [['fringe', 'Benefits (fringe)'], ['paid_time', 'Paid time off (fringe; already in wages)'], ['tax', 'Payroll taxes'], ['comp', 'Workers’ comp'], ['cost', 'Other company costs']]
		const row = (label, hr, yr, strong, hint) => h('tr', {}, h('td', {}, strong ? h('strong', {}, label) : label, hint ? h('div', { class: 'clo-hint' }, hint) : null),
			h('td', { class: 'num' }, strong ? h('strong', {}, usd(hr)) : usd(hr)), h('td', { class: 'num clo-hint' }, usd(yr, 0)))
		const pid = P.person.id
		const settings = D.settings || (D.settings = { compShop: P.person.compShop || '', compField: P.person.compField || '', siteShare: P.person.siteShare ?? '', expectedHours: P.person.expectedHours ?? '' })
		const classOpts = (cur) => [h('option', { value: '' }, '—')].concat(P.classes.map((x) => h('option', { value: x.code, selected: cur === x.code }, x.code + (x.description ? ' · ' + x.description : ''))))
			.concat(cur && !P.classes.some((x) => x.code === cur) ? [h('option', { value: cur, selected: true }, cur + ' (no rate)')] : [])
		const enr = D.enr
		const plans = P.plans.filter((p) => p.active)
		return h('aside', { class: 'clo-panel wide', 'aria-label': 'Labor cost for ' + P.person.name },
			h('h3', {}, 'Labor cost · ' + P.person.name),
			c.notes.length ? h('div', { class: 'clo-note', role: 'status' }, c.notes.map((n) => h('div', {}, n))) : null,
			h('table', { class: 'clo-table clo-entries clo-cost' },
				h('thead', {}, h('tr', {}, [['', ''], ['Per hour', 'num'], ['Per year', 'num']].map(([x, c]) => h('th', { class: c }, x)))),
				h('tbody', {},
					row('Wages', c.wagesAnnual / c.workedHours, c.wagesAnnual, false, `${usd(c.payPerHour)} × ${bhrs(c.paidHours)} paid, PTO and holidays included`),
					groups.map(([g, label]) => {
						const its = c.items.filter((i) => i.group === g)
						return its.length ? [h('tr', { class: 'clo-group' }, h('td', { colspan: 3 }, label)),
							its.map((i) => row(i.label, i.perHour, i.annual, false, i.group === 'tax' ? `${i.rate}%` + (i.base ? ` of the first ${usd(i.base, 0)}` : ' of all wages') : i.group === 'comp' ? `${usd(i.rate)} per $100 of wages` : ''))] : null
					}),
					h('tr', { class: 'clo-total' }, h('td', {}, h('strong', {}, 'Fringe credit'), h('div', { class: 'clo-hint' }, 'counts toward fringe on wage-rate jobs')), h('td', { class: 'num' }, h('strong', {}, usd(c.fringePerHour))), h('td', { class: 'num clo-hint' }, usd(c.fringeAnnual, 0))),
					h('tr', { class: 'clo-total' }, h('td', {}, h('strong', {}, 'Job cost'), h('div', { class: 'clo-hint' }, 'wages + benefits + taxes + comp + other' + (c.burdenPct !== null ? ` (+${c.burdenPct}% on pay)` : ''))), h('td', { class: 'num' }, h('strong', {}, usd(c.jobCostPerHour))), h('td', { class: 'num clo-hint' }, usd(c.loadedAnnual, 0))))),
			h('p', { class: 'clo-hint' }, `Per hour = per year ÷ ${bhrs(c.workedHours)} worked` + (c.workedTyped ? ' (typed for this person)' : ` (${bhrs(c.paidHours)} paid − ${bhrs(c.ptoHours)} PTO − ${bhrs(c.holidayHours)} holidays)`) + '. Taxes and comp never count as fringe.'),
			c.countedFrom ? h('p', { class: c.short ? 'clo-warn' : 'clo-hint' },
				`Worked since ${fmtDay(c.countedFrom)}: ${bhrs(c.hoursSoFar)}` + (c.onTrack !== null ? `, on track for ${bhrs(c.onTrack)} this year.` : ' (fewer than 60 days of hours in CrewLedger, too early to project).'),
				c.short ? ` That’s fewer than planned, so the fringe credit should be about ${usd(c.fringeAtTrack)} an hour; lower the expected hours or pay the difference in cash on wage-rate jobs.` : '') : null,

			h('div', { class: 'clo-chat' },
				h('h4', {}, 'Workers’ comp and hours'),
				h('div', { class: 'clo-minirow' },
					h('label', { class: 'clo-mini' }, 'Shop class', h('select', { onchange: (e) => { settings.compShop = e.target.value } }, classOpts(settings.compShop))),
					h('label', { class: 'clo-mini' }, 'Field class', h('select', { onchange: (e) => { settings.compField = e.target.value } }, classOpts(settings.compField))),
					lcInput(settings, 'siteShare', '% of hours on site', { inputmode: 'decimal', placeholder: c.siteShare !== null ? String(c.siteShare) : '' }),
					lcInput(settings, 'expectedHours', 'Hours worked a year', { inputmode: 'decimal', placeholder: String(c.workedHours) })),
				h('p', { class: 'clo-hint' }, P.classes.length ? 'Wages are split between the two classes by the share of hours on site. Leave the % empty to use this person’s shop and site hours over the last 12 months' + (c.siteFrom === 'hours' ? ` (now ${c.siteShare}%)` : '') + '. Leave hours empty to work them out.' : 'No comp classes set up for this company yet: Workers’ comp view.'),
				h('button', {
					onclick: async () => {
						const r = await api('POST', '/office-labor-person-settings', { personId: pid, ...settings })
						if (!r.ok) { T.perr = errText(r); render(); return }
						T.perr = ''; D.settings = null
						await lcRefresh()
					},
				}, 'Save')),

			h('div', { class: 'clo-chat' },
				h('h4', {}, 'Insurance'),
				P.enrollments.length ? h('table', { class: 'clo-table clo-entries' },
					h('thead', {}, h('tr', {}, ['From', 'Plan', 'Tier', 'Own premium', ''].map((x) => h('th', {}, x)))),
					h('tbody', {}, P.enrollments.map((e) => h('tr', {},
						h('td', {}, fmtDay(e.effectiveFrom)), h('td', {}, e.planName || e.kindLabel), h('td', {}, e.tierLabel),
						h('td', {}, e.premium !== null && e.premium !== undefined && e.premium !== '' ? usd(e.premium) + ' / month' : h('span', { class: 'clo-hint' }, 'tier’s')),
						h('td', {}, h('button', { 'aria-label': 'Remove', onclick: () => lcRemove('enrollment', e.id, 'Remove this line? It’s kept in the log. To show a change, add a new line from its date instead.') }, '✕')))))) : h('p', { class: 'clo-hint' }, 'Not on any plan in CrewLedger.'),
				enr ? h('div', { class: 'clo-minirow' },
					h('label', { class: 'clo-mini' }, 'Plan', h('select', { onchange: (e) => { enr.plan = e.target.value; render() } },
						[h('option', { value: '' }, 'Pick…')].concat(plans.map((p) => h('option', { value: String(p.id), selected: enr.plan === String(p.id) }, p.name)))
							.concat(Object.entries(P.planKinds).map(([k, l]) => h('option', { value: 'waived:' + k, selected: enr.plan === 'waived:' + k }, `No ${l.toLowerCase()} plan (waived)`))))),
					!String(enr.plan).startsWith('waived:') ? h('label', { class: 'clo-mini' }, 'Tier', h('select', { onchange: (e) => { enr.tier = e.target.value } },
						Object.entries(P.tiers).map(([k, l]) => h('option', { value: k, selected: enr.tier === k }, l)))) : null,
					!String(enr.plan).startsWith('waived:') ? lcInput(enr, 'premium', 'This person’s premium ($ / month)', { inputmode: 'decimal', placeholder: 'tier’s premium' }) : null,
					lcInput(enr, 'effectiveFrom', 'From', { type: 'date' }),
					h('button', {
						class: 'primary', disabled: state.saving,
						onclick: () => {
							const w = String(enr.plan).startsWith('waived:')
							lcSave('enrollment', w ? { personId: pid, tier: 'waived', kind: enr.plan.slice(7), effectiveFrom: enr.effectiveFrom } : { personId: pid, planId: Number(enr.plan), tier: enr.tier, premium: enr.premium || '', effectiveFrom: enr.effectiveFrom }, () => { D.enr = null })
						},
					}, 'Save'),
					h('button', { onclick: () => { D.enr = null; render() } }, 'Cancel'))
					: h('button', { onclick: () => { D.enr = { plan: plans[0] ? String(plans[0].id) : '', tier: 'single', premium: '', effectiveFrom: today() }; render() } }, '+ Put on a plan / change tier or premium'),
				h('p', { class: 'clo-hint' }, 'If the carrier prices each person (e.g. by age), type this person’s monthly premium from the bill; the plan’s split (company % or the employee’s set amount for the tier) is applied to it. At renewal, add a new line from its date.'),
				!plans.length ? h('p', { class: 'clo-hint' }, 'No plans set up for this company yet: Insurance plans view.') : null),

			h('div', { class: 'clo-chat' },
				h('h4', {}, 'Other benefits'),
				h('p', { class: 'clo-hint' }, 'What the company pays for this person besides plan premiums: 401(k) match, life or disability, other bona fide benefits. A line with the same name from a later date replaces it; 0 = stopped.'),
				P.lines.length ? h('table', { class: 'clo-table clo-entries' },
					h('thead', {}, h('tr', {}, ['From', 'What', 'Company pays', ''].map((x) => h('th', {}, x)))),
					h('tbody', {}, P.lines.map((l) => h('tr', {},
						h('td', {}, fmtDay(l.effectiveFrom)),
						h('td', {}, l.name, l.note ? h('div', { class: 'clo-hint' }, l.note) : null),
						h('td', {}, Number(l.amount) === 0 ? 'stopped' : benAmount(l)),
						h('td', { style: 'white-space:nowrap' },
							h('button', { 'aria-label': 'Change ' + l.name, onclick: () => { D.ben = { id: l.id, kind: l.kind, name: l.name, method: l.method, amount: String(l.amount), effectiveFrom: l.effectiveFrom, note: l.note || '', nameTyped: true }; render() } }, '✎'),
							h('button', { 'aria-label': 'Remove ' + l.name, onclick: async () => { if (!confirm('Remove this line? It’s kept in the log. To stop a benefit from a date, add it again with 0 instead.')) return; await api('POST', '/office-benefit-remove', { id: l.id }); await lcRefresh() } }, '✕')))))) : null,
				D.ben ? benLineForm(D.ben, P.kinds, P.methods, async () => {
					state.saving = true; render()
					const r = await api('POST', '/office-benefit', { data: D.ben })
					state.saving = false
					if (!r.ok) { T.perr = errText(r); render(); return }
					D.ben = null; T.perr = ''
					await lcRefresh()
				}, () => { D.ben = null; render() }) : h('button', { onclick: () => { D.ben = { scope: 'person', personId: pid, kind: 'retirement', name: P.kinds.retirement, method: 'pct', amount: '', effectiveFrom: today(), note: '' }; render() } }, '+ Add a benefit')),
			T.perr ? h('div', { class: 'clo-err', role: 'alert' }, T.perr) : null,
			h('div', { class: 'clo-actions' },
				h('button', { onclick: leaving(() => { R().data = null; state.tab = 'rates'; state.editing = null; render() }) }, 'Pay rates'),
				h('button', { onclick: leaving(() => { state.editing = null; T.sel = null; render() }) }, 'Close')))
	}

	function lcComp() {
		const T = LC()
		const co = T.co
		const D = T.d
		const f = D.cls
		return [
			h('p', { class: 'clo-hint' }, `Your workers’ comp policy’s class codes for ${co.company.code} and their rates in dollars per $100 of payroll. Each worker gets a shop class and a field class (Workers view). When the policy renews, add the class again from the new date with the new rate; the old rate stays in the history.`),
			h('table', { class: 'clo-table clo-entries' },
				h('thead', {}, h('tr', {}, ['Class', 'Description', 'Rate per $100', 'From', ''].map((x) => h('th', {}, x)))),
				h('tbody', {}, co.classes.length ? co.classes.map((x) => h('tr', { class: x.current ? '' : 'clo-old' },
					h('td', {}, h('strong', {}, x.code)), h('td', {}, x.description || '', x.note ? h('div', { class: 'clo-hint' }, x.note) : null),
					h('td', { class: 'num' }, usd(x.rate, 2), x.current ? '' : h('div', { class: 'clo-hint' }, 'not in force on this date')), h('td', {}, fmtDay(x.effectiveFrom)),
					h('td', { style: 'white-space:nowrap' },
						h('button', { 'aria-label': 'Change ' + x.code, onclick: () => { D.cls = { id: x.id, code: x.code, description: x.description || '', rate: String(x.rate), effectiveFrom: x.effectiveFrom, note: x.note || '' }; render() } }, '✎'),
						h('button', { 'aria-label': 'Remove ' + x.code, onclick: () => lcRemove('class', x.id, `Remove ${x.code} from ${fmtDay(x.effectiveFrom)}? It’s kept in the log.`) }, '✕'))))
					: h('tr', {}, h('td', { colspan: 5, class: 'clo-empty' }, 'No classes yet. Add them from your comp policy’s declarations page.')))),
			f ? h('div', { class: 'clo-minirow' },
				lcInput(f, 'code', 'Class code', { placeholder: 'e.g. 5040' }),
				lcInput(f, 'description', 'Description', { placeholder: 'e.g. Iron or steel erection', style: 'width:220px' }),
				lcInput(f, 'rate', 'Rate per $100', { inputmode: 'decimal', placeholder: 'e.g. 8.42' }),
				lcInput(f, 'effectiveFrom', 'From', { type: 'date' }),
				h('button', { class: 'primary', disabled: state.saving, onclick: () => lcSave('class', { ...f, companyId: Number(T.companyId) }, () => { D.cls = null }) }, f.id ? 'Save change' : 'Add'),
				h('button', { onclick: () => { D.cls = null; render() } }, 'Cancel'))
				: h('button', { onclick: () => { D.cls = { code: '', description: '', rate: '', effectiveFrom: today() }; render() } }, '+ Add a class or new rate'),
		]
	}

	function lcPlans() {
		const T = LC()
		const co = T.co
		const D = T.d
		const pf = D.plan
		return [
			h('p', { class: 'clo-hint' }, `${co.company.code}’s health, dental and vision plans. For each tier enter the total monthly premium and how it’s split: either the company pays a % (e.g. 50/50), or the employee pays a set amount a month and the company pays the rest. Put each worker on a plan and tier in the Workers view. When premiums change, add the tier again from the new date.`),
			co.plans.length ? co.plans.map((p) => {
				const rf = D.rate && D.rate.planId === p.id ? D.rate : null
				const pct = p.split === 'pct'
				return h('div', { class: 'clo-card' + (p.active ? '' : ' clo-old') },
					h('div', { class: 'clo-card-head' }, h('h3', {}, p.name), h('span', { class: 'clo-st' }, p.kindLabel), h('span', { class: 'clo-hint' }, p.splitLabel + ` · ${p.enrolled} on it` + (p.active ? '' : ' · not active')),
						h('div', { class: 'clo-btns', style: 'margin-left:auto' },
							h('button', { onclick: () => { D.plan = { id: p.id, kind: p.kind, name: p.name, split: p.split, active: p.active, note: p.note || '' }; render() } }, 'Edit plan'),
							p.enrolled === 0 ? h('button', { onclick: () => lcRemove('plan', p.id, `Remove the plan “${p.name}” and its premiums? It’s kept in the log.`) }, 'Remove') : null)),
					h('table', { class: 'clo-table clo-entries' },
						h('thead', {}, h('tr', {}, ['Tier', 'Premium / month', 'Company pays', 'Employee pays', 'From', ''].map((x) => h('th', {}, x)))),
						h('tbody', {}, p.now.length ? p.now.map((r) => h('tr', {},
							h('td', {}, co.tiers[r.tier]), h('td', { class: 'num' }, usd(r.premium)),
							h('td', { class: 'num' }, h('strong', {}, usd(r.company)), pct ? h('div', { class: 'clo-hint' }, Number(r.value) + '%') : null),
							h('td', { class: 'num' }, usd(Number(r.premium) - r.company)), h('td', {}, fmtDay(r.effectiveFrom)),
							h('td', { style: 'white-space:nowrap' },
								h('button', { 'aria-label': 'Change', onclick: () => { D.rate = { id: r.id, planId: p.id, tier: r.tier, premium: String(r.premium), value: String(r.value), effectiveFrom: r.effectiveFrom }; render() } }, '✎'),
								h('button', { 'aria-label': 'Remove', onclick: () => lcRemove('rate', r.id, 'Remove this premium line? It’s kept in the log.') }, '✕'))))
							: h('tr', {}, h('td', { colspan: 6, class: 'clo-empty' }, 'No premiums entered yet.')))),
					p.history.length > p.now.length ? h('details', {}, h('summary', { class: 'clo-hint' }, 'Earlier and later premiums'),
						h('ul', { class: 'clo-hint' }, p.history.map((r) => h('li', {}, `${fmtDay(r.effectiveFrom)} · ${co.tiers[r.tier]} · ${usd(r.premium)} a month, ` + (pct ? `company ${Number(r.value)}%` : `employee pays ${usd(r.value)}`))))) : null,
					rf ? h('div', { class: 'clo-minirow' },
						h('label', { class: 'clo-mini' }, 'Tier', h('select', { onchange: (e) => { rf.tier = e.target.value } }, Object.entries(co.tiers).map(([k, l]) => h('option', { value: k, selected: rf.tier === k }, l)))),
						lcInput(rf, 'premium', 'Premium / month', { inputmode: 'decimal', placeholder: 'e.g. 1450' }),
						lcInput(rf, 'value', pct ? 'Company pays %' : 'Employee pays $ / month', { inputmode: 'decimal', placeholder: pct ? 'e.g. 50' : 'e.g. 250' }),
						lcInput(rf, 'effectiveFrom', 'From', { type: 'date' }),
						h('button', { class: 'primary', disabled: state.saving, onclick: () => lcSave('rate', rf, () => { D.rate = null }) }, rf.id ? 'Save change' : 'Add'),
						h('button', { onclick: () => { D.rate = null; render() } }, 'Cancel'))
						: h('button', { onclick: () => { D.rate = { planId: p.id, tier: 'single', premium: '', value: '', effectiveFrom: today() }; render() } }, '+ Add a tier or new premium'))
			}) : h('p', { class: 'clo-empty' }, 'No plans yet.'),
			pf ? h('div', { class: 'clo-card' },
				h('h4', {}, pf.id ? 'Edit plan' : 'New plan'),
				h('div', { class: 'clo-minirow' },
					lcInput(pf, 'name', 'Name', { placeholder: 'e.g. Gold PPO', style: 'width:220px' }),
					h('label', { class: 'clo-mini' }, 'Kind', h('select', { onchange: (e) => { pf.kind = e.target.value } }, Object.entries(co.planKinds).map(([k, l]) => h('option', { value: k, selected: pf.kind === k }, l)))),
					h('label', { class: 'clo-mini' }, 'Premium split', h('select', { onchange: (e) => { pf.split = e.target.value } }, Object.entries(co.splits).map(([k, l]) => h('option', { value: k, selected: pf.split === k }, l)))),
					pf.id ? h('label', { class: 'clo-check' }, h('input', { type: 'checkbox', checked: pf.active, onchange: (e) => { pf.active = e.target.checked } }), 'Active') : null),
				h('div', { class: 'clo-actions' },
					h('button', { class: 'primary', disabled: state.saving, onclick: () => lcSave('plan', { ...pf, companyId: Number(T.companyId) }, () => { D.plan = null }) }, 'Save plan'),
					h('button', { onclick: () => { D.plan = null; render() } }, 'Cancel')))
				: h('button', { onclick: () => { D.plan = { name: '', kind: 'health', split: 'pct', active: true }; render() } }, '+ Add a plan'),
		]
	}

	function lcTaxes() {
		const T = LC()
		const co = T.co
		const D = T.d
		const t = co.taxes
		const tf = D.tax
		const hrs = D.hrs || (D.hrs = { holidayHours: co.company.holidayHours ?? '', paidHours: co.company.paidHours ?? '' })
		const legacy = co.costLines.filter((l) => l.kind !== 'cost')
		const costs = co.costLines.filter((l) => l.kind === 'cost')
		const saveCost = async () => {
			state.saving = true; render()
			const r = await api('POST', '/office-benefit', { data: D.cost })
			state.saving = false
			if (!r.ok) { T.err = errText(r); render(); return }
			D.cost = null; T.err = ''
			await lcRefresh()
		}
		return [
			h('h3', {}, `Payroll taxes ${t.year}`),
			h('p', { class: 'clo-hint' }, 'Worked out on each worker’s yearly wages, up to each tax’s wage base. Federal figures are built in; enter your state unemployment rate each year from the state’s rate notice.'),
			t.notes.length ? h('div', { class: 'clo-note' }, t.notes.map((n) => h('div', {}, n))) : null,
			h('table', { class: 'clo-table clo-entries' },
				h('thead', {}, h('tr', {}, ['Tax', 'Employer rate', 'Wage base', 'Most per worker', 'From'].map((x) => h('th', {}, x)))),
				h('tbody', {}, t.lines.map((l) => h('tr', {},
					h('td', {}, l.label), h('td', { class: 'num' }, l.rate + '%'), h('td', { class: 'num' }, l.base ? usd(l.base, 0) : 'all wages'),
					h('td', { class: 'num' }, l.base ? usd(l.base * l.rate / 100) : '—'), h('td', { class: 'clo-hint' }, l.source))))),
			co.taxRows.length ? h('details', {}, h('summary', { class: 'clo-hint' }, 'Tax figures typed in'),
				h('table', { class: 'clo-table clo-entries' }, h('tbody', {}, co.taxRows.map((x) => h('tr', {},
					h('td', {}, x.year), h('td', {}, x.label + (x.state ? ` (${x.state})` : '')), h('td', { class: 'num' }, Number(x.rate) + '%'), h('td', { class: 'num' }, x.wageBase ? usd(x.wageBase, 0) : ''),
					h('td', { style: 'white-space:nowrap' },
						h('button', { 'aria-label': 'Change', onclick: () => { D.tax = { id: x.id, kind: x.kind, year: x.year, rate: String(x.rate), wageBase: x.wageBase ?? '', note: x.note || '' }; render() } }, '✎'),
						h('button', { 'aria-label': 'Remove', onclick: () => lcRemove('tax', x.id, 'Remove this tax figure? It’s kept in the log.') }, '✕'))))))) : null,
			tf ? h('div', { class: 'clo-minirow' },
				h('label', { class: 'clo-mini' }, 'Tax', h('select', { onchange: (e) => { tf.kind = e.target.value; render() } }, Object.entries(co.taxLabels).map(([k, l]) => h('option', { value: k, selected: tf.kind === k }, l)))),
				lcInput(tf, 'year', 'Year', { inputmode: 'numeric' }),
				lcInput(tf, 'rate', 'Employer rate %', { inputmode: 'decimal', placeholder: tf.kind === 'sui' ? 'e.g. 2.6' : '' }),
				lcInput(tf, 'wageBase', 'Wage base $', { inputmode: 'decimal', placeholder: tf.kind === 'sui' && co.stateBase ? String(co.stateBase) : tf.kind === 'medicare' ? 'none' : '' }),
				h('button', { class: 'primary', disabled: state.saving, onclick: () => lcSave('tax', { ...tf, companyId: Number(T.companyId) }, () => { D.tax = null }) }, tf.id ? 'Save change' : 'Add'),
				h('button', { onclick: () => { D.tax = null; render() } }, 'Cancel'))
				: h('div', { class: 'clo-toolbar' },
					h('button', { onclick: () => { D.tax = { kind: 'sui', year: String(t.year), rate: '', wageBase: '' }; render() } }, `+ State unemployment rate for ${co.company.code}`),
					h('button', { onclick: () => { D.tax = { kind: 'ss', year: String(t.year), rate: '', wageBase: '' }; render() } }, '+ Other tax figure')),
			h('p', { class: 'clo-hint' }, 'Federal figures (Social Security, Medicare, FUTA) typed here are used for every company. Maryland FAMLI: employers with fewer than 15 employees pay no employer share.'),

			h('h3', { style: 'margin-top:24px' }, 'Hours'),
			h('div', { class: 'clo-minirow' },
				lcInput(hrs, 'holidayHours', 'Paid holiday hours a year', { inputmode: 'decimal' }),
				lcInput(hrs, 'paidHours', 'Paid hours a year (empty = 2080)', { inputmode: 'decimal' }),
				h('button', {
					onclick: async () => {
						const r = await api('POST', '/office-benefit-hours', { companyId: Number(T.companyId), holidayHours: hrs.holidayHours, paidHours: hrs.paidHours })
						if (!r.ok) { T.err = errText(r); render(); return }
						D.hrs = null; await lcRefresh()
					},
				}, 'Save hours')),

			h('h3', { style: 'margin-top:24px' }, 'Other company costs'),
			h('p', { class: 'clo-hint' }, `Costs for all workers, e.g. safety training, drug testing, small tools. A yearly or monthly total is spread over everyone’s hours worked (${bhrs(co.spreadHours)} a year at ${co.company.code} now); % of wages or $ per hour applies to each worker. Not fringe.`),
			costs.length ? h('table', { class: 'clo-table clo-entries' },
				h('thead', {}, h('tr', {}, ['From', 'What', 'Amount', 'Per hour', ''].map((x) => h('th', {}, x)))),
				h('tbody', {}, costs.map((l) => h('tr', {},
					h('td', {}, fmtDay(l.effectiveFrom)), h('td', {}, l.name, l.note ? h('div', { class: 'clo-hint' }, l.note) : null), h('td', {}, Number(l.amount) === 0 ? 'stopped' : benAmount(l)),
					h('td', { class: 'num clo-hint' }, ['year', 'month'].includes(l.method) && co.spreadHours > 0 ? usd(l.amount * (l.method === 'month' ? 12 : 1) / co.spreadHours) : ''),
					h('td', { style: 'white-space:nowrap' },
						h('button', { 'aria-label': 'Change ' + l.name, onclick: () => { D.cost = { id: l.id, kind: 'cost', name: l.name, method: l.method, amount: String(l.amount), effectiveFrom: l.effectiveFrom, note: l.note || '', nameTyped: true }; render() } }, '✎'),
						h('button', { 'aria-label': 'Remove ' + l.name, onclick: async () => { if (!confirm('Remove this line? It’s kept in the log.')) return; await api('POST', '/office-benefit-remove', { id: l.id }); await lcRefresh() } }, '✕')))))) : null,
			D.cost ? benLineForm(D.cost, { cost: 'Other company cost' }, co.methods, saveCost, () => { D.cost = null; render() })
				: h('button', { onclick: () => { D.cost = { scope: 'company', companyId: Number(T.companyId), kind: 'cost', name: '', method: 'year', amount: '', effectiveFrom: today(), note: '' }; render() } }, '+ Add a company cost'),
			legacy.length ? h('div', { class: 'clo-note' },
				h('strong', {}, 'Typed in 0.4.8, not used any more: '), 'payroll taxes and workers’ comp are now worked out above and from the comp classes.',
				h('ul', {}, legacy.map((l) => h('li', {}, `${fmtDay(l.effectiveFrom)} · ${l.name} · ${benAmount(l)} `,
					h('button', { onclick: async () => { if (!confirm('Remove this old line? It’s kept in the log.')) return; await api('POST', '/office-benefit-remove', { id: l.id }); await lcRefresh() } }, 'Remove'))))) : null,
		]
	}

	function viewRates() {
		const T = R()
		if (!T.data && !T.err) { ratesLoad(); return [h('p', {}, 'Loading…')] }
		if (T.err && !T.data) return [h('div', { class: 'clo-err' }, T.err)]
		const d = T.data
		if (!d.sees) {
			return [h('div', { class: 'clo-note' },
				d.canStart
					? ['Nobody sees pay rates yet. Pay rates are seen only by people ticked “Sees pay rates”; being an approver or a Nextcloud admin isn’t enough. ',
						h('button', { class: 'primary', onclick: () => ratesAccess(d.myPersonId, true) }, 'Turn pay rates on for me')]
					: 'Only people ticked “Sees pay rates” can see pay rates. Ask someone who does.'),
			T.err ? h('div', { class: 'clo-err' }, T.err) : null]
		}
		const others = state.data.people.filter((p) => p.active && p.uid && (d.supervisors || []).includes(p.id) && !d.seers.some((x) => x.id === p.id))
		return [
			h('p', { class: 'clo-hint' }, `Rates start on a date and stay until the next one; a salary is spread over ${d.yearHours} hours (52 × 40). Fringe / h counts toward fringe on wage-rate jobs. Benefits, insurance, taxes, comp and job cost per hour are on the Labor cost tab. Payroll sheets don’t show rates.`),
			table([
				['Name', (r) => h('strong', {}, r.displayName)],
				['Company', (r) => companyName(r.companyId)],
				['Pay', (r) => (r.current ? rateText(r.current) : h('span', { class: 'clo-warn' }, 'not entered'))],
				['Fringe / h', (r) => (r.benefits ? [usd(r.benefits.fringePerHour), r.benefits.short ? h('div', { class: 'clo-warn' }, 'hours short') : null] : (r.current && r.current.benefitPerHour !== null ? [usd(r.current.benefitPerHour), h('div', { class: 'clo-hint' }, 'typed')] : ''))],
				['Since', (r) => (r.current ? fmtDay(r.current.effectiveFrom) : '')],
				['Next change', (r) => (r.next ? `${rateText(r.next)} from ${fmtDay(r.next.effectiveFrom)}` : '')],
			], d.people.map((r) => ({ ...r, id: r.personId })), leaving(rateOpen), state.editing === 'rate' && T.sel ? T.sel.personId : null),
			h('h3', { style: 'margin-top:24px' }, 'Who sees pay rates'),
			h('ul', {}, d.seers.map((p) => h('li', {}, p.displayName, p.active ? '' : ' (not active)', ' ',
				h('button', { onclick: () => { if (confirm(`${p.displayName} won’t see pay rates any more. Go ahead?`)) ratesAccess(p.id, false) } }, 'Remove')))),
			others.length ? h('div', { class: 'clo-toolbar' },
				h('select', { 'aria-label': 'Give pay rates to', onchange: (e) => { T.grant = e.target.value } },
					[h('option', { value: '' }, 'Add someone…')].concat(others.map((p) => h('option', { value: String(p.id), selected: String(T.grant || '') === String(p.id) }, p.displayName)))),
				h('button', { onclick: () => { const p = others.find((x) => String(x.id) === String(T.grant)); if (p && confirm(`${p.displayName} will see everyone’s pay rates. Go ahead?`)) ratesAccess(p.id, true) } }, 'Let them see pay rates')) : h('p', { class: 'clo-hint' }, 'Pay rates can be given only to people ticked Supervisor on the People tab.'),
			T.err ? h('div', { class: 'clo-err' }, T.err) : null,
		]
	}

	function ratePanel() {
		const T = R()
		const row = T.sel
		const d = T.draft
		const inp = (k, label, hint, type = 'text') => h('div', { class: 'clo-field' }, h('label', { for: 'clo-rate-' + k }, label),
			h('input', { id: 'clo-rate-' + k, type, inputmode: type === 'text' && k !== 'note' ? 'decimal' : null, value: d[k] ?? '', oninput: (e) => { d[k] = e.target.value } }),
			hint ? h('span', { class: 'clo-hint' }, hint) : null)
		return h('aside', { class: 'clo-panel', 'aria-label': 'Pay rates for ' + row.displayName },
			h('h3', {}, 'Pay rates · ' + row.displayName),
			row.history.length ? h('table', { class: 'clo-table clo-entries' },
				h('thead', {}, h('tr', {}, ['From', 'Pay', ''].map((c) => h('th', {}, c)))),
				h('tbody', {}, row.history.map((x) => h('tr', {},
					h('td', {}, fmtDay(x.effectiveFrom)),
					h('td', {}, rateText(x), x.benefitPerHour !== null ? h('div', { class: 'clo-hint' }, '+ ' + usd(x.benefitPerHour) + ' / h benefits, typed') : null,
						x.note ? h('div', { class: 'clo-hint' }, x.note) : null),
					h('td', { style: 'white-space:nowrap' },
						h('button', { 'aria-label': 'Change this rate', title: 'Change', onclick: leaving(() => { T.draft = { id: x.id, personId: row.personId, effectiveFrom: x.effectiveFrom, payType: x.payType, amount: String(x.amount), benefitPerHour: x.benefitPerHour === null ? '' : String(x.benefitPerHour), note: x.note || '' }; render() }) }, '✎'),
						h('button', {
							'aria-label': 'Remove this rate',
							onclick: async () => {
								if (!confirm(`Remove the rate from ${fmtDay(x.effectiveFrom)}? It’s kept in the log.`)) return
								const r = await api('POST', '/office-rate-remove', { id: x.id })
								if (!r.ok) { state.errors = (r.data && r.data.errors) || ['That didn’t work.']; render(); return }
								await ratesLoad()
								T.sel = T.data.people.find((p) => p.personId === row.personId) || row
								render()
							},
						}, '✕')))))) : h('p', { class: 'clo-hint' }, 'No rates entered yet.'),
			h('h4', {}, d.id ? 'Change the rate from ' + fmtDay(d.effectiveFrom) : 'New rate'),
			inp('effectiveFrom', 'Starts', row.history.some((x) => x.id !== d.id)
				? 'Hours worked before this date keep the old rate, even if they’re approved later.'
				: 'Hours worked before this date have no rate, so they show no labor cost.', 'date'),
			h('div', { class: 'clo-field' }, h('label', { for: 'clo-rate-type' }, 'Pay type'),
				h('select', { id: 'clo-rate-type', onchange: (e) => { d.payType = e.target.value; render() } },
					[['hourly', 'Hourly'], ['salary', 'Salary']].map(([v, l]) => h('option', { value: v, selected: d.payType === v }, l)))),
			inp('amount', d.payType === 'salary' ? 'Salary per year ($)' : 'Rate per hour ($)', d.payType === 'salary' ? 'e.g. 65000' : 'e.g. 28.50'),
			inp('benefitPerHour', 'Benefit value per hour ($), typed', 'Used only until this person has benefits or a plan on the Labor cost tab; then the worked-out figure is used.'),
			inp('note', 'Note', null),
			state.errors.length ? h('div', { class: 'clo-err', role: 'alert' }, state.errors.map((e) => h('div', {}, e))) : null,
			h('div', { class: 'clo-actions' },
				h('button', {
					class: 'primary', disabled: state.saving,
					onclick: async () => {
						state.saving = true; state.errors = []; render()
						const r = await api('POST', '/office-rate', { data: d })
						state.saving = false
						if (!r.ok) { state.errors = (r.data && (r.data.errors || [r.data.message])) || ['That didn’t work.']; render(); return }
						await ratesLoad()
						T.sel = T.data.people.find((p) => p.personId === row.personId) || row
						rateOpen(T.sel)
						state.flash = 'Saved'
						setTimeout(() => { state.flash = ''; render() }, 2000)
					},
				}, state.saving ? 'Saving…' : 'Save rate'),
				d.id ? h('button', { onclick: leaving(() => rateOpen(row)) }, 'New rate instead') : null,
				h('button', { onclick: closePanel }, 'Close')),
			h('div', { class: 'clo-chat' },
				h('p', { class: 'clo-hint' }, 'Benefits, insurance, workers’ comp, payroll taxes and what this person costs per hour worked are on the Labor cost tab.'),
				h('button', { onclick: leaving(() => lcOpen(row.personId)) }, 'Labor cost for ' + row.displayName + ' →')))
	}

	function panel() {
		if (!state.editing) return null
		if (state.editing === 'quote' && !isOffice()) return followupPanel()
		if (state.editing === 'pto') return ptoPanel()
		if (state.editing === 'rate') return ratePanel()
		if (state.editing === 'labor') return laborPanel()
		if (state.editing === 'material') return materialPanel()
		if (state.editing === 'supplier') return supplierPanel()
		if (state.editing === 'po') return poPanel()
		if (state.editing === 'supmail') return supMailPanel()
		const title = { receipt: 'receipt or invoice', job: state.draft.id ? 'job' : 'code or standing job', newjob: 'job', quote: 'quote', person: 'person', company: 'company' }[state.editing]
		return h('aside', { class: 'clo-panel', 'aria-label': 'Edit ' + title },
			h('h3', {}, state.editing === 'quote' && state.draft.id ? 'Quote ' + state.draft.number : (state.draft.id ? 'Edit ' : 'New ') + title),
			state.notes.length ? h('div', { class: 'clo-note', role: 'status' }, state.notes.map((n) => h('div', {}, n))) : null,
			state.editing === 'quote' && state.draft.id ? quoteSection() : null,
			state.editing === 'quote' && state.draft.id ? wonSection() : null,
			state.editing === 'newjob' ? h('p', { class: 'clo-hint' }, 'CrewLedger gives the number, makes the office folder (Jobs folder / year / number customer description), the crew folder, the job chat and a Deck card in Won.') : null,
			FORMS[state.editing]().map(field),
			state.editing === 'quote' && !state.draft.id ? quoteSection() : null,
			state.editing === 'job' && state.draft.id ? jobWonSection() : null,
			state.editing === 'job' && state.draft.id && ['job', 'standing'].includes(state.draft.kind) ? jobBudgetSection() : null,
			state.editing === 'job' && state.draft.id && ['job', 'standing'].includes(state.draft.kind) ? jobQboSection() : null,
			state.editing === 'job' && state.draft.id && state.draft.kind !== 'quote' ? h('p', {}, h('button', { onclick: leaving(() => purGoJob(state.draft.id)) }, 'Material list, quote requests and POs →')) : null,
			state.editing === 'quote' && state.draft.id && state.draft.status === 'open' ? h('p', {}, h('button', { onclick: leaving(() => purGoJob(state.draft.id)) }, 'Material list and supplier prices →')) : null,
			state.editing === 'job' && state.draft.id && state.draft.prevailing ? pwSection() : null,
			state.editing === 'person' && state.draft.id ? mergeSection() : null,
			state.editing === 'receipt' ? receiptSection() : null,
			chatSection(),
			state.errors.length ? h('div', { class: 'clo-err', role: 'alert' }, state.errors.map((e) => h('div', {}, e))) : null,
			h('div', { class: 'clo-actions' },
				h('button', { class: 'primary', disabled: state.saving, onclick: save }, state.saving ? 'Saving…' : 'Save'),
				h('button', { onclick: closePanel }, 'Cancel')))
	}

	// 0.8.12: job and quote numbers that open what they name. Editing is the office's (office staff and the
	// three roles); the follow-up role sees plain numbers, as it has no job panel.
	const openJob = (id, tab) => { if (jobById(id)) follow({ kind: 'job', id }, tab) }
	const openQuote = (id, tab = 'quotes') => { if (jobById(id)) follow({ kind: 'quote', id }, tab) }
	const openPo = (id) => follow({ kind: 'po', id }, 'purchasing', () => { const T = PU(); T.view = 'pos'; T.pos = null; T.msg = ''; T.err = '' })
	const numberLink = (text, label, open) => h('button', { type: 'button', class: 'clo-link clo-num', 'aria-label': label, onclick: (e) => { e.stopPropagation(); open() } }, text)
	/** A job's label with its number as a link that opens it beside this screen (0.8.13). Time-off codes, and anything this person can't open, stay plain. */
	function jobLink(id, label) {
		const j = isOffice() ? jobById(Number(id)) : null
		if (!j || j.kind === 'timeoff') return label || ''
		const n = shownCode(j.number)
		const text = String(label || n)
		const at = text.startsWith(n) ? 0 : text.indexOf(' ' + n) + 1 || -1
		const link = numberLink(at < 0 ? text : n, (j.kind === 'quote' ? 'Open quote ' : 'Open job ') + n, () => (j.kind === 'quote' ? openQuote(j.id, null) : openJob(j.id)))
		return at < 0 ? link : [text.slice(0, at), link, text.slice(at + n.length)]
	}
	const poLink = (id, number) => numberLink(number, 'Open PO ' + number, () => openPo(id))
	const listed = (links) => links.flatMap((l, i) => (i ? [', ', l] : [l]))
	/** A job's quotes: the one it was won from, and any other won as this job. */
	const quotesOf = (j) => state.data.jobs.filter((q) => q.kind === 'quote' && (q.id === j.quoteId || q.wonJobId === j.id))
	/** A quote's jobs: the one it became, and any others of the same order. */
	const jobsOf = (q) => state.data.jobs.filter((j) => j.kind !== 'quote' && (j.id === q.wonJobId || j.quoteId === q.id))
	const folderCell = (j, missing = 'clo-warn') => (j.folderPath ? h('a', { class: 'clo-back', href: filesUrl(j.folderPath), target: '_blank', rel: 'noopener', onclick: (e) => e.stopPropagation() }, 'Open') : h('span', { class: missing }, 'none'))
	function quoteCell(j) {
		const qs = quotesOf(j)
		if (qs.length) return listed(qs.map((q) => numberLink(q.number, 'Open quote ' + q.number, () => openQuote(q.id))))
		// its quote is no longer in CrewLedger: the won quote's folder became the job's
		return j.quoteId && j.folderPath ? h('a', { class: 'clo-back', href: filesUrl(j.folderPath), target: '_blank', rel: 'noopener', onclick: (e) => e.stopPropagation() }, 'folder') : ''
	}
	const jobCell = (q) => listed(jobsOf(q).map((j) => (isOffice() ? numberLink(shownCode(j.number), 'Open job ' + j.number, () => openJob(j.id, 'jobs')) : j.number)))

	function table(cols, rows, onRow, selectedId) {
		return h('table', { class: 'clo-table' },
			h('thead', {}, h('tr', {}, cols.map(([label]) => h('th', {}, label)))),
			h('tbody', {}, rows.length === 0
				? h('tr', {}, h('td', { colspan: cols.length, class: 'clo-empty' }, 'Nothing here yet.'))
				: rows.map((r) => h('tr', {
					class: r.id === selectedId ? 'sel' : '', tabindex: 0,
					onclick: () => onRow(r), onkeydown: (e) => { if (e.key === 'Enter' && e.target === e.currentTarget) onRow(r) }, // not for a link in the row
				}, cols.map(([, get]) => h('td', {}, get(r)))))))
	}

	function viewJobs() {
		const f = state.filter
		const q = f.q.trim().toLowerCase()
		const rows = state.data.jobs.filter((j) => j.kind !== 'quote'
			&& (!f.company || String(j.companyId) === f.company)
			&& (f.status === 'all' || (f.status === 'open' ? j.status === 'open' : j.status !== 'open'))
			&& (!q || [j.number, j.customer, j.description, ...quotesOf(j).map((x) => x.number)].some((s) => s && s.toLowerCase().includes(q))))
		return [
			h('div', { class: 'clo-toolbar' },
				h('select', { 'aria-label': 'Company', onchange: (e) => { f.company = e.target.value; render() } },
					h('option', { value: '' }, 'All companies'),
					state.data.companies.map((c) => h('option', { value: String(c.id), selected: f.company === String(c.id) }, c.code))),
				h('select', { 'aria-label': 'Status', onchange: (e) => { f.status = e.target.value; render() } },
					[['open', 'Open'], ['done', 'Closed, won or lost'], ['all', 'All']].map(([v, l]) => h('option', { value: v, selected: f.status === v }, l))),
				h('input', { type: 'search', placeholder: 'Search number, customer, part', value: f.q, 'aria-label': 'Search jobs', oninput: (e) => { f.q = e.target.value; render() } }),
				h('span', { class: 'clo-count' }, `${rows.length} shown`),
				state.data.talk && f.company && canAdmin() ? h('button', {
					disabled: state.saving,
					onclick: async () => {
						state.saving = true
						render()
						const r = await api('POST', '/office-chat-sync', { companyId: Number(f.company) })
						state.saving = false
						state.flash = r.ok ? `Made ${r.data.created} job chats${r.data.errors.length ? '; ' + r.data.errors.length + ' failed' : ''}` : 'Talk didn’t answer.'
						await load()
					},
				}, 'Make chats for open jobs') : null,
				h('button', { onclick: leaving(() => edit('job')) }, '+ Overhead or standing job'),
				h('button', { class: 'primary', onclick: leaving(() => edit('newjob')) }, '+ New job')),
			table([
				['Co', (j) => companyName(j.companyId)],
				['Number', (j) => h('strong', {}, shownCode(j.number))],
				['Type', (j) => KIND_LABEL[j.kind] || j.kind],
				['Quote', quoteCell],
				['Customer', (j) => j.customer || ''],
				['Customer PO', (j) => j.customerPo || (j.kind === 'job' && j.status === 'open' ? h('span', { class: 'clo-warn' }, 'no PO yet') : '')],
				['Code', (j) => j.jobCode || ''],
				['Description', (j) => j.description || ''],
				['Site', (j) => [j.sitePlace, j.siteState].filter(Boolean).join(', ')],
				['PW', (j) => yesNo(j.prevailing)],
				['Status', (j) => j.status],
				['Chat', (j) => (j.talkToken ? h('a', { class: 'clo-back', href: chatUrl(j.talkToken), target: '_blank', rel: 'noopener', onclick: (e) => e.stopPropagation() }, 'Open') : '')],
				// codes (overhead, time off) have no folder of their own, so "none" isn't a warning there
				['Folder', (j) => folderCell(j, ['job', 'standing'].includes(j.kind) ? 'clo-warn' : 'clo-hint')],
			], rows, leaving((j) => edit('job', j)), state.editing === 'job' && state.draft.id),
		]
	}

	// --- receipts and supplier invoices (06) -----------------------------------
	const RPAID = { card: 'Company card', personal: 'Paid personally', invoice: 'Invoice to pay', company: 'Company check or cash' }
	const money2 = (v) => (v === null || v === undefined || v === '' ? '' : '$' + Number(v).toLocaleString(undefined, { minimumFractionDigits: 2, maximumFractionDigits: 2 }))
	const rStatus = (x) => x.paidHow === 'personal' ? (x.settledAt ? 'Paid back ' + fmtDay(x.settledAt) : 'To pay back')
		: x.paidHow === 'invoice' ? (x.settledAt ? 'Paid ' + fmtDay(x.settledAt) : x.invoiceToCome ? 'Invoice not in yet (add its number)' : 'Unpaid' + (x.dueDate ? ', due ' + fmtDay(x.dueDate) : '')) : ''
	const rQbo = (x) => (x.qbo.state === 'deleted' ? 'Deleted in QuickBooks' : x.qbo.state !== 'ok' ? '' : x.qbo.kind === 'bill' ? 'Bill in QuickBooks' : 'Matched in QuickBooks')
	const rQuery = () => {
		const f = state.rf
		const p = new URLSearchParams()
		if (f.company) p.set('companyId', f.company)
		if (f.month) p.set('month', f.month)
		if (f.status !== 'all') p.set('status', f.status)
		if (f.how) p.set('paidHow', f.how)
		if (f.q.trim()) p.set('q', f.q.trim())
		return p.toString()
	}
	async function loadReceipts() {
		const r = await api('GET', '/office-receipts?' + rQuery())
		state.rrows = r.ok ? r.data.receipts : []
		render()
	}
	let rTimer = null

	function viewReceipts() {
		const f = state.rf
		if (state.rrows === null) { loadReceipts(); return [h('p', {}, 'Loading…')] }
		const rows = state.rrows
		const total = rows.reduce((a, x) => a + Number(x.amount || 0), 0)
		const owed = rows.filter((x) => x.open).reduce((a, x) => a + Number(x.amount || 0), 0)
		const set = (k) => (e) => { f[k] = e.target.value; loadReceipts() }
		return [
			h('div', { class: 'clo-toolbar' },
				h('select', { 'aria-label': 'Company', onchange: set('company') }, h('option', { value: '' }, 'All companies'),
					state.data.companies.map((c) => h('option', { value: String(c.id), selected: f.company === String(c.id) }, c.code))),
				h('input', { type: 'month', 'aria-label': 'Month', value: f.month, onchange: set('month') }),
				h('select', { 'aria-label': 'Status', onchange: set('status') },
					[['all', 'All'], ['open', 'Still owed (to pay / pay back)'], ['tocome', 'Bought on terms, invoice not in yet'], ['paid', 'Settled']].map(([k, l]) => h('option', { value: k, selected: f.status === k }, l))),
				h('select', { 'aria-label': 'How paid', onchange: set('how') }, h('option', { value: '' }, 'Any way paid'),
					Object.entries(RPAID).map(([k, l]) => h('option', { value: k, selected: f.how === k }, l))),
				h('input', { 'aria-label': 'Search receipts', placeholder: 'Vendor, job, invoice #, who', value: f.q,
					oninput: (e) => { f.q = e.target.value; clearTimeout(rTimer); rTimer = setTimeout(loadReceipts, 300) } }),
				h('a', { class: 'clo-back', href: OC.generateUrl('/apps/crewledger/receipts/export') + '?' + rQuery(), target: '_blank', rel: 'noopener' }, 'Download list (.ods)'),
				h('button', { class: 'primary', onclick: leaving(() => { state.rfiles = []; edit('receipt') }) }, '+ Add receipt or invoice')),
			h('p', { class: 'clo-hint' }, `${rows.length} shown · total ${money2(total)}${owed ? ' · still owed ' + money2(owed) : ''}`),
			table([
				['Date', (x) => fmtDay(x.docDate)],
				['Co', (x) => companyName(x.companyId)],
				['Job', (x) => jobLink(x.jobId, x.jobLabel)],
				['Vendor', (x) => [(x.vendor || (x.kind === 'invoice' ? 'Invoice' : 'Receipt')) + (x.invoiceNumber ? ' #' + x.invoiceNumber : ''), x.poNumber ? [' · PO ', poLink(x.poId, x.poNumber)] : '']],
				['Amount', (x) => money2(x.amount)],
				['Paid how', (x) => RPAID[x.paidHow] + (x.card ? ' ' + x.card : '')],
				['Who', (x) => x.personName || ''],
				['Status', (x) => [h('span', { class: x.open ? 'clo-warn' : '' }, rStatus(x)), x.qbo ? h('div', { class: x.qbo.state === 'ok' ? 'clo-hint' : 'clo-warn' }, rQbo(x)) : null]],
				['File', (x) => x.files.map((fl, i) => h('a', { class: 'clo-back', href: OC.generateUrl(`/apps/crewledger/receipt/${x.id}/${i}`), target: '_blank', rel: 'noopener', onclick: (e) => e.stopPropagation() }, x.files.length > 1 ? `p${i + 1} ` : 'Open'))],
			], rows, leaving((x) => edit('receipt', x)), state.editing === 'receipt' && state.draft.id),
		]
	}

	// 0.8.1: a receipt and QuickBooks: a supplier invoice becomes a bill, a card receipt goes with its charge.
	const rqLoad = async (id) => {
		const Q = state.rqbo
		const r = await api('GET', '/office-qbo-receipt?id=' + id)
		if (state.rqbo !== Q) return
		Q.loading = false
		Q.data = r.ok ? r.data : { connected: false }
		render()
	}
	const expenseTable = (rows, btn) => table([
		['Date', (x) => fmtDay(x.date)], ['Payee', (x) => x.party || h('span', { class: 'clo-hint' }, 'no payee')], ['Amount', (x) => money2(x.total)],
		['Paid from', (x) => x.account || ''], ['Category', (x) => x.categories.join(', ')], ['Job in QuickBooks', (x) => x.jobs.map((l, i) => [i ? ', ' : '', jobLink((x.jobIds || [])[i], l)])], ['', btn],
	], rows, () => {})
	function receiptQbo() {
		const d = state.draft
		if (!['invoice', 'card'].includes(d.paidHow)) return null
		if (!state.rqbo || state.rqbo.id !== d.id) { state.rqbo = { id: d.id, data: null, loading: true, err: '', msg: '' }; rqLoad(d.id) }
		const Q = state.rqbo
		const x = Q.data
		if (!x || !x.connected) return null
		const act = async (action, qboId, sure) => {
			if (sure && !window.confirm(sure)) return
			state.saving = true; Q.err = ''; Q.msg = ''; render()
			const r = await api('POST', '/office-qbo-receipt', { id: d.id, action, qboId })
			state.saving = false
			Q.err = r.ok ? '' : errText(r)
			Q.msg = ((r.data && r.data.notes) || []).join(' ')
			Q.asked = !r.ok && r.data && r.data.expenses && r.data.expenses.length > 0
			await loadReceipts()
			const now = (state.rrows || []).find((y) => y.id === d.id)
			if (now) freshDraft({ settledAt: now.settledAt, qbo: now.qbo, open: now.open })
			await rqLoad(d.id)
		}
		const b = (label, action, o = {}) => h('button', { class: o.primary ? 'primary' : '', disabled: state.saving, onclick: () => act(action, o.id, o.sure) }, label)
		const doc = x.doc
		const live = doc && doc.state === 'ok'
		const bill = d.paidHow === 'invoice'
		const head = [h('h4', {}, 'QuickBooks'), Q.err ? h('div', { class: 'clo-err', role: 'alert' }, Q.err) : null, Q.msg ? h('div', { class: 'clo-note', role: 'status' }, Q.msg) : null]
		if (live) {
			const paid = doc.kind === 'bill' ? (doc.balance === 0 ? 'Paid in QuickBooks.' : doc.balance !== null && Math.abs(doc.balance - Number(d.amount)) > 0.004 ? `Partly paid: ${money2(doc.balance)} still open.` : 'Not paid yet.') : ''
			return h('div', { class: 'clo-chat' }, head,
				h('p', {}, doc.kind === 'bill' ? (doc.how === 'found' ? 'Linked to the bill QuickBooks already had. ' : 'Sent to QuickBooks as a bill. ') + paid : (doc.how === 'auto' ? 'Matched to its QuickBooks charge on its own.' : 'Matched to its QuickBooks charge.'),
					h('span', { class: 'clo-hint' }, ` ${ago(doc.at)}`)),
				doc.kind === 'bill' && doc.balance !== 0 ? h('p', { class: 'clo-hint' }, 'When the payment shows in the bank feed, match it to this bill in QuickBooks. Adding it as a new expense counts the cost twice.') : null,
				doc.missingFiles && doc.how !== 'found' ? h('p', { class: 'clo-warn' }, doc.note || 'Not every file is attached yet.') : null,
				h('div', { class: 'clo-actions' },
					doc.kind === 'bill' && doc.how !== 'found' && doc.balance !== 0 ? b('Update the bill', 'update') : null,
					doc.missingFiles && doc.how !== 'found' ? b('Attach the files again', 'attach') : null,
					doc.kind === 'charge' || doc.how === 'found' ? b('Unlink', 'unlink', { sure: 'Unlink it here? QuickBooks keeps the job and photo that were put there.' }) : null))
		}
		const deleted = doc && doc.state === 'deleted'
		if (bill) {
			return h('div', { class: 'clo-chat' }, head,
				deleted ? h('p', { class: 'clo-warn' }, doc.note) : null,
				x.ready.length ? h('p', { class: 'clo-hint' }, 'Not in QuickBooks. ' + x.ready.join(' '))
					: h('p', { class: 'clo-hint' }, 'Not in QuickBooks yet. It goes as a bill to ', h('strong', {}, x.account.name), ({ invoice: ' (picked on this invoice)', supplier: ' (this supplier’s usual category)', overhead: ' (overhead)', job: ' (jobs)' })[x.account.from] + ', with its files attached.'),
				x.expenses.length ? [
					h('p', { class: 'clo-warn' }, 'QuickBooks already has ' + (x.expenses.length === 1 ? 'an expense' : 'expenses') + ' for this amount. If that is this invoice’s payment, link it: the job and the file go on it and the invoice shows paid. Sending a bill too would count the cost twice.'),
					expenseTable(x.expenses, (e) => b('This paid it', 'link', { id: e.id }))] : null,
				h('div', { class: 'clo-actions' }, x.ready.length ? null
					: deleted ? b('Send again', 'again', { sure: 'Its bill was deleted in QuickBooks. Send a new one?' })
						: x.expenses.length ? b('Send the bill anyway', 'anyway', { sure: 'Send the bill although QuickBooks has an expense for the same amount?' }) : b('Send to QuickBooks', 'send', { primary: true })))
		}
		const why = { amount: 'Add the amount to match it to its charge.', card: 'Pick this card’s QuickBooks account on the QuickBooks tab › Bills and card charges.', none: 'No charge fits yet. It may still be waiting in the bank feed’s For review list.',
			one: 'One charge fits.', several: 'More than one charge or receipt fits. Pick the right one:', otherjob: 'The charge that fits already has another job on it in QuickBooks:' }[x.why]
		return h('div', { class: 'clo-chat' }, head, doc && doc.note ? h('p', { class: 'clo-warn' }, doc.note) : null, h('p', { class: 'clo-hint' }, why),
			x.charges.length ? expenseTable(x.charges, (c) => b('This one', 'link', { id: c.id })) : null)
	}

	function receiptSection() {
		const d = state.draft
		if (!d.id) {
			return h('div', { class: 'clo-field' },
				h('label', { for: 'clo-r-files' }, 'Scan, PDF or photo'),
				h('input', { id: 'clo-r-files', type: 'file', accept: 'image/*,application/pdf', multiple: true, onchange: (e) => { state.rfiles = Array.from(e.target.files) } }),
				h('span', { class: 'clo-hint' }, 'Filed in the job’s office folder › Receipts, or for overhead in the company’s receipts folder by month.'))
		}
		const owedKind = d.paidHow === 'personal' || d.paidHow === 'invoice'
		const today = new Date(Date.now() - new Date().getTimezoneOffset() * 60000).toISOString().slice(0, 10)
		const settle = async (date) => {
			state.saving = true; render()
			const r = await api('POST', '/office-receipt-settle', { id: d.id, date })
			state.saving = false
			if (!r.ok) { state.errors = (r.data && (r.data.errors || [r.data.message])) || ['That didn’t work.']; render(); return }
			freshDraft(r.data.receipt)
			await loadReceipts()
		}
		return h('div', { class: 'clo-chat' },
			h('h4', {}, 'File' + (d.files.length > 1 ? 's' : '')),
			h('p', {}, d.files.map((fl, i) => h('a', { class: 'clo-back', href: OC.generateUrl(`/apps/crewledger/receipt/${d.id}/${i}`), target: '_blank', rel: 'noopener' }, fl.name + ' ↗ ')),
				d.files[0] ? h('span', { class: 'clo-hint' }, ' Filed at ' + d.files[0].path.replace(/\/[^/]*$/, '')) : null),
			d.ocrPending ? h('p', { class: 'clo-hint' }, 'The server is still reading the picture.') : null,
			receiptQbo(),
			owedKind && !(d.paidHow === 'invoice' && d.qbo && d.qbo.state === 'ok') ? h('div', {},
				h('h4', {}, d.paidHow === 'personal' ? 'Paying back ' + (d.personName || '') : 'Paying the supplier'),
				h('p', {}, d.settledAt ? (d.paidHow === 'personal' ? 'Paid back ' : 'Paid ') + fmtDay(d.settledAt) : 'Not yet.'),
				h('div', { class: 'clo-actions' },
					d.settledAt
						? h('button', { disabled: state.saving, onclick: () => settle('') }, 'Mark not paid')
						: [h('input', { type: 'date', id: 'clo-r-paid', value: today, 'aria-label': 'Paid on' }),
							h('button', { disabled: state.saving, onclick: () => settle(document.getElementById('clo-r-paid').value || today) }, d.paidHow === 'personal' ? 'Mark paid back' : 'Mark paid')])) : null,
			h('div', { class: 'clo-actions' }, h('button', {
				disabled: state.saving,
				onclick: async () => {
					if (!confirm('Take this receipt off the list? Its file stays where it’s filed.')) return
					const r = await api('POST', '/receipt-remove', { id: d.id })
					if (!r.ok) { state.errors = (r.data && r.data.errors) || ['That didn’t work.']; render(); return }
					state.editing = null; await loadReceipts()
				},
			}, 'Remove from list')))
	}

	// --- Purchasing (06; 0.4.7): suppliers, material list per job, quote requests, POs ----------
	const PU = () => state.pur
	const SHIP = { shop: 'Our shop', site: 'Job site', other: 'Other address' }
	const PO_STATUS = { open: 'Open', closed: 'Closed', cancelled: 'Cancelled' }
	const qtyText = (v) => (v === null || v === undefined || v === '' ? '' : String(Number(v)))
	const flagText = (po) => (po.flag === 'over' ? 'Invoiced more than the PO' : po.flag === 'under' ? 'Invoiced less than the PO' : '')
	const purJobs = () => state.data.jobs.filter((j) => (['job', 'standing', 'overhead'].includes(j.kind) || j.kind === 'quote') && (j.status === 'open' || String(j.id) === String(PU().jobId)))
		.sort((a, b) => (a.companyId - b.companyId) || (a.kind === 'overhead') - (b.kind === 'overhead') || (a.kind === 'quote') - (b.kind === 'quote') || String(a.number).localeCompare(String(b.number)))
	const errsOf = (r, fallback) => (r.data && (r.data.errors || [r.data.message])) || [fallback]

	async function purLoadJob() {
		const T = PU()
		if (!T.jobId) { T.data = null; render(); return }
		const r = await api('GET', '/office-purchasing/' + T.jobId)
		T.data = r.ok ? r.data : null
		T.err = r.ok ? '' : errsOf(r, 'Couldn’t load purchasing.').join(' ')
		T.sel = T.sel.filter((id) => T.data && T.data.materials.some((m) => m.id === id))
		if (T.data) {
			T.types = T.data.types
			// Every change starts ticked; ticks taken off stay off while the same file is open.
			const e = T.data.estimate
			if (!T.est || T.est.key !== T.jobId + e.etag) T.est = { key: T.jobId + e.etag, off: {}, files: null }
		}
		render()
	}
	async function purLoadPos() {
		const T = PU()
		const f = T.pf
		const q = new URLSearchParams({ status: f.status, q: f.q })
		if (f.company) q.set('companyId', f.company)
		if (f.supplier) q.set('supplierId', f.supplier)
		const r = await api('GET', '/office-pos?' + q.toString())
		T.pos = r.ok ? r.data.pos : []
		render()
	}
	async function purLoadSuppliers() {
		const r = await api('GET', '/office-suppliers')
		PU().suppliers = r.ok ? r.data.suppliers : []
		if (r.ok) PU().types = r.data.types
		render()
	}
	function purGoJob(jobId) {
		state.tab = 'purchasing'
		state.editing = null
		const T = PU()
		T.view = 'job'
		T.jobId = String(jobId)
		T.sel = []
		T.rfq = null
		purLoadJob()
	}

	function viewPurchasing() {
		const T = PU()
		const views = [['job', 'By job'], ['pos', 'Purchase orders'], ['suppliers', 'Suppliers']]
		const go = (k) => { if (!leavePanel()) return; T.view = k; state.editing = null; if (k === 'pos') purLoadPos(); if (k === 'suppliers') purLoadSuppliers(); render() }
		return [
			h('div', { class: 'clo-toolbar', role: 'tablist', 'aria-label': 'Purchasing views' }, views.map(([k, l]) =>
				h('button', { class: T.view === k ? 'primary' : '', role: 'tab', 'aria-selected': T.view === k ? 'true' : 'false', onclick: () => go(k) }, l))),
			T.msg ? h('div', { class: 'clo-note', role: 'status' }, T.msg) : null,
			T.err ? h('div', { class: 'clo-err', role: 'alert' }, T.err) : null,
			T.view === 'job' ? purJobView() : T.view === 'pos' ? purPosView() : purSuppliersView(),
		]
	}

	function purJobView() {
		const T = PU()
		const d = T.data
		const job = jobById(Number(T.jobId))
		const picker = h('div', { class: 'clo-toolbar' },
			h('select', { 'aria-label': 'Job for purchasing', onchange: (e) => { if (!leavePanel()) { e.target.value = T.jobId; return } T.jobId = e.target.value; T.sel = []; T.rfq = null; T.msg = ''; state.editing = null; purLoadJob() } },
				h('option', { value: '' }, 'Pick a job, open quote, standing job or overhead code (stock)…'),
				purJobs().map((j) => h('option', { value: String(j.id), selected: String(j.id) === String(T.jobId) },
					`${companyName(j.companyId)} ${j.number} ${j.kind === 'quote' ? '(quote) ' : ''}${j.kind === 'overhead' ? '(stock) ' + (j.description || '') : (j.customer || '') + ' ' + (j.description || '')}`))))
		if (!T.jobId) return [picker, h('p', { class: 'clo-hint' }, 'The material list, quote requests and POs are kept per job. An open quote can have a list and requests too, to price it; they move to the job when it’s won. Stock bought for the shop goes on an overhead code.')]
		if (!d) return [picker, h('p', {}, 'Loading…')]
		// Columns no line uses are left out, so the list fits beside a panel.
		const extra = [['weight', 'Weight (lb)'], ['parts', 'Parts'], ['note', 'Note']].filter(([k]) => d.materials.some((m) => m[k]))
		const allSel = d.materials.length > 0 && d.materials.every((m) => T.sel.includes(m.id))
		const toggle = (id) => { T.sel = T.sel.includes(id) ? T.sel.filter((x) => x !== id) : T.sel.concat([id]); render() }
		return [
			picker,
			!d.hasFolder ? h('div', { class: 'clo-note' }, `${job ? job.number : 'This job'} has no office folder and its company has no purchasing or receipts folder, so quote requests and POs can’t be filed yet. Set “Purchasing folder” on the Companies tab or link the job’s office folder.`) : null,
			h('h3', {}, 'Material list'),
			purEstimate(),
			purTypeButtons(),
			h('table', { class: 'clo-table' },
				h('thead', {}, h('tr', {},
					h('th', {}, h('input', { type: 'checkbox', 'aria-label': 'Tick all material lines', checked: allSel, onchange: () => { T.sel = allSel ? [] : d.materials.map((m) => m.id); render() } })),
					['Shape', 'Size', 'Grade', 'Length', 'Qty', 'Unit', 'Supplier type'].concat(extra.map(([, l]) => l), ['Asked', 'On PO']).map((c) => h('th', {}, c)))),
				h('tbody', {}, d.materials.length === 0
					? h('tr', {}, h('td', { colspan: 13, class: 'clo-empty' }, d.estimate.state === 'new' ? 'Nothing here yet. Add the estimate’s lines above.' : 'No material yet. It fills from the job’s estimate (.ods); you can also add lines one by one or paste them from a spreadsheet.'))
					: d.materials.map((m) => h('tr', { class: state.editing === 'material' && state.draft && state.draft.id === m.id ? 'sel' : '', tabindex: 0, onclick: leaving(() => purEditMaterial(m)), onkeydown: (e) => { if (e.key === 'Enter' && e.target.tagName === 'TR' && leavePanel()) purEditMaterial(m) } },
						h('td', { onclick: (e) => e.stopPropagation() }, h('input', { type: 'checkbox', 'aria-label': 'Tick ' + m.description, checked: T.sel.includes(m.id), onchange: () => toggle(m.id) })),
						m.item ? h('td', { colspan: 4 }, m.item + (m.length ? ' × ' + m.length : ''), purFlag(m))
							: [m.shape, m.size, m.grade].map((v) => h('td', {}, v ?? '')).concat([h('td', {}, m.length ?? '', purFlag(m))]),
						h('td', {}, qtyText(m.qty)), h('td', {}, m.unit ?? ''),
						h('td', { onclick: (e) => e.stopPropagation() }, purTypeSelect(m)),
						extra.map(([k]) => h('td', {}, (k === 'weight' ? qtyText(m.weight) : m[k]) ?? '')),
						h('td', { class: 'clo-hint' }, (m.askedOf || []).join(', ')),
						h('td', {}, (m.orderedOn || []).join(', ')))))),
			h('div', { class: 'clo-toolbar', style: 'margin-top:8px' },
				h('button', { onclick: leaving(() => purEditMaterial(null)) }, '+ Add line'),
				h('button', { onclick: () => { T.pasting = !T.pasting; render() } }, 'Paste from a spreadsheet'),
				h('button', { disabled: T.sel.length === 0, onclick: () => { T.rfq = { supplierIds: [], shipTo: 'shop', shipAddress: d.shopAddress, needBy: '', note: '', remember: true, others: false }; render() } }, `Ask for a quote (${T.sel.length})`),
				d.kind === 'quote' ? h('span', { class: 'clo-hint' }, 'POs are made once the quote is won.') : h('button', { disabled: T.sel.length === 0, onclick: () => leavePanel() && purNewPo(d.materials.filter((m) => T.sel.includes(m.id)).map((m) => ({ materialId: m.id, description: m.description, qty: qtyText(m.qty), unit: m.unit || 'ea', price: '' })), null, null) }, `New PO from ticked lines (${T.sel.length})`),
				d.kind === 'quote' ? null : h('button', { class: 'primary', onclick: () => leavePanel() && purNewPo([{ description: '', qty: '', unit: 'ea', price: '' }], null, null) }, '+ New PO')),
			T.pasting ? h('div', { class: 'clo-field' },
				h('label', { for: 'clo-pur-paste' }, 'Paste lines: shape, size, grade, length, qty, unit, weight, parts, note (columns copied from a spreadsheet, or commas)'),
				h('textarea', { id: 'clo-pur-paste', 'data-spell': 'off', rows: 5, oninput: (e) => { T.paste = e.target.value } }, T.paste || ''),
				h('div', { class: 'clo-actions' }, h('button', {
					class: 'primary', disabled: state.saving,
					onclick: async () => {
						state.saving = true; render()
						const r = await api('POST', '/office-materials-paste', { jobId: Number(T.jobId), text: T.paste || '' })
						state.saving = false
						T.msg = r.data ? `Added ${r.data.added || 0} line(s).` : ''
						T.err = r.data && r.data.errors && r.data.errors.length ? r.data.errors.join(' ') : (r.ok ? '' : 'That didn’t work.')
						if (r.ok) { T.paste = ''; T.pasting = false }
						await purLoadJob()
					},
				}, 'Add these lines'))) : null,
			T.rfq ? purRfqForm() : null,
			h('h3', { style: 'margin-top:24px' }, 'Quote requests'),
			d.rfqs.length === 0 ? h('p', { class: 'clo-hint' }, 'None yet. Tick material lines and press “Ask for a quote”.') : table([
				['Date', (r) => fmtDay(new Date(r.createdAt * 1000).toLocaleDateString('en-CA'))],
				['Supplier', (r) => r.supplierName || ''],
				['Lines', (r) => String(r.lineList.length)],
				['Needed by', (r) => fmtDay(r.needBy)],
				['File', (r) => [h('a', { class: 'clo-back', href: OC.generateUrl(`/apps/crewledger/rfq/${r.id}/pdf`), target: '_blank', rel: 'noopener', onclick: (e) => e.stopPropagation() }, 'PDF'), ' · ',
					h('a', { class: 'clo-back', href: OC.generateUrl('/apps/crewledger/rfq/' + r.id), target: '_blank', rel: 'noopener', onclick: (e) => e.stopPropagation() }, '.odt')]],
				['Emailed', (r) => mailedCell(r.emails)],
				['', (r) => h('button', { onclick: (e) => { e.stopPropagation(); if (leavePanel()) mailOpen([{ kind: 'rfq', id: r.id }]) } }, 'Email')],
				['', (r) => d.kind === 'quote' ? '' : h('button', { onclick: (e) => { e.stopPropagation(); if (leavePanel()) purNewPo(r.lineList.map((l) => ({ materialId: l.materialId, description: [l.material, l.length ? '× ' + l.length : '', l.note ? '— ' + l.note : ''].filter(Boolean).join(' '), qty: l.qty, unit: l.unit || 'ea', price: '' })), r.supplierId, r.id, r) } }, 'Make PO from this')],
			], d.rfqs, () => {}),
			d.kind === 'quote' ? null : [h('h3', { style: 'margin-top:24px' }, 'Purchase orders'), purPoTable(d.pos)],
		]
	}

	// --- the list and the estimate; supplier types (06; 0.8.3) ----------------------------------------
	const typeName = (id) => ((PU().types || []).find((t) => t.id === id) || { name: '' }).name
	function purFlag(m) {
		if (!m.estFlag) return null
		return h('div', { class: 'clo-warn', onclick: (e) => e.stopPropagation() }, m.estFlag, ' ', h('button', { onclick: async () => { await api('POST', '/office-material-seen', { id: m.id }); await purLoadJob() } }, 'OK, seen'))
	}
	function purTypeSelect(m) {
		return h('select', { class: 'clo-type', 'aria-label': 'Supplier type for ' + m.description, onchange: async (e) => {
			const r = await api('POST', '/office-material', { data: { id: m.id, type: e.target.value } })
			if (!r.ok) PU().err = errsOf(r, 'Could not save.').join(' ')
			await purLoadJob()
		} }, h('option', { value: '' }, '–'), (PU().types || []).map((t) => h('option', { value: t.id, selected: t.id === m.type }, t.name)))
	}
	/** One button per type on the list: ticks its lines, those already on a PO left out. */
	function purTypeButtons() {
		const T = PU()
		const free = T.data.materials.filter((m) => !m.orderedOn.length)
		const kinds = (T.types || []).map((t) => t.id).filter((t) => free.some((m) => m.type === t))
		if (free.some((m) => !m.type)) kinds.push(null)
		if (!free.length || (kinds.length === 1 && kinds[0] === null)) return null
		return h('div', { class: 'clo-toolbar', role: 'group', 'aria-label': 'Tick lines by supplier type' }, h('span', { class: 'clo-hint' }, 'Tick by type:'), kinds.map((t) => {
			const ids = free.filter((m) => (m.type || null) === t).map((m) => m.id)
			const on = T.sel.length === ids.length && ids.every((id) => T.sel.includes(id))
			return h('button', { class: on ? 'primary' : '', 'aria-pressed': on ? 'true' : 'false', onclick: () => { T.sel = on ? [] : ids; render() } }, `${t ? typeName(t) : 'No type'} (${ids.length})`)
		}))
	}
	function purEstimate() {
		const T = PU()
		const e = T.data.estimate
		const X = T.est
		const post = async (path, body, msg) => {
			state.saving = true; T.err = ''; render()
			const r = await api('POST', path, { jobId: Number(T.jobId), ...body })
			state.saving = false
			if (r.ok) T.msg = msg ? msg(r.data) : ''
			await purLoadJob()
			if (!r.ok) { T.err = errsOf(r, 'That didn’t work.').join(' '); render() }
			return r
		}
		const pick = e.canPick ? h('button', { disabled: state.saving, onclick: async () => {
			if (X.files) { X.files = null; render(); return }
			const r = await api('POST', '/office-estimate/file', { jobId: Number(T.jobId) })
			X.files = r.ok ? r.data.files : []
			render()
		} }, e.file ? 'Use another file' : 'Pick the estimate') : null
		const files = X.files ? h('div', { class: 'clo-field' }, h('span', {}, 'Which spreadsheet is the estimate?'),
			X.files.length ? X.files.map((f) => h('button', { disabled: state.saving || f.lines === 0, onclick: () => { X.files = null; post('/office-estimate/file', { fileId: f.id }) } }, `${f.name} (${f.lines ? f.lines + ' lines to buy' : 'nothing to buy found'})`)) : h('p', { class: 'clo-hint' }, 'No .ods in the job’s folder.')) : null
		const notes = e.notes.map((n) => h('p', { class: 'clo-hint' }, n))
		const again = e.skipped ? h('button', { disabled: state.saving, onclick: () => post('/office-estimate/again', {}) }, `Show the ${e.skipped} left out`) : null
		if (!e.changes.length) {
			const say = e.state === 'current' ? `Up to date with “${e.file.name}”.` : e.state === 'none' && !e.notes.length ? 'No estimate (.ods) with lines to buy was found in the job’s folder.' : ''
			if (T.data.kind === 'overhead') return null
			return h('div', { class: 'clo-est' }, say ? h('span', { class: 'clo-hint' }, say) : null, notes, h('div', { class: 'clo-actions' }, e.file ? h('button', { disabled: state.saving, onclick: () => purLoadJob() }, 'Check again') : null, pick, again), files)
		}
		const first = e.state === 'new'
		const able = e.changes.filter((c) => !c.onPo.length)
		const taken = able.filter((c) => !X.off[c.id])
		const tick = (c) => (c.onPo.length ? h('span', { class: 'clo-hint' }, 'stays') : h('input', { type: 'checkbox', 'aria-label': 'Take ' + c.what, checked: !X.off[c.id], onchange: () => { X.off[c.id] = !X.off[c.id]; render() } }))
		const rows = (kind, title, what) => {
			const l = e.changes.filter((c) => c.kind === kind)
			return l.length ? [h('h4', {}, `${title} (${l.length})`), h('table', { class: 'clo-table' }, h('tbody', {}, l.map((c) => h('tr', {}, h('td', { style: 'width:44px' }, tick(c)), h('td', {}, c.what, c.info ? h('div', { class: 'clo-hint' }, c.info) : null), h('td', {}, what(c))))))] : null
		}
		return h('div', { class: 'clo-est changed' },
			h('p', {}, h('strong', {}, first ? `“${e.file.name}” has ${e.changes.length} lines to buy` : `“${e.file.name}” has changed`), e.units ? `, for ${qtyText(e.units)} unit${e.units === 1 ? '' : 's'}` : '', first ? '.' : '. The list below stays as it is until you press Update.'),
			notes,
			rows('new', first ? 'To add' : 'New', (c) => [h('strong', {}, c.qty), c.type ? h('div', { class: 'clo-hint' }, typeName(c.type)) : h('div', { class: 'clo-warn' }, 'no supplier type')]),
			rows('changed', 'Different', (c) => [c.fields.map((f) => h('div', {}, `${f.field}: ${f.from || 'empty'} → `, h('strong', {}, f.to || 'empty'), f.here !== null ? h('span', { class: 'clo-warn' }, ` (changed here to ${f.here || 'empty'})`) : null)), c.onPo.length ? h('div', { class: 'clo-warn' }, 'On PO ' + c.onPo.join(', ') + ': the line stays and gets a flag') : null]),
			rows('gone', 'No longer in the estimate', (c) => (c.onPo.length ? h('span', { class: 'clo-warn' }, 'On PO ' + c.onPo.join(', ') + ': the line stays and gets a flag') : 'comes off the list')),
			h('div', { class: 'clo-actions' },
				h('button', { class: 'primary', disabled: state.saving, onclick: () => post('/office-estimate/apply', { etag: e.etag, take: taken.map((c) => c.id) }, (d) => [d.added ? `${d.added} added` : '', d.changed ? `${d.changed} updated` : '', d.removed ? `${d.removed} taken off` : '', d.flagged ? `${d.flagged} flagged` : ''].filter(Boolean).join(', ') || 'Nothing changed in the list') }, state.saving ? 'Updating…' : first ? `Add these lines (${taken.length})` : `Update the list (${taken.length + e.changes.length - able.length})`),
				pick, again),
			taken.length < able.length ? h('p', { class: 'clo-hint' }, 'Unticked ones are left as they are here, and aren’t offered again until the estimate changes them.') : null,
			files)
	}
	function purTypesEditor() {
		const T = PU()
		const E = T.tedit
		return h('details', { class: 'clo-chat', open: !!E, ontoggle: (e) => { if (e.target.open && !T.tedit) { T.tedit = { list: (T.types || []).map((t) => ({ ...t })).concat([{ name: '' }]), err: [] }; render() } else if (!e.target.open && T.tedit) T.tedit = null } },
			h('summary', {}, 'Types of supplier'),
			E ? [h('p', { class: 'clo-hint' }, 'Used on material lines and suppliers, for every company. Change a name, empty one to take it off (only when nothing uses it), or add one at the end.'),
				E.list.map((t, i) => h('div', { class: 'clo-field' }, h('input', { 'aria-label': 'Type ' + (i + 1), value: t.name, oninput: (e) => { t.name = e.target.value } }))),
				E.err.length ? h('div', { class: 'clo-err', role: 'alert' }, E.err.map((x) => h('div', {}, x))) : null,
				h('div', { class: 'clo-actions' }, h('button', { onclick: () => { E.list.push({ name: '' }); render() } }, '+ Type'),
					h('button', { class: 'primary', disabled: state.saving, onclick: async () => {
						const r = await api('POST', '/office-supplier-types', { types: E.list })
						if (!r.ok) { E.err = errsOf(r, 'Could not save.'); render(); return }
						T.types = r.data.types; T.tedit = null; T.msg = 'Supplier types saved.'
						await purLoadSuppliers()
					} }, 'Save types'))] : null)
	}

	function purRfqForm() {
		const T = PU()
		const R = T.rfq
		const d = T.data
		const kinds = [...new Set(d.materials.filter((m) => T.sel.includes(m.id)).map((m) => m.type).filter(Boolean))]
		const fit = d.suppliers.filter((x) => x.types.some((t) => kinds.includes(t)))
		const shown = R.others || !fit.length ? d.suppliers : d.suppliers.filter((x) => fit.includes(x) || R.supplierIds.includes(x.id))
		const make = async (email) => {
			state.saving = true; render()
			const r = await api('POST', '/office-rfq', { data: { jobId: Number(T.jobId), supplierIds: R.supplierIds, materialIds: T.sel, remember: R.remember, shipTo: R.shipTo, shipAddress: R.shipAddress, needBy: R.needBy, note: R.note } })
			state.saving = false
			const made = (r.data && r.data.rfqs) || []
			T.msg = made.length ? `Made ${made.length} quote request(s): ` + made.map((x) => x.filePath).join('; ') : ''
			T.err = r.data && r.data.errors && r.data.errors.length ? r.data.errors.join(' ') : ''
			if (made.length) { T.rfq = null; T.sel = [] }
			await purLoadJob()
			if (email && made.length && leavePanel()) mailOpen(made.map((x) => ({ kind: 'rfq', id: x.id })))
		}
		return h('div', { class: 'clo-chat' },
			h('h4', {}, `Quote request for ${T.sel.length} line(s)`),
			d.suppliers.length === 0 ? h('p', { class: 'clo-warn' }, 'No suppliers are ticked for this company yet. Add them under Purchasing › Suppliers.') : null,
			h('div', { class: 'clo-field' }, h('span', {}, 'Ask these suppliers (one request each)' + (kinds.length ? ': ' + kinds.map(typeName).join(', ') : '')),
				fit.length === 0 && d.suppliers.length ? h('p', { class: 'clo-hint' }, 'No supplier is marked for this yet. Pick from all of them; the tick below remembers it for next time.') : null,
				shown.map((x) => h('label', { class: 'clo-check' }, h('input', { type: 'checkbox', checked: R.supplierIds.includes(x.id), onchange: () => { R.supplierIds = R.supplierIds.includes(x.id) ? R.supplierIds.filter((y) => y !== x.id) : R.supplierIds.concat([x.id]); render() } }), ' ', x.name)),
				fit.length && fit.length < d.suppliers.length ? h('button', { style: 'align-self:flex-start', onclick: () => { R.others = !R.others; render() } }, R.others ? 'Only the ones that fit' : `Show the other ${d.suppliers.length - fit.length}`) : null,
				kinds.length > 1 ? h('p', { class: 'clo-warn' }, 'The ticked lines are of more than one type. Each supplier gets all of them.') : null),
			kinds.length === 1 && R.supplierIds.some((id) => !fit.some((x) => x.id === id)) ? h('label', { class: 'clo-check' }, h('input', { type: 'checkbox', checked: R.remember, onchange: (e) => { R.remember = e.target.checked } }), ` Remember that they do ${typeName(kinds[0]).toLowerCase()}`) : null,
			h('div', { class: 'clo-field' }, h('label', { for: 'clo-rfq-ship' }, 'Ship to'),
				h('select', { id: 'clo-rfq-ship', onchange: (e) => { R.shipTo = e.target.value; R.shipAddress = R.shipTo === 'site' ? d.siteAddress : R.shipTo === 'shop' ? d.shopAddress : ''; render() } },
					Object.entries(SHIP).map(([k, l]) => h('option', { value: k, selected: R.shipTo === k }, l)))),
			h('div', { class: 'clo-field' }, h('label', { for: 'clo-rfq-addr' }, 'Address'), h('textarea', { id: 'clo-rfq-addr', 'data-spell': 'off', rows: 3, oninput: (e) => { R.shipAddress = e.target.value } }, R.shipAddress || '')),
			h('div', { class: 'clo-field' }, h('label', { for: 'clo-rfq-need' }, 'Needed by'), h('input', { id: 'clo-rfq-need', type: 'date', value: R.needBy, oninput: (e) => { R.needBy = e.target.value } })),
			h('div', { class: 'clo-field' }, h('label', { for: 'clo-rfq-note' }, 'Note to the supplier'), h('textarea', { id: 'clo-rfq-note', rows: 2, oninput: (e) => { R.note = e.target.value } }, R.note || '')),
			h('p', { class: 'clo-hint' }, 'CrewLedger makes a PDF and an editable .odt for each supplier, filed with the job’s papers (office folder › Purchasing). You see each email before it goes.'),
			h('div', { class: 'clo-actions' },
				h('button', { class: 'primary', disabled: state.saving || R.supplierIds.length === 0, onclick: () => make(true) }, state.saving ? 'Making…' : 'Make and email'),
				h('button', { disabled: state.saving || R.supplierIds.length === 0, onclick: () => make(false) }, 'Make only'),
				h('button', { onclick: () => { T.rfq = null; render() } }, 'Cancel')))
	}

	function purPoTable(rows) {
		return table([
			['PO', (p) => h('strong', {}, p.number)],
			['Supplier', (p) => p.supplierName || ''],
			['Job', (p) => jobLink(p.jobId, p.jobLabel)],
			['Date', (p) => fmtDay(p.poDate)],
			['Status', (p) => PO_STATUS[p.status] + (p.status === 'open' && p.allReceived ? ' · all in' : '')],
			['Total', (p) => [money2(p.total), p.priceMissing ? h('div', { class: 'clo-hint' }, 'some lines without a price') : null]],
			['Invoiced', (p) => [money2(p.invoiced), p.flag ? h('div', { class: 'clo-warn' }, flagText(p)) : null]],
			['PDF', (p) => (p.pdfs.length ? h('a', { class: 'clo-back', href: OC.generateUrl(`/apps/crewledger/po/${p.id}/pdf`), target: '_blank', rel: 'noopener', onclick: (e) => e.stopPropagation() }, 'Open') : h('span', { class: 'clo-hint' }, 'not made'))],
			['Emailed', (p) => mailedCell(p.emails)],
		], rows, leaving((p) => purOpenPo(p.id)), state.editing === 'po' && PU().po ? PU().po.id : null)
	}

	function purPosView() {
		const T = PU()
		if (T.pos === null) { purLoadPos(); return [h('p', {}, 'Loading…')] }
		const f = T.pf
		const set = (k) => (e) => { f[k] = e.target.value; purLoadPos() }
		if (T.suppliers === null) purLoadSuppliers()
		return [
			h('div', { class: 'clo-toolbar' },
				h('select', { 'aria-label': 'Company', onchange: set('company') }, h('option', { value: '' }, 'All companies'),
					state.data.companies.map((c) => h('option', { value: String(c.id), selected: f.company === String(c.id) }, c.code))),
				h('select', { 'aria-label': 'Status', onchange: set('status') },
					[['open', 'Open'], ['closed', 'Closed'], ['cancelled', 'Cancelled'], ['all', 'All']].map(([k, l]) => h('option', { value: k, selected: f.status === k }, l))),
				h('select', { 'aria-label': 'Supplier', onchange: set('supplier') }, h('option', { value: '' }, 'Any supplier'),
					(T.suppliers || []).map((s) => h('option', { value: String(s.id), selected: f.supplier === String(s.id) }, s.name))),
				h('input', { 'aria-label': 'Search POs', placeholder: 'PO, job, supplier, quote #', value: f.q, oninput: (e) => { f.q = e.target.value; clearTimeout(rTimer); rTimer = setTimeout(purLoadPos, 300) } })),
			h('p', { class: 'clo-hint' }, `${T.pos.length} shown · ordered ${money2(T.pos.reduce((a, p) => a + Number(p.total || 0), 0))} · invoiced ${money2(T.pos.reduce((a, p) => a + Number(p.invoiced || 0), 0))}. New POs are made from a job (By job).`),
			purPoTable(T.pos),
		]
	}

	function purSuppliersView() {
		const T = PU()
		if (T.suppliers === null) { purLoadSuppliers(); return [h('p', {}, 'Loading…')] }
		const I = T.imp
		const buys = (s) => Object.entries(s.buysFor || {}).map(([cid, acct]) => companyName(Number(cid)) + (acct ? ' #' + acct : '')
			+ (Object.prototype.hasOwnProperty.call(s.termsFor || {}, cid) ? ' (terms' + (s.termsFor[cid] ? ': ' + s.termsFor[cid] : '') + ')' : '')).join(', ')
		return [
			h('div', { class: 'clo-toolbar' },
				h('input', { 'aria-label': 'Search suppliers', placeholder: 'Name, contact, phone', value: T.sq || '', oninput: (e) => { T.sq = e.target.value; render() } }),
				h('select', { 'aria-label': 'Supplier type', onchange: (e) => { T.stype = e.target.value; render() } }, h('option', { value: '' }, 'All types'), (T.types || []).map((t) => h('option', { value: t.id, selected: T.stype === t.id }, t.name)), h('option', { value: '-', selected: T.stype === '-' }, 'Not set')),
				h('button', { class: 'primary', onclick: leaving(() => purEditSupplier(null)) }, '+ Add supplier')),
			h('p', { class: 'clo-hint' }, 'One list for every company. Tick the companies that buy from each supplier; a supplier that won’t ship to a company just isn’t ticked for it (say why in the notes). Suppliers are never removed, only marked not active.'),
			table([
				['Name', (s) => h('strong', {}, s.name)],
				['Contact', (s) => s.contact || ''],
				['Sells', (s) => s.types.map(typeName).join(', ') || h('span', { class: 'clo-hint' }, 'not set')],
				['Phone', (s) => s.phone || ''],
				['Email', (s) => s.email || ''],
				['Buys here', (s) => buys(s) || h('span', { class: 'clo-warn' }, 'no company ticked')],
				['', (s) => (s.active ? '' : 'not active')],
			], T.suppliers.filter((s) => !T.stype || (T.stype === '-' ? !s.types.length : s.types.includes(T.stype))).filter((s) => !T.sq || [s.name, s.contact, s.phone, s.email].concat(s.aliases || []).some((v) => v && v.toLowerCase().includes(T.sq.toLowerCase()))), leaving(purEditSupplier), state.editing === 'supplier' && state.draft ? state.draft.id : null),
			purTypesEditor(),
			h('h3', { style: 'margin-top:24px' }, 'Load suppliers from a spreadsheet'),
			h('p', { class: 'clo-hint' }, 'A .csv, .ods or .xlsx with a heading row: Name (or Supplier / Vendor), and any of Contact, Email, Phone, Address (or Street, City, State, Zip), Account number, Notes. A QuickBooks vendor list works. Suppliers already on the list only get empty fields filled in, unless you tick Overwrite.'),
			h('input', { type: 'file', accept: '.csv,.ods,.xlsx,.txt,text/csv', 'aria-label': 'Supplier spreadsheet', onchange: (e) => { I.file = e.target.files[0] || null; I.result = null; render() } }),
			h('div', { class: 'clo-field' }, h('span', {}, 'These suppliers sell to'),
				state.data.companies.map((c) => h('label', { class: 'clo-check' }, h('input', { type: 'checkbox', checked: I.companyIds.includes(c.id), onchange: () => { I.companyIds = I.companyIds.includes(c.id) ? I.companyIds.filter((x) => x !== c.id) : I.companyIds.concat([c.id]); render() } }), ' ', `${c.code} · ${c.name}`))),
			h('label', { class: 'clo-check' }, h('input', { type: 'checkbox', checked: !!I.overwrite, onchange: (e) => { I.overwrite = e.target.checked } }), ' Overwrite what’s already on the list with the sheet’s values'),
			h('div', { class: 'clo-actions' }, h('button', {
				class: 'primary', disabled: !I.file || I.companyIds.length === 0 || state.saving,
				onclick: async () => {
					state.saving = true; render()
					const token = await uploadFile(I.file)
					const r = token ? await api('POST', '/office-supplier-import', { token, companyIds: I.companyIds, overwrite: !!I.overwrite }) : { ok: false, data: { errors: ['The file didn’t upload.'] } }
					state.saving = false
					I.result = r.data || { errors: ['That didn’t work.'] }
					await purLoadSuppliers()
				},
			}, state.saving ? 'Loading…' : 'Load suppliers')),
			I.result ? h('div', { class: 'clo-result', role: 'status' },
				I.result.added !== undefined ? h('p', {}, h('strong', {}, `Added ${I.result.added}, filled in ${I.result.filled}, unchanged ${I.result.unchanged}.`)) : null,
				(I.result.errors || []).length ? h('div', { class: 'clo-err' }, I.result.errors.map((e) => h('div', {}, e))) : null,
				(I.result.notes || []).length ? h('div', { class: 'clo-note' }, I.result.notes.map((e) => h('div', {}, e))) : null) : null,
		]
	}

	// --- panels ------------------------------------------------------------------------------------
	function purEditMaterial(m) {
		state.editing = 'material'
		state.errors = []
		state.notes = []
		state.draft = m ? { ...m, qty: qtyText(m.qty), weight: qtyText(m.weight) } : { jobId: Number(PU().jobId), unit: 'ea' }
		render()
	}
	function materialPanel() {
		const d = state.draft
		const f = (k, label, hint) => field([k, label, 'text', hint])
		return h('aside', { class: 'clo-panel', 'aria-label': 'Material line' },
			h('h3', {}, d.id ? 'Material line' : 'New material line'),
			d.estSrc ? h('div', { class: 'clo-note' }, h('p', {}, 'From the estimate: ' + (d.estText || '')), d.estInfo ? h('p', { class: 'clo-hint' }, 'Its notes, for the office only: ' + d.estInfo) : null,
				h('p', { class: 'clo-hint' }, 'What you change here stays until the estimate changes that same thing.')) : null,
			d.item || d.estSrc === 'cost' || d.estSrc === 'hardware' ? field(['item', 'Item, as suppliers see it', 'textarea']) : null,
			f('shape', 'Shape', 'e.g. W, HSS, angle, plate, round bar, sheet'),
			f('size', 'Size or stock size', 'e.g. 8x31, 4x4x1/4, 2" dia'),
			f('grade', 'Grade', 'e.g. A992, A36, 6061-T6, 304'),
			f('length', 'Length', 'e.g. 20\', 240", 4x8'),
			f('qty', 'Quantity'),
			f('unit', 'Unit', 'ea, ft, lb, sheet…'),
			field(['type', 'Supplier type', 'select', [['', 'Not set']].concat((PU().types || []).map((t) => [t.id, t.name]))]),
			f('weight', 'Weight (lb)', 'Optional'),
			f('parts', 'Part count', 'Machining: how many parts from this stock'),
			field(['note', 'Note', 'textarea']),
			state.errors.length ? h('div', { class: 'clo-err', role: 'alert' }, state.errors.map((e) => h('div', {}, e))) : null,
			h('div', { class: 'clo-actions' },
				h('button', {
					class: 'primary', disabled: state.saving,
					onclick: async () => {
						state.saving = true; render()
						const r = await api('POST', '/office-material', { data: d })
						state.saving = false
						if (!r.ok) { state.errors = errsOf(r, 'Could not save.'); render(); return }
						state.flash = 'Saved'
						if (d.id) state.editing = null
						else state.draft = { jobId: d.jobId, unit: d.unit || 'ea' }
						await purLoadJob()
						setTimeout(() => { state.flash = ''; render() }, 1500)
					},
				}, state.saving ? 'Saving…' : (d.id ? 'Save' : 'Add and start another')),
				d.id ? h('button', {
					onclick: async () => {
						if (!confirm('Take this line off the material list? It stays in the log.')) return
						const r = await api('POST', '/office-material-remove', { id: d.id })
						if (!r.ok) { state.errors = errsOf(r, 'That didn’t work.'); render(); return }
						state.editing = null
						await purLoadJob()
					},
				}, 'Remove') : null,
				h('button', { onclick: closePanel }, d.id ? 'Close' : 'Done')))
	}

	function purEditSupplier(s) {
		state.editing = 'supplier'
		state.errors = []
		state.notes = []
		state.draft = s ? { ...s, buysFor: { ...(s.buysFor || {}) }, termsFor: { ...(s.termsFor || {}) } } : { active: true, buysFor: {}, termsFor: {}, types: [] }
		render()
	}
	function supplierPanel() {
		const d = state.draft
		return h('aside', { class: 'clo-panel', 'aria-label': 'Supplier' },
			h('h3', {}, d.id ? d.name : 'New supplier'),
			field(['name', 'Name', 'text']),
			d.id ? h('div', { class: 'clo-field clo-aka' }, h('h4', {}, 'Also known as'),
				(d.aliases || []).length ? d.aliases.map((n) => h('div', {}, n, ' ', h('button', { type: 'button', 'aria-label': 'Take off ' + n, disabled: state.saving, onclick: async () => {
					const r = await api('POST', '/office-supplier-name-remove', { supplierId: d.id, name: n })
					if (!r.ok) { state.errors = errsOf(r, 'That didn’t work.'); render(); return }
					freshDraft({ aliases: r.data.supplier.aliases })
					await purLoadSuppliers()
				} }, '✕'))) : h('span', { class: 'clo-hint' }, 'No other names yet.')) : null,
			field(['contact', 'Contact', 'text', 'Who you deal with there']),
			field(['email', 'Email', 'text']),
			field(['phone', 'Phone', 'text']),
			field(['address', 'Address', 'textarea']),
			h('div', { class: 'clo-field' }, h('span', {}, 'What they sell or do'),
				(PU().types || []).map((t) => h('label', { class: 'clo-check' }, h('input', { type: 'checkbox', checked: (d.types || []).includes(t.id), onchange: (e) => { d.types = e.target.checked ? (d.types || []).concat([t.id]) : d.types.filter((x) => x !== t.id) } }), ' ', t.name))),
			h('div', { class: 'clo-field' }, h('span', {}, 'Which companies buy here, and their account number'),
				state.data.companies.map((c) => {
					const k = String(c.id)
					const on = Object.prototype.hasOwnProperty.call(d.buysFor, k)
					return h('div', { style: 'display:flex;gap:8px;align-items:center;flex-wrap:wrap' },
						h('label', { class: 'clo-check' }, h('input', { type: 'checkbox', checked: on, onchange: () => { if (on) { delete d.buysFor[k]; delete d.termsFor[k] } else d.buysFor[k] = ''; render() } }), ' ', c.code),
						on ? h('input', { 'aria-label': c.code + ' account number', placeholder: 'Account number', value: d.buysFor[k] || '', oninput: (e) => { d.buysFor[k] = e.target.value } }) : null,
						// 0.7.3: we have terms here (bought on account, invoiced later): the phone offers "Invoiced"
						on ? h('label', { class: 'clo-check', style: 'white-space:nowrap' }, h('input', { type: 'checkbox', checked: Object.prototype.hasOwnProperty.call(d.termsFor, k), onchange: (e) => { if (e.target.checked) d.termsFor[k] = ''; else delete d.termsFor[k]; render() } }), ' We have terms') : null,
						on && Object.prototype.hasOwnProperty.call(d.termsFor, k) ? h('input', { 'aria-label': c.code + ' terms', placeholder: 'e.g. Net 30', style: 'width:110px', value: d.termsFor[k] || '', oninput: (e) => { d.termsFor[k] = e.target.value } }) : null)
				})),
			field(['notes', 'Notes', 'textarea', 'e.g. won’t ship to one company, minimum order, cut charges']),
			field(['active', 'Active (shown when picking a supplier)', 'check']),
			state.errors.length ? h('div', { class: 'clo-err', role: 'alert' }, state.errors.map((e) => h('div', {}, e))) : null,
			h('div', { class: 'clo-actions' },
				h('button', {
					class: 'primary', disabled: state.saving,
					onclick: async () => {
						state.saving = true; render()
						const r = await api('POST', '/office-supplier', { data: d })
						state.saving = false
						if (!r.ok) { state.errors = errsOf(r, 'Could not save.'); render(); return }
						state.editing = null
						state.flash = 'Saved ' + r.data.supplier.name
						await purLoadSuppliers()
						setTimeout(() => { state.flash = ''; render() }, 2000)
					},
				}, state.saving ? 'Saving…' : 'Save'),
				h('button', { onclick: closePanel }, 'Cancel')))
	}

	function purNewPo(lines, supplierId, rfqId, rfq) {
		const T = PU()
		const d = T.data
		const shipTo = rfq ? rfq.shipTo || 'shop' : 'shop'
		T.po = { jobId: Number(T.jobId), supplierId: supplierId || '', rfqId: rfqId || null, shipTo, shipAddress: rfq ? rfq.shipAddress : (d ? d.shopAddress : ''), poDate: today(), needBy: rfq ? rfq.needBy || '' : '', supplierQuote: '', note: '', lines, status: 'open', suppliersForJob: d ? d.suppliers : [] }
		T.recv = {}
		state.draft = T.po
		state.editing = 'po'
		state.errors = []
		state.notes = []
		render()
	}
	async function purOpenPo(id) {
		const T = PU()
		const r = await api('GET', '/office-po/' + id)
		if (!r.ok) { T.err = errsOf(r, 'Couldn’t open the PO.').join(' '); render(); return }
		const po = r.data.po
		let sups = T.data && String(T.data.materials && T.jobId) === String(po.jobId) ? T.data.suppliers : null
		if (!sups) {
			if (T.suppliers === null) { const s = await api('GET', '/office-suppliers'); T.suppliers = s.ok ? s.data.suppliers : [] }
			sups = T.suppliers.filter((s) => Object.prototype.hasOwnProperty.call(s.buysFor || {}, String(po.companyId)))
		}
		T.po = { ...po, lines: po.lines.map((l) => ({ ...l, price: l.price ?? '' })), suppliersForJob: sups }
		T.recv = { on: today(), note: '', files: [] }
		state.draft = T.po
		state.editing = 'po'
		state.errors = []
		state.notes = []
		render()
	}
	async function purAfterPo(po, msg) {
		const T = PU()
		const keep = T.po.suppliersForJob
		T.po = { ...po, lines: po.lines.map((l) => ({ ...l, price: l.price ?? '' })), suppliersForJob: keep }
		state.draft = T.po
		state.flash = msg
		if (T.view === 'job' && T.jobId) await purLoadJob()
		else if (T.view === 'pos') await purLoadPos()
		else render()
		setTimeout(() => { state.flash = ''; render() }, 2500)
	}

	function poPanel() {
		const T = PU()
		const p = T.po
		const open = !p.id || p.status === 'open'
		const lineTotal = (l) => (l.qty !== '' && l.price !== '' && !isNaN(Number(l.qty)) && !isNaN(Number(l.price)) ? Math.round(Number(l.qty) * Number(l.price) * 100) / 100 : null)
		const total = p.lines.reduce((a, l) => a + (lineTotal(l) || 0), 0)
		const inp = (obj, k, label, type = 'text', extra = {}) => h('input', Object.assign({ type, 'aria-label': label, value: obj[k] ?? '', disabled: !open, oninput: (e) => { obj[k] = e.target.value; if (k === 'qty' || k === 'price') { const el = document.getElementById('clo-po-total'); if (el) el.textContent = money2(p.lines.reduce((a, x) => a + (lineTotal(x) || 0), 0)) } } }, extra))
		const poBody = () => ({ id: p.id, jobId: p.jobId, supplierId: p.supplierId ? Number(p.supplierId) : null, rfqId: p.rfqId, shipTo: p.shipTo, shipAddress: p.shipAddress, poDate: p.poDate, needBy: p.needBy, supplierQuote: p.supplierQuote, note: p.note,
				lines: p.lines.map((l) => ({ id: l.id, materialId: l.materialId, description: l.description, qty: l.qty, unit: l.unit, price: l.price })) })
		const savePo = async () => {
			state.saving = true; state.errors = []; render()
			const r = await api('POST', '/office-po', { data: poBody() })
			state.saving = false
			if (!r.ok) { state.errors = errsOf(r, 'Could not save the PO.'); render(); return null }
			await purAfterPo(r.data.po, (p.id ? 'Saved ' : 'Made PO ') + r.data.po.number)
			return r.data.po
		}
		// What the PO held when it was opened or last saved, so an email doesn't save an unchanged PO.
		if (T.poOf !== p) { T.poOf = p; T.poWas = JSON.stringify(poBody()) }
		// These buttons read the PO again, which would drop what is typed on it. One question, with the button's own if it has one.
		const poAsk = (ask) => {
			const text = [ask, open && JSON.stringify(poBody()) !== T.poWas ? 'The PO has changes that aren’t saved. They’ll be lost.' : ''].filter(Boolean).join('\n\n')
			return !text || window.confirm(text)
		}
		const act = async (path, body, msg) => {
			state.saving = true; state.errors = []; render()
			const r = await api('POST', path, body)
			state.saving = false
			if (!r.ok) { state.errors = errsOf(r, 'That didn’t work.'); render(); return null }
			if (r.data.po) await purAfterPo(r.data.po, msg)
			return r.data
		}
		const R = T.recv || {}
		return h('aside', { class: 'clo-panel', 'aria-label': 'Purchase order' },
			h('h3', {}, p.id ? `PO ${p.number} · ${PO_STATUS[p.status]}` : 'New PO'),
			p.id ? h('p', { class: 'clo-hint' }, jobLink(p.jobId, p.jobLabel)) : h('p', { class: 'clo-hint' }, 'The number is the job number and the next letter (e.g. 5100-A), given when you save.'),
			p.flag ? h('div', { class: 'clo-err' }, `${flagText(p)}: PO ${money2(p.total)}, invoiced ${money2(p.invoiced)} (flagged when off by more than 2% or $50).`) : null,
			h('div', { class: 'clo-field' }, h('label', { for: 'clo-po-sup' }, 'Supplier'),
				h('select', { id: 'clo-po-sup', disabled: !open, onchange: (e) => { p.supplierId = e.target.value } },
					h('option', { value: '' }, 'Pick a supplier…'),
					p.id && !p.suppliersForJob.some((s) => s.id === p.supplierId) ? h('option', { value: String(p.supplierId), selected: true }, p.supplierName) : null,
					p.suppliersForJob.map((s) => h('option', { value: String(s.id), selected: String(s.id) === String(p.supplierId) }, s.name))),
				p.suppliersForJob.length === 0 ? h('span', { class: 'clo-hint' }, 'No suppliers are ticked for this company yet (Purchasing › Suppliers).') : null),
			h('div', { class: 'clo-field' }, h('label', { for: 'clo-po-ship' }, 'Ship to'),
				h('select', { id: 'clo-po-ship', disabled: !open, onchange: (e) => { p.shipTo = e.target.value; const D = T.data; if (D && p.shipTo === 'shop') p.shipAddress = D.shopAddress; else if (D && p.shipTo === 'site') p.shipAddress = D.siteAddress; else if (p.shipTo === 'other') p.shipAddress = ''; render() } },
					Object.entries(SHIP).map(([k, l]) => h('option', { value: k, selected: p.shipTo === k }, l)))),
			h('div', { class: 'clo-field' }, h('label', { for: 'clo-po-addr' }, 'Ship-to address (printed on the PO)'),
				h('textarea', { id: 'clo-po-addr', 'data-spell': 'off', rows: 3, disabled: !open, oninput: (e) => { p.shipAddress = e.target.value } }, p.shipAddress || '')),
			h('div', { class: 'clo-field' }, h('label', { for: 'clo-po-date' }, 'PO date'), inp(p, 'poDate', 'PO date', 'date', { id: 'clo-po-date' })),
			h('div', { class: 'clo-field' }, h('label', { for: 'clo-po-need' }, 'Needed by'), inp(p, 'needBy', 'Needed by', 'date', { id: 'clo-po-need' })),
			h('div', { class: 'clo-field' }, h('label', { for: 'clo-po-quote' }, 'Supplier’s quote number'), inp(p, 'supplierQuote', 'Supplier’s quote number', 'text', { id: 'clo-po-quote' })),
			h('h4', {}, 'Lines'),
			p.lines.map((l, i) => h('div', { class: 'clo-poline' },
				h('textarea', { rows: 2, 'aria-label': 'Line ' + (i + 1) + ' description', placeholder: 'Material, size, grade, length', disabled: !open, oninput: (e) => { l.description = e.target.value } }, l.description || ''),
				h('div', { class: 'clo-poline-nums' },
					h('label', {}, 'Qty', inp(l, 'qty', 'Line ' + (i + 1) + ' quantity', 'text', { inputmode: 'decimal' })),
					h('label', {}, 'Unit', inp(l, 'unit', 'Line ' + (i + 1) + ' unit')),
					h('label', {}, 'Unit price $', inp(l, 'price', 'Line ' + (i + 1) + ' unit price', 'text', { inputmode: 'decimal' })),
					h('span', { class: 'clo-poline-amt' }, money2(lineTotal(l)))),
				h('div', { class: 'clo-hint' },
					p.id ? `${qtyText(l.received || 0)} of ${qtyText(l.qty)} received` : '',
					open && !(Number(l.received || 0) > 0) ? h('button', { style: 'margin-left:8px', 'aria-label': 'Remove line ' + (i + 1), onclick: () => { p.lines.splice(i, 1); render() } }, 'Remove line') : null))),
			open ? h('button', { onclick: () => { p.lines.push({ description: '', qty: '', unit: 'ea', price: '' }); render() } }, '+ Line') : null,
			h('p', {}, h('strong', {}, 'Total '), h('strong', { id: 'clo-po-total' }, money2(total)), h('span', { class: 'clo-hint' }, ' · freight can go on its own line')),
			field(['note', 'Note on the PO', 'textarea']),
			state.errors.length ? h('div', { class: 'clo-err', role: 'alert' }, state.errors.map((e) => h('div', {}, e))) : null,
			h('div', { class: 'clo-actions' },
				open ? h('button', { class: 'primary', disabled: state.saving, onclick: savePo }, state.saving ? 'Saving…' : (p.id ? 'Save' : 'Save PO')) : null,
				p.id ? h('button', {
					disabled: state.saving,
					onclick: async () => {
						const now = JSON.stringify(poBody())
						if (open && now !== T.poWas && !(await savePo())) return
						if (!formsSame() && !leavePanel()) return // a delivery being typed
						mailOpen([{ kind: 'po', id: p.id }])
					},
				}, 'Email to supplier') : null,
				p.id ? h('button', {
					disabled: state.saving,
					onclick: async () => {
						if (open && !(await savePo())) return
						const r = await act('/office-po-pdf', { id: p.id }, 'PDF made')
						if (r && r.file) PU().msg = 'PDF saved as ' + r.file.path + '.'
						render()
					},
				}, p.pdfs && p.pdfs.length ? 'Make the PDF again (keeps the old one)' : 'Make the PDF') : null,
				p.id && p.pdfs && p.pdfs.length ? h('a', { class: 'clo-back', href: OC.generateUrl(`/apps/crewledger/po/${p.id}/pdf`), target: '_blank', rel: 'noopener' }, 'Open PDF ↗') : null,
				h('button', { onclick: closePanel }, 'Close')),
			p.id && p.pdfs && p.pdfs.length > 1 ? h('p', { class: 'clo-hint' }, 'Earlier PDFs: ', p.pdfs.slice(0, -1).map((x, i) => h('a', { class: 'clo-back', href: OC.generateUrl(`/apps/crewledger/po/${p.id}/pdf?n=${i}`), target: '_blank', rel: 'noopener' }, x.name + ' '))) : null,
			p.id ? mailLog(p.emails) : null,
			p.id ? h('div', { class: 'clo-actions' },
				p.status === 'open' ? h('button', { disabled: state.saving, onclick: () => { if (poAsk('')) act('/office-po-status', { id: p.id, status: 'closed' }, 'Closed ' + p.number) } }, 'Close PO') : h('button', { disabled: state.saving, onclick: () => act('/office-po-status', { id: p.id, status: 'open' }, 'Reopened ' + p.number) }, 'Reopen'),
				p.status === 'open' ? h('button', { disabled: state.saving, onclick: () => { if (poAsk('Cancel PO ' + p.number + '? It stays on the list as cancelled.')) act('/office-po-status', { id: p.id, status: 'cancelled' }, 'Cancelled ' + p.number) } }, 'Cancel PO') : null) : null,
			// Receiving
			p.id && p.status === 'open' ? h('div', { class: 'clo-chat' },
				h('h4', {}, 'Material received'),
				p.lines.map((l) => h('div', { class: 'clo-field' },
					h('label', { for: 'clo-rcv-' + l.id }, `${l.description} (${qtyText(l.received)} of ${qtyText(l.qty)} ${l.unit || ''} in)`),
					h('div', { class: 'clo-rcv' },
						h('input', { id: 'clo-rcv-' + l.id, inputmode: 'decimal', placeholder: 'qty in now', value: (R.qty || {})[l.id] || '', oninput: (e) => { R.qty = R.qty || {}; R.qty[l.id] = e.target.value } }),
						Number(l.left) > 0 ? h('button', { onclick: () => { R.qty = R.qty || {}; R.qty[l.id] = l.left; render() } }, 'All ' + qtyText(l.left)) : null))),
				h('div', { class: 'clo-field' }, h('label', { for: 'clo-rcv-on' }, 'Received on'), h('input', { id: 'clo-rcv-on', type: 'date', value: R.on || today(), oninput: (e) => { R.on = e.target.value } })),
				h('div', { class: 'clo-field' }, h('label', { for: 'clo-rcv-slip' }, 'Packing slip (optional)'), h('input', { id: 'clo-rcv-slip', type: 'file', accept: 'image/*,application/pdf', multiple: true, onchange: (e) => { R.files = Array.from(e.target.files) } })),
				h('div', { class: 'clo-field' }, h('label', { for: 'clo-rcv-note' }, 'Note'), h('input', { id: 'clo-rcv-note', 'data-spell': 'on', value: R.note || '', oninput: (e) => { R.note = e.target.value } })),
				h('button', {
					disabled: state.saving,
					onclick: async () => {
						if (!poAsk('')) return
						const uploads = []
						for (const f of R.files || []) {
							const token = await uploadFile(await prepareFile(f))
							if (!token) { state.errors = ['The packing slip didn’t upload.']; render(); return }
							uploads.push({ token, name: f.name })
						}
						const lines = Object.entries(R.qty || {}).filter(([, q]) => String(q).trim() !== '').map(([lineId, qty]) => ({ lineId: Number(lineId), qty }))
						const r = await act('/po-receive', { data: { poId: p.id, receivedOn: R.on, note: R.note, lines, uploads } }, 'Received')
						if (r) { T.recv = { on: today(), note: '', files: [] }; state.notes = r.notes || []; await purOpenPo(p.id); state.notes = r.notes || []; render() }
					},
				}, 'Record delivery')) : null,
			p.id && p.deliveries && p.deliveries.length ? h('div', { class: 'clo-chat' },
				h('h4', {}, 'Deliveries'),
				p.deliveries.map((dv) => h('div', { class: 'clo-hint' },
					`${fmtDay(dv.receivedOn)} · ${dv.personName || ''} · ` + dv.lines.map((x) => `${x.qty} ${x.description}`).join('; ') + (dv.note ? ' · ' + dv.note : ''), ' ',
					dv.files.map((fl, i) => h('a', { class: 'clo-back', href: OC.generateUrl(`/apps/crewledger/delivery/${dv.id}/${i}`), target: '_blank', rel: 'noopener' }, 'slip ↗ ')),
					p.status === 'open' ? h('button', { 'aria-label': 'Take back this delivery', onclick: async () => { if (!poAsk('Take back this delivery? The quantities come off the lines; the packing slip stays filed.')) return; const r = await api('POST', '/office-delivery-remove', { id: dv.id }); if (!r.ok) { state.errors = errsOf(r, 'That didn’t work.'); render(); return } await purOpenPo(p.id) } }, '✕') : null))) : null,
			state.notes.length ? h('div', { class: 'clo-note', role: 'status' }, state.notes.map((n) => h('div', {}, n))) : null,
			// Invoices
			p.id ? h('div', { class: 'clo-chat' },
				h('h4', {}, 'Supplier invoices and receipts'),
				p.invoices.length ? p.invoices.map((x) => h('div', {}, `${fmtDay(x.docDate)} · ${x.vendor || (x.kind === 'invoice' ? 'Invoice' : 'Receipt')}${x.invoiceNumber ? ' #' + x.invoiceNumber : ''} · ${money2(x.amount)}`, x.paidHow === 'invoice' ? (x.settledAt ? ' · paid' : ' · unpaid') : ''))
					: h('p', { class: 'clo-hint' }, 'None linked yet.'),
				h('p', {}, `PO ${money2(p.total)} · invoiced ${money2(p.invoiced)}`),
				h('button', {
					onclick: leaving(() => {
						state.tab = 'receipts'
						state.rfiles = []
						edit('receipt')
						Object.assign(state.draft, { kind: 'invoice', paidHow: 'invoice', jobId: p.jobId, poId: p.id, vendor: p.supplierName || '', supplierId: p.supplierId || null, supplierName: p.supplierName || null })
						panelClean() // filled in by CrewLedger, nothing typed yet
						render()
					}),
				}, '+ Add the supplier’s invoice')) : null)
	}

	// --- emailing POs and quote requests to suppliers (06; 0.8.2) --------------------------------
	const MAIL_STATE = { sent: 'Sent', failed: 'Didn’t go', unclear: 'Not sure it went', sending: 'Sending…' }
	const mailDay = (at) => new Date(at * 1000).toLocaleDateString('en-US', { month: 'short', day: 'numeric' })
	const mailTime = (at) => new Date(at * 1000).toLocaleString('en-US', { month: 'short', day: 'numeric', hour: 'numeric', minute: '2-digit' })
	function mailedCell(emails) {
		const e = (emails || [])[0]
		if (!e) return h('span', { class: 'clo-hint' }, '–')
		return [h('span', { class: e.state === 'sent' ? '' : 'clo-warn', title: e.to }, e.state === 'sent' ? mailDay(e.at) : MAIL_STATE[e.state]), h('div', { class: 'clo-hint' }, e.by || '')]
	}
	function mailLog(emails) {
		if (!emails || !emails.length) return null
		return h('div', { class: 'clo-chat' }, h('h4', {}, 'Emailed to the supplier'),
			emails.map((e) => h('details', { class: 'clo-mail' },
				h('summary', { class: e.state === 'sent' ? '' : 'clo-warn' }, `${MAIL_STATE[e.state]} · ${mailTime(e.at)} · ${e.by || ''} to ${e.to}`),
				e.note ? h('p', { class: 'clo-warn' }, e.note) : null,
				h('p', { class: 'clo-hint' }, `From ${e.from} · ${[e.fileName].concat(e.attached || []).join(', ')}`),
				h('p', {}, h('strong', {}, e.subject)),
				h('p', { class: 'clo-mailbody' }, e.body))))
	}
	/** Open the message for the first of these papers; the rest follow as each is sent or skipped. */
	async function mailOpen(queue, useEdited, picked) {
		const T = PU()
		const [first] = queue
		state.saving = true; render()
		const r = await api('POST', '/office-supplier-mail/draft', { kind: first.kind, id: first.id, useEdited })
		state.saving = false
		if (!r.ok) {
			state.errors = errsOf(r, 'Couldn’t open the message.')
			if (first.kind === 'rfq') T.err = state.errors.join(' ')
			render()
			return
		}
		const a = r.data
		const kept = useEdited !== undefined && T.mail ? { to: T.mail.to, subject: T.mail.subject, body: T.mail.body, account: T.mail.account } : {}
		const before = useEdited !== undefined && T.mail ? formWas.get(T.mail) : null
		T.mail = { ...a, ...kept, queue, saveAddress: false, pick: (picked || (useEdited !== undefined && T.mail ? T.mail.pick : [])).filter((id) => a.drawings.some((f) => f.id === id)), token: crypto.randomUUID ? crypto.randomUUID() : String(Date.now()) + Math.random().toString(16).slice(2) }
		if (before) formWas.set(T.mail, before) // the other attachment: what was typed still counts as typed
		T.mailErr = []
		state.errors = []
		state.notes = []
		state.editing = 'supmail'
		render()
	}
	async function mailDone() {
		const T = PU()
		const M = T.mail
		const rest = M.queue.slice(1)
		T.mail = null
		state.editing = null
		if (T.view === 'job' && T.jobId) await purLoadJob()
		else if (T.view === 'pos') await purLoadPos()
		if (rest.length) return mailOpen(rest, undefined, M.pick)
		if (M.kind === 'po') return purOpenPo(M.id)
		render()
	}
	const mb = (n) => (n >= 1e6 ? (n / 1e6).toFixed(1) + ' MB' : Math.max(1, Math.round(n / 1000)) + ' KB')
	function mailDrawings(M) {
		const picked = M.drawings.filter((f) => M.pick.includes(f.id))
		const size = picked.reduce((a, f) => a + f.size, 0)
		const over = size > M.maxBytes || picked.length > M.maxDrawings
		return h('details', { class: 'clo-field', open: !!M.dOpen, ontoggle: (e) => { M.dOpen = e.target.open } },
			h('summary', {}, picked.length ? `Drawings: ${picked.length} attached, ${mb(size)}` : 'Attach drawings from the job’s folder'),
			over ? h('div', { class: 'clo-err' }, `Too much for one email: at most ${M.maxDrawings} drawings and ${mb(M.maxBytes)} in all.`) : null,
			M.drawings.length ? [h('p', { class: 'clo-hint' }, 'A drawing’s title block may name your customer. Papers that look like quotes or costs are at the end.'),
				M.drawings.map((f) => h('label', { class: 'clo-check', title: f.folder }, h('input', { type: 'checkbox', checked: M.pick.includes(f.id), onchange: () => { M.pick = M.pick.includes(f.id) ? M.pick.filter((x) => x !== f.id) : M.pick.concat([f.id]); render() } }), ' ', f.name, h('span', { class: f.pricey ? 'clo-warn' : 'clo-hint' }, ` ${mb(f.size)}${f.pricey ? ' · looks like a priced paper' : ''}`)))]
				: h('p', { class: 'clo-hint' }, 'No drawings (PDF, DWG, DXF, STEP, pictures) in the job’s folders that you can open.'))
	}
	function supMailPanel() {
		const T = PU()
		const M = T.mail
		const n = M.queue.length
		const set = (k) => (e) => { M[k] = e.target.value }
		const single = () => { const x = String(M.to || '').trim(); return x && !/[\s,;]/.test(x) && x.toLowerCase() !== M.supplierEmail.toLowerCase() }
		const send = async () => {
			const again = M.already.length > 0
			if (again && !confirm(`${M.file.name} was already emailed to ${M.already[0].to} on ${mailDay(M.already[0].at)}. Send it again?`)) return
			const odd = M.drawings.filter((f) => M.pick.includes(f.id) && f.pricey)
			if (odd.length && !confirm(`${odd.map((f) => f.name).join(', ')}: the name looks like a quote, estimate or other paper with your prices. Send it to ${M.supplierName}?`)) return
			state.saving = true; T.mailErr = []; render()
			const r = await api('POST', '/office-supplier-mail/send', { data: { drawings: M.pick, kind: M.kind, id: M.id, account: M.account, to: M.to, subject: M.subject, body: M.body, fileId: M.file.id, useEdited: M.useEdited, again, saveAddress: M.saveAddress && single(), token: M.token } })
			state.saving = false
			if (!r.ok || r.data.state === 'failed') {
				T.mailErr = r.ok ? ['It didn’t go. ' + (r.data.note || '')] : errsOf(r, 'Couldn’t tell whether it went. Close this and look at the list before sending again.')
				if (r.ok) M.token = crypto.randomUUID ? crypto.randomUUID() : String(Date.now()) + Math.random().toString(16).slice(2)
				if (M.saveAddress && !r.ok) M.saveAddress = !!single()
				render()
				return
			}
			T.msg = r.data.state === 'sent' ? `Emailed ${M.file.name} to ${M.to}.` + (r.data.note ? ' ' + r.data.note : '') : ''
			T.err = r.data.state === 'unclear' ? `Not sure ${M.file.name} went to ${M.to}. ${r.data.note || ''}` : ''
			if (M.saveAddress && T.suppliers !== null) T.suppliers = null
			await mailDone()
		}
		const ready = M.accounts.length > 0
		return h('aside', { class: 'clo-panel', 'aria-label': 'Email to supplier' },
			h('h3', {}, 'Email ' + M.title),
			h('p', { class: 'clo-hint' }, M.supplierName + (n > 1 ? ` · ${n} to send, one email each` : '')),
			!ready ? h('div', { class: 'clo-note' },
				h('p', {}, M.mailApp ? 'Your mailbox isn’t connected to Nextcloud yet. Connect it once in Nextcloud’s Mail app, then come back here. You can keep reading your mail where you read it now.'
					: 'This server doesn’t have Nextcloud’s Mail app turned on. An administrator turns it on under Apps; then each person connects their mailbox once.'),
				M.mailApp ? h('a', { class: 'clo-back', href: OC.generateUrl('/apps/mail/setup'), target: '_blank', rel: 'noopener' }, 'Open Mail ↗') : null,
				h('p', {}, 'Until then, open the file below and email it yourself.')) : null,
			M.already.length ? h('div', { class: 'clo-note' }, `Already emailed to ${M.already[0].to} on ${mailTime(M.already[0].at)} by ${M.already[0].by || ''}${M.already[0].state === 'unclear' ? ' (not sure it went)' : ''}.`) : null,
			M.priceMissing ? h('div', { class: 'clo-note' }, 'Some lines on this PO have no price.') : null,
			ready ? h('div', { class: 'clo-field' }, h('label', { for: 'clo-m-from' }, 'From'),
				M.accounts.length === 1 ? h('span', { id: 'clo-m-from' }, M.accounts[0].address)
					: h('select', { id: 'clo-m-from', onchange: set('account') }, M.accounts.map((a) => h('option', { value: a.id, selected: a.id === M.account }, a.address)))) : null,
			h('div', { class: 'clo-field' }, h('label', { for: 'clo-m-to' }, 'To'),
				h('input', { id: 'clo-m-to', type: 'text', inputmode: 'email', 'data-spell': 'off', value: M.to, oninput: (e) => { M.to = e.target.value; const b = document.getElementById('clo-m-save'); if (b) b.style.display = single() ? '' : 'none' } }),
				M.supplierEmail ? null : h('span', { class: 'clo-hint' }, 'This supplier has no email address on the list yet.')),
			h('label', { id: 'clo-m-save', class: 'clo-check', style: single() ? '' : 'display:none' }, h('input', { type: 'checkbox', checked: M.saveAddress, onchange: (e) => { M.saveAddress = e.target.checked } }), ' Keep this address on the supplier'),
			h('div', { class: 'clo-field' }, h('label', { for: 'clo-m-subj' }, 'Subject'), h('input', { id: 'clo-m-subj', type: 'text', maxlength: 250, value: M.subject, oninput: set('subject') })),
			h('div', { class: 'clo-field' }, h('label', { for: 'clo-m-body' }, 'Message'), h('textarea', { id: 'clo-m-body', rows: 16, oninput: set('body') }, M.body)),
			h('div', { class: 'clo-field' }, h('span', {}, 'Attached'), h('div', {}, h('a', { class: 'clo-back', href: M.file.url, target: '_blank', rel: 'noopener' }, M.file.name + ' ↗')),
				M.file.made ? h('span', { class: 'clo-hint' }, 'Just made, so it matches the PO as it is now.') : null),
			mailDrawings(M),
			M.edited ? h('div', { class: 'clo-note' },
				h('p', {}, 'Someone changed this request’s .odt in Files after CrewLedger made it. Those changes aren’t in the PDF.'),
				[[true, 'Attach the changed .odt'], [false, 'Attach the PDF, without the changes']].map(([v, l]) => h('label', { class: 'clo-check' },
					h('input', { type: 'radio', name: 'clo-m-which', checked: M.useEdited === v, onchange: () => mailOpen(M.queue, v) }), ' ', l))) : null,
			T.mailErr.length ? h('div', { class: 'clo-err', role: 'alert' }, T.mailErr.map((e) => h('div', {}, e))) : null,
			h('div', { class: 'clo-actions' },
				ready ? h('button', { class: 'primary', disabled: state.saving, onclick: send }, state.saving ? 'Sending…' : (M.already.length ? 'Send again' : 'Send')) : null,
				n > 1 ? h('button', { disabled: state.saving, onclick: leaving(() => mailDone()) }, 'Skip this one') : null,
				h('button', { disabled: state.saving, onclick: leaving(() => { M.queue = M.queue.slice(0, 1); mailDone() }) }, n > 1 ? 'Stop here' : 'Close')))
	}

	function nextNumbers() {
		return h('div', { class: 'clo-next' }, state.data.companies.map((c) => {
			const next = state.data.quoteNext && state.data.quoteNext[c.id]
			if (state.counterEdit === c.id) {
				return h('span', { class: 'clo-next-item' }, `${c.code} next quote number: `,
					h('input', { id: 'clo-counter', type: 'number', min: 1, style: 'width:7em;margin:0', value: state.counterValue, oninput: (e) => { state.counterValue = e.target.value } }),
					h('button', { class: 'primary', disabled: state.saving, onclick: async () => {
						state.saving = true
						const r = await api('POST', '/office-quote-counter', { companyId: c.id, next: Number(state.counterValue) })
						state.saving = false
						if (r.ok) {
							state.data.quoteNext = r.data.quoteNext
							state.counterEdit = null
							state.error = ''
						} else {
							state.error = (r.data && ((r.data.errors && r.data.errors.join(' ')) || r.data.message)) || 'Could not change it.'
						}
						render()
					} }, 'Set'),
					h('button', { onclick: () => { state.counterEdit = null; state.error = ''; render() } }, 'Cancel'))
			}
			const jn = state.data.jobNext && state.data.jobNext[c.id]
			return h('span', { class: 'clo-next-item' }, `${c.code} next: `, h('strong', {}, next || '—'), ' ',
				h('button', { class: 'clo-link', title: 'Continue numbering from a different number this year', onclick: () => {
					state.counterEdit = c.id
					state.counterValue = next ? String(Number(next.split('-').pop())) : '1'
					render()
				} }, 'change'),
				jn ? [' · job ', h('strong', {}, jn.job), ' ', jobCounterButton(c, jn.job)] : null)
		}), state.error && state.counterEdit ? h('div', { class: 'clo-err' }, state.error) : null)
	}

	function jobCounterButton(c, current) {
		return h('button', { class: 'clo-link', title: 'Continue job numbering from a different number', onclick: async () => {
			const n = window.prompt(`${c.code}: next job number (just the count, e.g. ${Number(current.split('-').pop())})`, String(Number(current.split('-').pop())))
			if (n === null) return
			const r = await api('POST', '/office-job-counter', { companyId: c.id, next: Number(n) })
			if (r.ok) {
				state.data.jobNext = r.data.jobNext
				state.flash = 'Next number set'
				setTimeout(() => { state.flash = ''; render() }, 2500)
			} else {
				window.alert((r.data && ((r.data.errors && r.data.errors.join(' ')) || r.data.message)) || 'Could not change it.')
			}
			render()
		} }, 'change')
	}

	function viewQuotes() {
		const f = state.qfilter
		const q = f.q.trim().toLowerCase()
		const rows = state.data.jobs.filter((j) => j.kind === 'quote'
			&& (!f.company || String(j.companyId) === f.company)
			&& (f.status === 'all' || (f.status === 'due' ? followUpDue(j) : j.status === f.status))
			&& (!q || [j.number, j.customer, j.description, j.salesRef, j.jobCode, ...jobsOf(j).map((x) => x.number)].some((s) => s && s.toLowerCase().includes(q))))
			.sort((a, b) => (b.createdAt || 0) - (a.createdAt || 0) || (b.number || '').localeCompare(a.number || ''))
		const day = today()
		const due = state.data.jobs.filter((j) => followUpDue(j) && (!f.company || String(j.companyId) === f.company)).length
		return [
			h('div', { class: 'clo-toolbar' },
				h('select', { 'aria-label': 'Company', onchange: (e) => { f.company = e.target.value; render() } },
					h('option', { value: '' }, 'All companies'),
					state.data.companies.map((c) => h('option', { value: String(c.id), selected: f.company === String(c.id) }, c.code))),
				h('select', { 'aria-label': 'Quote status', onchange: (e) => { f.status = e.target.value; render() } },
					[['open', 'Open'], ['due', `Follow-up due (${due})`], ['won', 'Won'], ['lost', 'Lost'], ['all', 'All']].map(([v, l]) => h('option', { value: v, selected: f.status === v }, l))),
				h('input', { type: 'search', placeholder: 'Search number, customer, part, job', value: f.q, 'aria-label': 'Search quotes', oninput: (e) => { f.q = e.target.value; render() } }),
				h('span', { class: 'clo-count' }, `${rows.length} shown`),
				due && f.status !== 'due' ? h('button', { class: 'clo-link clo-warn', onclick: () => { f.status = 'due'; render() } }, `${due} follow-up${due === 1 ? '' : 's'} due`) : null,
				isOffice() && state.data.deck && f.company ? h('button', { disabled: state.saving, onclick: async () => {
					state.saving = true
					render()
					const r = await api('POST', '/office-deck-cards', { companyId: Number(f.company) })
					state.saving = false
					state.flash = r.ok ? `Made ${r.data.created} Deck cards` : 'Deck didn’t answer.'
					state.notes = r.ok ? r.data.notes : []
					await load()
				} }, 'Add Deck cards for open quotes') : null,
				isOffice() ? h('button', { class: 'primary', disabled: !state.data.companies.length, onclick: leaving(() => edit('quote')) }, '+ New quote') : null),
			isOffice() ? nextNumbers() : null,
			!state.editing && state.notes.length ? h('div', { class: 'clo-note' }, state.notes.map((n) => h('div', {}, n))) : null,
			table([
				['Co', (j) => companyName(j.companyId)],
				['Number', (j) => h('strong', {}, j.number)],
				['Customer', (j) => j.customer || ''],
				['Code', (j) => j.jobCode || ''],
				['Description', (j) => j.description || ''],
				['Type', (j) => WORK_LABEL[j.workType] || ''],
				['Quoted by', (j) => personName(j.estimatorId)],
				['Due', (j) => (j.dueDate ? h('span', { class: j.status === 'open' && j.dueDate < day ? 'clo-warn' : '' }, fmtDay(j.dueDate)) : '')],
				['Follow up', (j) => (j.followupDate ? h('span', { class: followUpDue(j) ? 'clo-warn' : '' }, fmtDay(j.followupDate)) : '')],
				['Status', (j) => [QUOTE_STATUS[j.status] || j.status, j.status === 'open' && parseSteps(j).cardIn ? h('span', { class: 'clo-warn' }, ` (card in ${parseSteps(j).cardIn})`) : null]],
				['Job', jobCell],
				['Folder', (j) => folderCell(j)],
			], rows, leaving((j) => edit('quote', { ...j, estimatorId: j.estimatorId ?? '', workType: j.workType ?? '' })), state.editing === 'quote' && state.draft.id),
		]
	}

	function viewPeople() {
		const acct = (uid) => {
			const a = state.data.accounts.find((x) => x.uid === uid)
			return a ? a.displayName : (uid || h('span', { class: 'clo-warn' }, 'none'))
		}
		return [
			h('div', { class: 'clo-toolbar' },
				h('span', { class: 'clo-count' }, `${state.data.people.length} people`),
				h('button', { class: 'primary', onclick: leaving(() => edit('person')) }, '+ New person')),
			h('p', { class: 'clo-hint' }, 'To give someone a login, first add them in Nextcloud: your avatar › Accounts › New account. Then link the account here.'),
			table([
				['Name', (p) => h('strong', {}, p.displayName)],
				['Paid by', (p) => p.multiCompany
					? companyName(p.companyId) + ' + ' + state.data.companies.filter((c) => c.id !== p.companyId).map((c) => c.code).join(' + ') + (p.multiCompanyFrom ? ` (both from ${fmtDay(p.multiCompanyFrom)})` : '')
					: companyName(p.companyId)],
				['Account', (p) => (p.entryMode === 'none' ? '' : acct(p.uid))],
				['Time entry', (p) => ENTRY_LABEL[p.entryMode] || p.entryMode],
				['Foreman', (p) => yesNo(p.isForeman)],
				['Crew', (p) => yesNo(p.canBeCrew)],
				['Roles', (p) => {
					const tags = [
						p.isTcApprover && 'Approver',
						p.isPayrollMgr && 'Payroll',
						p.isAdministrator && 'Admin',
						p.officeStaff && 'Office staff',
						p.seesRates && 'Sees rates',
					].filter(Boolean)
					return tags.length ? tags.join(', ') : '\u2014'
				}],
				['Quote follow-up', (p) => yesNo(p.quoteFollowup)],
				['Payroll', (p) => (p.onPayroll ? 'Yes' : 'No')],
				['Active', (p) => (p.active ? 'Yes' : 'No')],
			], state.data.people, leaving((p) => edit('person', { ...p, uid: p.uid || '' })), state.editing === 'person' && state.draft.id),
		]
	}

	function viewCompanies() {
		return [
			h('div', { class: 'clo-toolbar' }, h('button', { class: 'primary', onclick: leaving(() => edit('company')) }, '+ New company')),
			table([
				['Code', (c) => h('strong', {}, c.code)],
				['Name', (c) => c.name],
				['Shop', (c) => c.shopState ? `${c.shopPlace}, ${c.shopState}` : ''],
				['Pay period', (c) => (Number(c.payPeriodDays) === 14 ? 'Every 2 weeks' : 'Weekly')],
				['Period starts', (c) => c.payPeriodAnchor || h('span', { class: 'clo-warn' }, 'not set')],
			], state.data.companies, leaving((c) => edit('company', c)), state.editing === 'company' && state.draft.id),
			shopWords(),
		]
	}

	// 0.8.1: words people told the spell checker are right, shared by everyone
	function shopWords() {
		if (!state.spellInfo) { spell.info().then((x) => { state.spellInfo = x; render() }); return null }
		const list = state.spellInfo.words
		return h('details', { class: 'clo-chat', style: 'margin-top:24px' },
			h('summary', { style: 'font-weight:bold' }, `Shop words for the spell check (${list.length})`),
			h('p', { class: 'clo-hint' }, 'Words someone marked “It’s a shop word”. Everyone’s spell check accepts them. Take off any that are really misspelled. Names of customers, suppliers, people and job site towns count on their own.'),
			list.length ? h('div', { class: 'clo-btns', style: 'flex-wrap:wrap' }, list.map((w) => h('button', { title: w.by ? 'Added by ' + w.by : '', 'aria-label': 'Take off ' + w.word, onclick: async () => { if (window.confirm(`Take “${w.word}” off the list?`)) { await spell.remove(w.word); render() } } }, w.word + ' ✕'))) : h('p', { class: 'clo-hint' }, 'None yet.'))
	}

	async function downloadAll() {
		state.exporting = true
		render()
		const r = await api('GET', '/office-export')
		state.exporting = false
		if (!r.ok) {
			state.error = (r.data && r.data.message) || 'Could not download the data.'
			render()
			return
		}
		const blob = new Blob([JSON.stringify(r.data, null, 1)], { type: 'application/json' })
		const a = document.createElement('a')
		a.href = URL.createObjectURL(blob)
		a.download = 'crewledger-data-' + new Date().toISOString().slice(0, 10) + '.json'
		document.body.append(a)
		a.click()
		a.remove()
		setTimeout(() => URL.revokeObjectURL(a.href), 5000)
		render()
	}

	function viewLoad() {
		const f = state.file
		return h('div', { class: 'clo-load' },
			h('h3', {}, 'Back up'),
			h('p', {}, 'Download everything CrewLedger keeps (companies, people, jobs, quotes, time, crew sheets, pay periods, receipts, time-off requests, PTO hours, suppliers, material lists, quote requests and POs; pay rates only if you see pay rates) as one file for your own backup. Nothing is changed.'),
			h('button', { disabled: state.exporting, onclick: downloadAll }, state.exporting ? 'Preparing…' : 'Download all data'),
			h('h3', { style: 'margin-top:24px' }, 'Load a setup file'),
			h('p', {}, 'Load companies, people, jobs and quotes from a setup file (.json). New rows are added and empty fields filled in; anything already in CrewLedger is kept, and what the file would have changed is listed. Nothing is deleted. Folders are only linked: nothing in Files is made, moved, renamed or deleted. Deck cards named in the file are linked and retitled (their old title is kept in the card’s description), not duplicated.'),
			h('input', {
				type: 'file', accept: '.json,application/json', 'aria-label': 'Setup file',
				onchange: async (e) => {
					const file = e.target.files[0]
					state.result = null
					state.fileName = file ? file.name : ''
					try {
						state.file = file ? JSON.parse(await file.text()) : null
						state.error = ''
					} catch (err) {
						state.file = null
						state.error = 'That file isn’t a valid setup file.'
					}
					render()
				},
			}),
			state.error ? h('div', { class: 'clo-err' }, state.error) : null,
			f ? h('div', { class: 'clo-preview' },
				h('p', {}, h('strong', {}, state.fileName), ` has ${(f.companies || []).length} companies, ${(f.people || []).length} people, ${(f.jobs || []).length} job rows and ${(f.quotes || []).length} quotes.`),
				h('label', { style: 'display:block;margin:8px 0' },
					h('input', { type: 'checkbox', checked: state.overwrite, onchange: (e) => { state.overwrite = e.target.checked; render() } }),
					' Overwrite what’s already in CrewLedger with the file (only if you mean to undo changes made since)'),
				h('button', {
					class: 'primary', disabled: state.saving,
					onclick: async () => {
						if (state.overwrite && !window.confirm('Values already in CrewLedger will be replaced by the file’s. Go ahead?')) return
						state.saving = true
						render()
						const r = await api('POST', '/office-import', { file: f, overwrite: !!state.overwrite })
						state.saving = false
						state.result = r.ok ? r.data : { errors: [(r.data && r.data.message) || 'Load failed.'], notes: [] }
						await load()
					},
				}, state.saving ? 'Loading…' : 'Load it')) : null,
			state.result ? h('div', { class: 'clo-result', role: 'status' },
				state.result.companies !== undefined ? h('p', {}, h('strong', {}, `Loaded ${state.result.companies} companies, ${state.result.people} people, ${state.result.jobs} jobs, ${state.result.quotes || 0} quotes; ${state.result.cards || 0} Deck cards linked.`)) : null,
				state.result.errors.length ? h('div', { class: 'clo-err' }, h('strong', {}, 'Skipped:'), state.result.errors.map((e) => h('div', {}, e))) : null,
				state.result.notes.length ? h('div', { class: 'clo-note' }, h('strong', {}, 'Notes:'), state.result.notes.map((e) => h('div', {}, e))) : null,
				(state.result.linkNotes || []).length ? h('div', { class: 'clo-note' }, h('strong', {}, 'Folder and Deck links to check:'), state.result.linkNotes.map((e) => h('div', {}, e))) : null,
				(state.result.changes || []).length ? h('div', { class: 'clo-note' }, h('strong', {}, `Kept CrewLedger’s values (${state.result.changes.length}); tick “Overwrite” to use the file’s:`), state.result.changes.map((e) => h('div', {}, e))) : null) : null)
	}

	// --- Reports (0.5.0, spec 08): job profit, labor by job and person, utilization, workers' comp,
	// open POs and spend by supplier. Office only; labor, profit, wages and comp only for people who see pay rates.
	const RP = () => state.reports || (state.reports = { view: 'profit', meta: null, data: null, err: '', msg: null, company: 'all', from: yearNow() + '-01-01', to: today(), which: 'closed', loading: false, folders: null })
	const pctTxt = (v) => (v === null || v === undefined ? '' : (Number(v) * 100).toFixed(1) + '%')
	const hTxt = (v) => (v === null || v === undefined || v === '' ? '' : fmtH(v))

	async function rpMeta() {
		const T = RP()
		const r = await api('GET', '/office-reports')
		T.meta = r.ok ? r.data : null
		T.err = r.ok ? '' : errText(r, 'Couldn’t load reports.')
		if (T.meta) T.folders = { ...T.meta.folders, combined: T.meta.combinedName === 'All companies' ? '' : T.meta.combinedName }
		render()
		if (T.meta) rpLoad()
	}
	const rpQuery = () => {
		const T = RP()
		return `report=${T.view}&company=${T.company}&from=${T.from}&to=${T.to}&which=${T.which}`
	}
	async function rpLoad() {
		const T = RP()
		T.loading = true; T.msg = null; render()
		const r = await api('GET', '/office-report?' + rpQuery())
		T.loading = false
		T.data = r.ok ? r.data : null
		T.err = r.ok ? '' : errText(r, 'Couldn’t run the report.')
		render()
	}
	async function rpExport() {
		const T = RP()
		state.saving = true; render()
		const r = await api('POST', '/office-report-export', { report: T.view, company: T.company, from: T.from, to: T.to, which: T.which })
		state.saving = false
		if (!r.ok) { T.err = errText(r, 'Couldn’t save the file.'); render(); return }
		T.err = ''
		T.msg = r.data
		render()
	}
	async function rpOt(w, jobId) {
		const r = await api('POST', '/office-report-ot', { personId: w.personId, week: w.week, jobId: jobId === '' ? null : Number(jobId) })
		if (!r.ok) { RP().err = errText(r); render(); return }
		rpLoad()
	}

	function viewReports() {
		const T = RP()
		if (!T.meta && !T.err) { rpMeta(); return [h('p', {}, 'Loading…')] }
		if (!T.meta) return [h('div', { class: 'clo-err', role: 'alert' }, T.err)]
		const seer = T.meta.seesRates
		const views = [['profit', 'Job profit'], ...(seer ? [['labor', 'Labor by job and person']] : []), ['utilization', 'Overhead and utilization'], ...(seer ? [['comp', 'Workers’ comp']] : []), ['purchasing', 'Open POs and spend'],
			['winrate', 'Quote win rate'], ['pipeline', 'Quote pipeline'], ['overtime', 'Overtime'], ['locality', 'Hours by state and locality'], ['cross', 'Cross-company'], ['pto', 'PTO'],
			...(seer && T.meta.qbo ? [['month', 'Company month (QuickBooks)'], ['commission', 'Sales rep commission']] : [])]
			.filter(([k]) => !T.meta.staffOnly || (T.meta.staffReports || []).includes(k))
		if (!views.some(([k]) => k === T.view)) T.view = views[0][0]
		const oneCo = T.view === 'month' || T.view === 'commission'
		if (oneCo && T.company === 'all' && T.meta.companies.length) T.company = String(T.meta.companies[0].id)
		const go = (k) => { T.view = k; if ((k === 'month' || k === 'commission') && T.company === 'all' && T.meta.companies.length) T.company = String(T.meta.companies[0].id); T.data = null; T.err = ''; T.msg = null; rpLoad() }
		const set = (k, v) => { T[k] = v; rpLoad() }
		const periods = T.view === 'comp' ? (T.meta.periods[T.company] || T.meta.periods.all || []) : []
		const body = T.loading && !T.data ? [h('p', {}, 'Working it out…')] : !T.data ? [] : ({ profit: rpProfit, labor: rpLabor, utilization: rpUtil, comp: rpComp, purchasing: rpPurch, winrate: rpWin, pipeline: rpPipe, overtime: rpOtReport, locality: rpLocal, cross: rpCross, pto: rpPto, month: rpMonth, commission: rpCommission })[T.view]()
		const noDates = T.view === 'pipeline' || T.view === 'pto' || (T.view === 'profit' && T.which === 'open')
		return [
			h('div', { class: 'clo-toolbar', role: 'tablist', 'aria-label': 'Reports' }, views.map(([k, l]) =>
				h('button', { class: T.view === k ? 'primary' : '', role: 'tab', 'aria-selected': T.view === k ? 'true' : 'false', onclick: () => go(k) }, l))),
			h('div', { class: 'clo-toolbar' },
				T.view === 'cross' ? h('span', { class: 'clo-hint' }, 'Both companies, each way') : h('select', { 'aria-label': 'Company', onchange: (e) => set('company', e.target.value) },
					(oneCo ? [] : [h('option', { value: 'all', selected: T.company === 'all' }, T.meta.combinedName + ' (combined)')]).concat(T.meta.companies.map((c) =>
						h('option', { value: String(c.id), selected: T.company === String(c.id) }, `${c.code} · ${c.name}`)))),
				T.view === 'profit' ? h('select', { 'aria-label': 'Which jobs', onchange: (e) => set('which', e.target.value) },
					h('option', { value: 'closed', selected: T.which === 'closed' }, 'Jobs closed between'),
					h('option', { value: 'open', selected: T.which === 'open' }, 'Open jobs, to date')) : null,
				T.view === 'pto' ? h('select', { 'aria-label': 'Year', onchange: (e) => { T.to = e.target.value + '-12-31'; T.from = e.target.value + '-01-01'; rpLoad() } },
					[yearNow() - 1, yearNow(), yearNow() + 1].map((y) => h('option', { value: String(y), selected: T.to.slice(0, 4) === String(y) }, String(y)))) : null,
				noDates ? null : [
					h('label', { class: 'clo-hint', style: 'display:flex;gap:6px;align-items:center' }, T.view === 'profit' ? '' : 'From',
						h('input', { type: 'date', 'aria-label': 'From', value: T.from, style: 'margin:0', onchange: (e) => set('from', e.target.value) })),
					h('label', { class: 'clo-hint', style: 'display:flex;gap:6px;align-items:center' }, T.view === 'profit' ? 'and' : 'to',
						h('input', { type: 'date', 'aria-label': 'To', value: T.to, style: 'margin:0', onchange: (e) => set('to', e.target.value) }))],
				periods.length ? h('select', { 'aria-label': 'Quarter or policy year', onchange: (e) => { const p = periods[Number(e.target.value)]; if (p) { T.from = p.from; T.to = p.to; rpLoad() } } },
					[h('option', { value: '' }, 'Quarter or policy year…')].concat(periods.map((p, i) => h('option', { value: String(i), selected: T.from === p.from && T.to === p.to }, p.label)))) : null,
				h('button', { style: 'margin-left:auto', disabled: state.saving || !T.data, onclick: rpExport }, state.saving ? 'Saving…' : 'Save as .ods')),
			T.err ? h('div', { class: 'clo-err', role: 'alert' }, T.err) : null,
			T.msg ? h('div', { class: T.msg.fallback ? 'clo-err' : 'clo-note', role: 'status' }, 'Saved: ',
				h('a', { class: 'clo-back', href: filesUrl(T.msg.path.split('/').slice(0, -1).join('/')), target: '_blank', rel: 'noopener' }, T.msg.path + ' ↗'),
				T.msg.note ? h('div', {}, T.msg.note) : null) : null,
			T.data && T.data.notes && T.data.notes.length ? h('div', { class: 'clo-hint' }, T.data.notes.map((n) => h('p', { style: 'margin:2px 0' }, n))) : null,
			body,
			T.meta.staffOnly || !canAdmin() ? null : rpFolders(),
		]
	}

	// Overtime weeks: where each week's premium goes (one job, or spread over the week's jobs).
	function rpOvertime(weeks, withCost) {
		if (!weeks || !weeks.length) return null
		const open = weeks.filter((w) => !w.set).length
		return h('div', { class: 'clo-chat' },
			h('h4', {}, 'Overtime weeks' + (open ? ` (${open} not picked yet)` : '')),
			h('p', { class: 'clo-hint' }, 'Hours over 40 in a week cost half the pay rate more (plus payroll taxes). Pick the hot job that caused it, or spread it over the week’s jobs by their hours. Weeks not picked are spread.'),
			table([
				['Person', (w) => w.person],
				['Week of', (w) => fmtDay(w.week)],
				['Overtime', (w) => hTxt(w.otHours) + ' h'],
				...(withCost ? [['Premium', (w) => usd(w.premium)]] : []),
				['Charge it to', (w) => [h('select', { 'aria-label': 'Overtime for ' + w.person + ' week of ' + w.week, class: w.set ? '' : 'clo-warn', onclick: (e) => e.stopPropagation(), onchange: (e) => rpOt(w, e.target.value) },
					[h('option', { value: '', selected: w.choice === null }, w.set ? 'Spread over the week' : 'Spread over the week (not picked)')].concat(w.jobs.map((j) =>
						h('option', { value: String(j.jobId), selected: w.choice === j.jobId }, `${j.label} (${hTxt(j.hours)} h)`)))),
					h('div', { class: 'clo-hint' }, 'Open: ', w.jobs.map((j, i) => [i ? ', ' : '', jobLink(j.jobId, shownCode(j.number))]))]],
			], weeks.map((w, i) => ({ ...w, id: 'w' + i })), () => {}))
	}

	function rpProfit() {
		const d = RP().data
		const L = d.withLabor
		const cols = [
			['Job', (r) => [h('strong', {}, r.number), ' ', h('span', { class: 'clo-hint' }, r.company), h('div', { class: 'clo-hint' }, [r.customer, r.description].filter(Boolean).join(' · '))]],
			...(d.which === 'closed' ? [['Closed', (r) => [fmtDay(r.closed), r.closedGuess ? h('div', { class: 'clo-hint' }, 'last activity') : null]]] : []),
			['Sold', (r) => (r.sold === null ? h('span', { class: 'clo-warn' }, 'not set') : [money(r.sold), r.soldTyped ? h('div', { class: 'clo-hint', title: r.soldTyped }, 'typed') : null])],
			['Hours / budget', (r) => [hTxt(r.hours) + (r.budgetHours !== null ? ' / ' + hTxt(r.budgetHours) : ''), r.hoursOver > 0 ? h('div', { class: 'clo-warn' }, '+' + hTxt(r.hoursOver) + ' h over') : null, r.pendingHours ? h('div', { class: 'clo-hint' }, hTxt(r.pendingHours) + ' h not approved') : null]],
			['Materials', (r) => [money(r.materials), r.intercompany ? h('div', { class: 'clo-hint' }, money(r.intercompany) + ' from another of the companies') : null, r.committed ? h('div', { class: 'clo-hint' }, money(r.committed) + ' on open POs') : null]],
			...(L ? [
				['Labor', (r) => [money(r.labor), r.otCost ? h('div', { class: 'clo-hint' }, '+ ' + money(r.otCost) + ' overtime') : null]],
				['Contribution', (r) => (r.contribution === null ? '' : h('strong', {}, money(r.contribution)))],
				['Margin', (r) => [pctTxt(r.margin), r.targetMargin !== null ? h('div', { class: r.marginVsTarget < 0 ? 'clo-warn' : 'clo-hint' }, 'target ' + pctTxt(r.targetMargin)) : null]],
				['Per hour', (r) => usd(r.perHour)],
			] : []),
			...(d.qbo ? [
				['Invoiced', (r) => (r.qboInvoiced === null ? h('span', { class: 'clo-hint' }, 'not linked') : money(r.qboInvoiced))],
				['Paid', (r) => (r.qboPaid === null ? '' : [money(r.qboPaid), r.qboBalance ? h('div', { class: 'clo-hint' }, money(r.qboBalance) + ' open') : null])],
			] : []),
		]
		const tcols = [['', (t) => h('strong', {}, t.label)], ['Jobs', (t) => t.jobs], ['Sold', (t) => money(t.sold)], ['Hours', (t) => hTxt(t.hours)], ['Materials', (t) => money(t.materials)], ['Committed', (t) => money(t.committed)],
			...(L ? [['Labor + OT', (t) => money(t.labor + t.otCost)], ['Contribution', (t) => h('strong', {}, money(t.contribution))], ['Margin', (t) => pctTxt(t.margin)], ['Per hour', (t) => usd(t.perHour)]] : []),
			...(d.qbo ? [['Invoiced', (t) => money(t.qboInvoiced)], ['Paid', (t) => money(t.qboPaid)]] : [])]
		return [
			L ? null : h('p', { class: 'clo-hint' }, 'Labor cost and profit are only shown to people ticked “Sees pay rates”.'),
			h('p', { class: 'clo-hint' }, 'Click a job to type or change its sold value, hour budget and target margin.'),
			// With a job open beside the list, keep the list to what fits.
			table(state.editing ? cols.filter(([l]) => ['Job', 'Sold', 'Hours / budget', 'Contribution', 'Margin', 'Paid'].includes(l)) : cols, d.rows.map((r) => ({ ...r, id: r.jobId })), (r) => openJob(r.jobId), state.editing === 'job' ? state.draft.id : null),
			d.totals.length ? h('div', { style: 'margin-top:12px' }, table(tcols, d.totals.map((t, i) => ({ ...t, id: 't' + i })), () => {})) : null,
			L ? rpOvertime(d.overtime, true) : null,
		]
	}

	function rpLabor() {
		const d = RP().data
		return [
			table([
				['Job or code', (r) => [h('strong', {}, jobLink(r.jobId, r.number)), ' ', h('span', { class: 'clo-hint' }, r.company), h('div', { class: 'clo-hint' }, r.label.replace(r.number, '').trim())]],
				['Person', (r) => r.person],
				['Hours', (r) => [hTxt(r.hours), r.pendingHours ? h('div', { class: 'clo-hint' }, hTxt(r.pendingHours) + ' h not approved') : null]],
				['Job cost / h', (r) => usd(r.costPerHour)],
				['Labor', (r) => usd(r.labor)],
				['Overtime', (r) => (r.otCost ? `${hTxt(r.otHours)} h · ${usd(r.otCost)}` : '')],
				['Total', (r) => h('strong', {}, usd(r.total))],
			], d.rows.map((r, i) => ({ ...r, id: 'l' + i })), () => {}),
			rpOvertime(d.overtime, true),
		]
	}

	function rpUtil() {
		const d = RP().data
		const cols = [
			['Person', (r) => (r.personId ? r.person : h('strong', {}, r.person))],
			['Jobs', (r) => hTxt(r.job)], ['Standing', (r) => hTxt(r.standing)], ['Quoting', (r) => hTxt(r.quoting)], ['Other overhead', (r) => hTxt(r.overhead)],
			['Utilization', (r) => h('strong', {}, pctTxt(r.utilization))],
			['PTO / holiday / LWOP', (r) => [r.pto, r.holiday, r.unpaid].map(hTxt).join(' / ')],
			['Not approved', (r) => (r.pending ? hTxt(r.pending) : '')],
		]
		return [table(cols, d.rows.concat(d.totals).map((r, i) => ({ ...r, id: 'u' + i })), () => {})]
	}

	function rpComp() {
		const d = RP().data
		const where = { shop: 'Shop', site: 'Site', pto: 'PTO / holiday' }
		return [
			table([
				...(RP().company === 'all' ? [['Co.', (r) => r.company]] : []),
				['State', (r) => r.state], ['Class', (r) => (r.class ? [r.class, h('div', { class: 'clo-hint' }, r.description)] : h('span', { class: 'clo-warn' }, 'no class'))],
				['Where', (r) => where[r.where] || r.where], ['Hours', (r) => hTxt(r.hours)], ['Wages', (r) => usd(r.wages)],
				['Rate / $100', (r) => (r.rate === null ? (r.class ? h('span', { class: 'clo-warn' }, 'no rate') : '') : usd(r.rate))], ['Est. premium', (r) => usd(r.premium)],
			], d.rows.map((r, i) => ({ ...r, id: 'c' + i })), () => {}),
			h('h4', {}, 'By class'),
			table([['Co.', (r) => r.company], ['Class', (r) => r.class || 'no class'], ['Hours', (r) => hTxt(r.hours)], ['Wages', (r) => usd(r.wages)], ['Est. premium', (r) => (r.unrated ? '' : usd(r.premium))]],
				d.byClass.map((r, i) => ({ ...r, id: 'b' + i })), () => {}),
			d.otPremium.length ? h('p', { class: 'clo-hint' }, 'Overtime premium (not in the wages above): ' + d.otPremium.map((o) => `${o.person} ${usd(o.premium)}`).join(' · ')) : null,
		]
	}

	function rpPurch() {
		const d = RP().data
		return [
			h('h4', {}, 'Open POs · ' + money(d.openTotal) + ' not invoiced yet'),
			table([
				['PO', (r) => [h('strong', {}, poLink(r.id, r.number)), ' ', h('span', { class: 'clo-hint' }, r.company)]], ['Job', (r) => jobLink(r.jobId, r.job)], ['Supplier', (r) => r.supplier],
				['Dated', (r) => fmtDay(r.poDate)], ['Needed', (r) => fmtDay(r.needBy)], ['Total', (r) => [usd(r.total), r.priceMissing ? h('div', { class: 'clo-warn' }, 'a line has no price') : null]],
				['Invoiced', (r) => usd(r.invoiced)], ['Not invoiced', (r) => h('strong', {}, usd(r.balance))], ['Received', (r) => (r.allReceived ? 'all' : pctTxt(r.received))],
			], d.open.map((r) => ({ ...r })), (r) => openPo(r.id)),
			h('h4', {}, 'Spend by supplier · ' + money(d.spendTotal)),
			table([
				['Supplier', (r) => [r.supplier, r.onList ? null : h('div', { class: 'clo-hint' }, 'typed on the receipt'), r.intercompany ? h('div', { class: 'clo-warn' }, 'another of the companies') : null]],
				['Receipts', (r) => r.count], ['On POs', (r) => usd(r.onPos)],
				...d.codes.map((c) => [c, (r) => usd(r.byCompany[c])]),
				['Total', (r) => h('strong', {}, usd(r.total))],
			], d.spend.map((r, i) => ({ ...r, id: 's' + i })), () => {}),
		]
	}

	// --- 0.6.0 reports ---
	const SOURCE_TXT = { job: 'job’s sold value', typed: 'typed', estimate: 'estimate', none: '' }
	const valueCell = (r) => (r.value === null ? h('span', { class: 'clo-hint' }, 'no value') : [usd(r.value, 0), h('div', { class: 'clo-hint' }, SOURCE_TXT[r.source])])
	function rpWin() {
		const T = RP()
		const d = T.data
		const by = T.by || (T.by = 'company')
		const BY = { company: 'Company', estimator: 'Quoted by', workType: 'Type of work', customer: 'Customer', month: 'Month' }
		const t = d.total
		return [
			h('p', {}, h('strong', {}, `${t.quotes} quotes: ${t.won} won, ${t.lost} lost, ${t.open} open. `),
				`Win rate ${pctTxt(t.winRate) || '—'} by count, ${pctTxt(t.winRateValue) || '—'} by dollars (won ${money(t.wonValue)} of ${money(t.wonValue + t.lostValue)} decided).`,
				t.noValue ? h('span', { class: 'clo-hint' }, ` ${t.noValue} without a value.`) : null),
			h('div', { class: 'clo-toolbar' }, h('label', { class: 'clo-mini' }, 'Group by', h('select', { onchange: (e) => { T.by = e.target.value; render() } },
				Object.entries(BY).map(([k, l]) => h('option', { value: k, selected: by === k }, l))))),
			table([
				[BY[by], (r) => r.label], ['Quotes', (r) => r.quotes], ['Won', (r) => r.won], ['Lost', (r) => r.lost], ['Open', (r) => r.open],
				['Win rate', (r) => h('strong', {}, pctTxt(r.winRate))], ['Won $', (r) => (r.wonValue ? money(r.wonValue) : '')], ['Lost $', (r) => (r.lostValue ? money(r.lostValue) : '')], ['Open $', (r) => (r.openValue ? money(r.openValue) : '')],
				['Win rate by $', (r) => pctTxt(r.winRateValue)], ['No value', (r) => r.noValue || ''],
			], d.by[by].map((r, i) => ({ ...r, id: 'g' + i })), () => {}),
			h('details', { class: 'clo-chat' }, h('summary', {}, `The ${d.rows.length} quotes`),
				table([
					['Quote', (r) => [h('strong', {}, r.number), ' ', h('span', { class: 'clo-hint' }, r.company)]], ['Date', (r) => fmtDay(r.date)], ['Customer', (r) => r.customer], ['Description', (r) => r.description],
					['Quoted by', (r) => r.estimator], ['Status', (r) => [QUOTE_STATUS[r.status], r.job ? [' · ', jobLink(r.jobId, r.job)] : '']], ['Value', valueCell],
				], d.rows, (r) => openQuote(r.id))),
		]
	}

	function rpPipe() {
		const d = RP().data
		return [
			table([['Age', (r) => r.label], ['Quotes', (r) => r.quotes], ['Value', (r) => money(r.value)], ['No value', (r) => r.noValue || '']],
				d.ages.concat([{ ...d.total }]).map((r, i) => ({ ...r, id: 'a' + i })), () => {}),
			d.total.followupDue ? h('p', { class: 'clo-warn' }, d.total.followupDue === 1 ? '1 quote has a follow-up due.' : `${d.total.followupDue} quotes have a follow-up due.`) : null,
			table([
				['Quote', (r) => [h('strong', {}, r.number), ' ', h('span', { class: 'clo-hint' }, r.company)]], ['Date', (r) => fmtDay(r.date)], ['Age', (r) => r.age + ' d'],
				['Customer', (r) => r.customer], ['Description', (r) => r.description], ['Quoted by', (r) => r.estimator],
				['Due', (r) => (r.pastDue ? h('span', { class: 'clo-warn' }, fmtDay(r.due)) : fmtDay(r.due))],
				['Follow up', (r) => (r.followupDue ? h('span', { class: 'clo-warn' }, fmtDay(r.followup) + ' · due') : fmtDay(r.followup))], ['Value', valueCell],
			], d.rows, (r) => openQuote(r.id)),
		]
	}

	function rpOtReport() {
		const d = RP().data
		const cost = d.withCost
		return [
			h('p', {}, h('strong', {}, `${hTxt(d.totals.otHours)} overtime`), cost && d.totals.premium !== null ? ` · premium ${usd(d.totals.premium)}` : ''),
			table([
				['Person', (r) => [r.person, ' ', h('span', { class: 'clo-hint' }, r.company)]], ['Week of', (r) => fmtDay(r.week)], ['Hours worked', (r) => hTxt(r.total)],
				['Overtime', (r) => h('strong', {}, hTxt(r.otHours))], ['Charged to', (r) => (r.chargedTo ? jobLink(r.chargedToId, r.chargedTo) : null) || h('span', { class: 'clo-hint' }, 'spread' + (r.set ? '' : ' (not picked yet)'))],
				['Jobs that week', (r) => r.jobs.flatMap((j, i) => [i ? ' · ' : '', jobLink(j.jobId, shownCode(j.number)), ' ' + fmtH(j.hours)])], ['Not approved', (r) => (r.pending ? hTxt(r.pending) : '')],
				...(cost ? [['Premium', (r) => usd(r.premium)]] : []),
			], d.rows.map((r, i) => ({ ...r, id: 'o' + i })), () => {}),
			h('h4', {}, 'By job'),
			table([['Job', (r) => [jobLink(r.jobId, r.job), ' ', h('span', { class: 'clo-hint' }, r.company)]], ['Overtime', (r) => hTxt(r.otHours)], ['People', (r) => r.people], ...(cost ? [['Premium', (r) => usd(r.premium)]] : [])],
				d.byJob.map((r, i) => ({ ...r, id: 'j' + i })), () => {}),
		]
	}

	function rpLocal() {
		const d = RP().data
		const w = d.withWages
		return [
			table([['Paid by', (r) => r.company], ['Person', (r) => r.person], ['State', (r) => r.state], ['County or city', (r) => r.locality], ['Hours', (r) => hTxt(r.hours)],
				...(w ? [['Wages', (r) => (r.noRate ? h('span', { class: 'clo-warn' }, 'no pay rate') : usd(r.wages))]] : [])], d.rows.map((r, i) => ({ ...r, id: 'l' + i })), () => {}),
			h('h4', {}, 'By place'),
			table([['State', (r) => r.state], ['County or city', (r) => r.locality], ['People', (r) => r.people], ['Hours', (r) => hTxt(r.hours)], ...(w ? [['Wages', (r) => usd(r.wages)]] : [])],
				d.places.map((r, i) => ({ ...r, id: 'p' + i })), () => {}),
			d.timeOff.length ? h('p', { class: 'clo-hint' }, 'PTO, holiday and LWOP (not worked in a place): ' + d.timeOff.map((o) => `${o.person} ${fmtH(o.hours)}`).join(' · ')) : null,
		]
	}

	function rpCross() {
		const d = RP().data
		const cost = d.withCost
		return [
			h('h4', {}, 'Intercompany bill, at cost'),
			table([['Month', (r) => r.month], ['Paid by', (r) => r.paidBy], ['For (owes it)', (r) => h('strong', {}, r.for)], ['Hours', (r) => hTxt(r.hours)],
				...(cost ? [['Labor', (r) => usd(r.labor)], ['Overtime premium', (r) => (r.ot ? usd(r.ot) : '')]] : []), ['Materials', (r) => (r.materials ? usd(r.materials) : '')],
				...(cost ? [['Total', (r) => h('strong', {}, usd(r.total))]] : [])], d.bill.map((r, i) => ({ ...r, id: 'b' + i })), () => {}),
			h('h4', {}, 'Hours'),
			table([['Month', (r) => r.month], ['Paid by → for', (r) => `${r.paidBy} → ${r.for}`], ['Person', (r) => r.person], ['Job', (r) => jobLink(r.jobId, r.job)], ['Hours', (r) => hTxt(r.hours)],
				['Not approved', (r) => (r.pending ? hTxt(r.pending) : '')], ...(cost ? [['Labor at cost', (r) => (r.noRate ? h('span', { class: 'clo-warn' }, 'no pay rate') : usd(r.cost))]] : [])],
			d.labor.map((r, i) => ({ ...r, id: 'h' + i })), () => {}),
			h('h4', {}, 'Materials'),
			table([['Date', (r) => fmtDay(r.date)], ['Paid by → for', (r) => `${r.paidBy} → ${r.for}`], ['Job', (r) => jobLink(r.jobId, r.job)], ['Vendor', (r) => r.vendor], ['Amount', (r) => usd(r.amount)]],
				d.materials.map((r, i) => ({ ...r, id: 'm' + i })), () => {}),
			d.equipment.length ? [h('h4', {}, 'Equipment on crew sheets (not priced)'),
				table([['Date', (r) => fmtDay(r.date)], ['Crew of → for', (r) => `${r.crewOf} → ${r.for}`], ['Foreman', (r) => r.foreman], ['Job', (r) => jobLink(r.jobId, r.job)], ['Equipment', (r) => r.equipment]],
					d.equipment.map((r, i) => ({ ...r, id: 'e' + i })), () => {})] : null,
		]
	}

	function rpPto() {
		const d = RP().data
		return [table([
			['Name', (r) => [r.displayName, ' ', h('span', { class: 'clo-hint' }, r.company)]], ['Hours for the year', (r) => hTxt(r.allowance)], ['Carried over', (r) => (r.carryover ? hTxt(r.carryover) : '')],
			['Adjusted', (r) => (r.adjust ? hTxt(r.adjust) : '')], ['Used', (r) => hTxt(r.used)], ['Left', (r) => (r.over ? h('span', { class: 'clo-warn' }, hTxt(r.left)) : h('strong', {}, hTxt(r.left)))],
			['LWOP', (r) => (r.unpaid ? hTxt(r.unpaid) : '')], ['Time off asked for', (r) => r.ahead.join(', ')],
		], d.rows.map((r) => ({ ...r, id: r.personId })), () => {})]
	}

	function rpFolders() {
		const T = RP()
		const F = T.folders || { reports: '', payroll: '' }
		const save = async () => {
			const body = { reports: F.reports, combined: F.combined || '' }
			if (T.meta.seesRates) body.payroll = F.payroll
			const r = await api('POST', '/office-report-folders', body)
			if (!r.ok) { T.err = errText(r); render(); return }
			T.meta.folders = r.data.folders; T.meta.combinedName = r.data.combinedName; T.folders = { ...r.data.folders, combined: F.combined || '' }
			state.flash = 'Folders saved'; setTimeout(() => { state.flash = ''; render() }, 4000)
			render()
		}
		return h('details', { class: 'clo-chat', style: 'margin-top:20px' },
			h('summary', {}, 'Where reports are saved'),
			h('p', { class: 'clo-hint' }, 'Folders as they appear in your Files. Reports with wages or labor cost (job profit, labor, workers’ comp, and overtime, locality or cross-company when you see pay rates) go to the payroll reports folder; the rest to the reports folder. A file is never overwritten. If a folder isn’t set or you can’t add files to it, the report goes to your own Files › CrewLedger/Reports.'),
			h('div', { class: 'clo-minirow' },
				h('label', { class: 'clo-mini' }, 'Reports folder', h('input', { value: F.reports, placeholder: 'e.g. Company Reports', style: 'width:280px', oninput: (e) => { F.reports = e.target.value; T.folders = F } })),
				T.meta.seesRates ? h('label', { class: 'clo-mini' }, 'Payroll reports folder', h('input', { value: F.payroll, placeholder: 'e.g. Company Payroll', style: 'width:280px', oninput: (e) => { F.payroll = e.target.value; T.folders = F } })) : null,
				h('label', { class: 'clo-mini' }, 'Name for all companies together', h('input', { value: F.combined || '', placeholder: 'All companies', style: 'width:200px', oninput: (e) => { F.combined = e.target.value; T.folders = F } })),
				h('button', { onclick: save }, 'Save')))
	}

	// Job panel: sold value, hour budget and target margin, typed for jobs without an estimate or after a change order (logged).
	function jobBudgetSection() {
		const d = state.draft
		const B = state.budget && state.budget.id === d.id ? state.budget
			: (state.budget = { id: d.id, soldValue: d.soldValue ?? '', budgetHours: d.budgetHours ?? '', targetMargin: d.targetMargin !== null && d.targetMargin !== undefined ? +(d.targetMargin * 100).toFixed(2) : '', note: d.budgetNote || '', err: '' })
		let est = {}
		try { est = JSON.parse(d.estimateTotals || '{}') || {} } catch (e) { est = {} }
		const inp = (k, label, ph) => h('label', { class: 'clo-mini' }, label, h('input', { value: B[k], inputmode: 'decimal', placeholder: ph, oninput: (e) => { B[k] = e.target.value } }))
		return h('div', { class: 'clo-chat' }, h('h4', {}, 'Sold value and budget'),
			est.est_sell_total !== undefined || est.est_total_hours !== undefined
				? h('p', { class: 'clo-hint' }, `From the estimate at Won: ${money(est.est_sell_total) || '—'}, ${est.est_total_hours ?? '—'} h. Change it here for change orders; the estimate’s figures are kept.`)
				: h('p', { class: 'clo-hint' }, 'No estimate sheet was read for this job. Type what it was sold for so the job profit report can show its margin.'),
			h('div', { class: 'clo-minirow' }, inp('soldValue', 'Sold value ($)', 'e.g. 48100'), inp('budgetHours', 'Hour budget (h)', 'e.g. 320'), inp('targetMargin', 'Target margin (%)', 'e.g. 25')),
			h('label', { class: 'clo-mini' }, 'Note (e.g. change order)', h('input', { 'data-spell': 'on', value: B.note, style: 'width:100%', oninput: (e) => { B.note = e.target.value } })),
			B.err ? h('div', { class: 'clo-err', role: 'alert' }, B.err) : null,
			h('div', { class: 'clo-actions' }, h('button', { disabled: state.saving, onclick: async () => {
				state.saving = true; render()
				const r = await api('POST', '/office-job-budget', { jobId: d.id, soldValue: String(B.soldValue), budgetHours: String(B.budgetHours), targetMargin: String(B.targetMargin), note: B.note })
				state.saving = false
				if (!r.ok) { B.err = errText(r); render(); return }
				B.err = ''
				const rest = draftSame() // nothing else in the panel waits to be saved
				Object.assign(d, { soldValue: r.data.job.soldValue, budgetHours: r.data.job.budgetHours, targetMargin: r.data.job.targetMargin, budgetNote: r.data.job.budgetNote })
				state.data.jobs = state.data.jobs.map((j) => (j.id === d.id ? { ...j, ...r.data.job } : j))
				if (rest) panelClean()
				state.flash = 'Sold value and budget saved'; setTimeout(() => { state.flash = ''; render() }, 4000)
				refreshBehind()
				render()
			} }, 'Save sold value and budget')))
	}

	// --- QuickBooks (0.7.0, spec 07): connect each company to its QuickBooks Online file, read
	// customers, vendors and transactions hourly, link names, and add jobs as sub-customers.
	// Keys, connecting and settings only for people who see pay rates.
	const QB = () => state.qbo || (state.qbo = { data: null, err: '', msg: '', co: null, match: null, keys: null, show: 'jobs', filter: '', mon: null, month: '' })

	async function qbLoad() {
		const T = QB()
		const r = await api('GET', '/office-qbo')
		T.data = r.ok ? r.data : null
		T.err = r.ok ? '' : errText(r, 'Couldn’t load QuickBooks.')
		if (T.data && !T.keys) T.keys = { clientId: T.data.clientId || '', secret: '', env: T.data.env || 'production' }
		if (T.data && T.co === null) { const c = T.data.companies.find((x) => x.connected) || T.data.companies[0]; T.co = c ? c.companyId : null }
		render()
		if (T.co !== null) { if (T.view === 'money') qbMonth(); else qbMatch() }
	}
	async function qbMatch() {
		const T = QB()
		const c = T.data && T.data.companies.find((x) => x.companyId === T.co)
		if (!c || !c.connected) { T.match = null; render(); return }
		const r = await api('GET', '/office-qbo-matching?companyId=' + T.co)
		T.match = r.ok ? r.data : null
		if (!r.ok) T.err = errText(r)
		render()
	}
	async function qbPost(path, body, done) {
		const T = QB()
		state.saving = true; T.msg = ''; render()
		const r = await api('POST', path, body)
		state.saving = false
		if (!r.ok) { T.err = errText(r); render(); return null }
		T.err = ''
		if (done) T.msg = typeof done === 'function' ? done(r.data) : done
		await qbLoad()
		return r.data
	}
	const ago = (t) => (t ? new Date(t * 1000).toLocaleString() : 'never')

	function qbKeys() {
		const T = QB()
		const d = T.data
		const K = T.keys
		const copy = (label, v) => h('div', { class: 'clo-mini', style: 'margin:4px 0' }, h('span', {}, label), h('div', { style: 'display:flex;gap:6px' },
			h('input', { value: v, readonly: true, style: 'flex:1;margin:0', 'aria-label': label, onfocus: (e) => e.target.select() }),
			h('button', { onclick: () => { navigator.clipboard && navigator.clipboard.writeText(v); state.flash = 'Copied'; setTimeout(() => { state.flash = ''; render() }, 2000); render() } }, 'Copy')))
		return h('details', { class: 'clo-chat', open: !d.hasKeys },
			h('summary', { style: 'font-weight:bold' }, 'Intuit app keys', d.hasKeys ? h('span', { class: 'clo-hint' }, ` · saved (${d.env === 'sandbox' ? 'development keys, sandbox' : 'production keys'})`) : h('span', { class: 'clo-warn' }, ' · not set yet')),
			h('p', { class: 'clo-hint' }, 'One Intuit developer app connects every company: each company’s QuickBooks admin signs in to it once. In the app at developer.intuit.com: Settings › Redirect URIs takes the Redirect URI (on its Development tab, and on Production once Intuit has approved the app); Settings › App URLs takes the host domain, launch, disconnect and connect/reconnect URLs. Then copy the client ID and secret from Keys and credentials here.'),
			copy('Redirect URI', d.redirectUri), copy('Launch URL', d.launchUrl), copy('Disconnect URL', d.disconnectUrl),
			d.reconnectUrl ? copy('Connect/Reconnect URL', d.reconnectUrl) : null, d.hostDomain ? copy('Host domain', d.hostDomain) : null,
			d.canConnect ? [
				h('div', { class: 'clo-minirow' },
					h('label', { class: 'clo-mini' }, 'Client ID', h('input', { value: K.clientId, autocomplete: 'off', oninput: (e) => { K.clientId = e.target.value.trim() } })),
					h('label', { class: 'clo-mini' }, 'Client secret', h('input', { type: 'password', value: K.secret, autocomplete: 'new-password', placeholder: d.hasKeys ? 'saved — type to replace' : '', oninput: (e) => { K.secret = e.target.value.trim() } })),
					h('label', { class: 'clo-mini' }, 'Keys', h('select', { onchange: (e) => { K.env = e.target.value } },
						h('option', { value: 'production', selected: K.env === 'production' }, 'Production (real companies)'),
						h('option', { value: 'sandbox', selected: K.env === 'sandbox' }, 'Development (sandbox companies)')))),
				h('div', { class: 'clo-actions' }, h('button', { disabled: state.saving, onclick: () => qbPost('/office-qbo-keys', { clientId: K.clientId, secret: K.secret || null, env: K.env }, 'Keys saved').then(() => { K.secret = '' }) }, 'Save keys')),
			] : h('p', { class: 'clo-hint' }, 'Only people ticked “Sees pay rates” can change the keys or connect a company.'))
	}

	const QB_WORK = { fab: 'Fabrication', mach: 'Machining', mix: 'Fab and machining', field: 'Field', default: 'Anything else' }

	function qbCompany(c) {
		const T = QB()
		const d = T.data
		const until = c.signInUntil ? new Date(c.signInUntil * 1000).toLocaleDateString() : ''
		return h('div', { class: 'clo-chat' + (T.co === c.companyId ? ' on' : '') },
			h('h4', {}, `${c.code} · ${c.name}`),
			c.connected ? [
				h('p', {}, 'Connected to QuickBooks company ', h('strong', {}, c.qboName || '?'), c.env === 'sandbox' ? ' (sandbox)' : '',
					h('span', { class: 'clo-hint' }, ` · by ${c.connectedBy || '?'} on ${ago(c.connectedAt)}`)),
				h('p', { class: 'clo-hint' }, `Last read ${ago(c.lastSync)} · ${c.openJobsLinked} of ${c.openJobs} open jobs linked` + (until ? ` · sign-in good to ${until} (renewed by every read)` : '')),
				c.lastError ? h('div', { class: 'clo-err', role: 'alert' }, c.lastError) : null,
				h('div', { class: 'clo-actions' },
					h('button', { disabled: state.saving, onclick: () => qbPost('/office-qbo-sync', { companyId: c.companyId }, (r) => `Read: ${r.counts.customers} customers and jobs, ${r.counts.vendors} vendors, ` + (r.counts.changesOnly ? `${r.counts.transactions} transactions changed since the last read` : `${r.counts.transactions} transactions`) + (r.counts.jobsAdded ? `; ${r.counts.jobsAdded} jobs added` : '') + (r.counts.billsSent ? `; ${r.counts.billsSent} bills sent` : '') + (r.counts.billsPaid ? `; ${r.counts.billsPaid} invoices now paid` : '') + (r.counts.chargesMatched ? `; ${r.counts.chargesMatched} card receipts matched` : '')) }, state.saving ? 'Working…' : 'Read from QuickBooks now'),
					h('button', { class: T.co === c.companyId && T.view !== 'money' ? 'primary' : '', onclick: () => { T.co = c.companyId; T.match = null; T.view = 'names'; render(); qbMatch() } }, 'Names and jobs'),
					h('button', { class: T.co === c.companyId && T.view === 'money' ? 'primary' : '', onclick: () => { T.co = c.companyId; T.view = 'money'; T.mon = null; render(); qbMonth() } }, 'Bills and card charges'),
					d.canConnect ? h('button', { disabled: state.saving, onclick: () => { if (window.confirm(`Disconnect ${c.name} from QuickBooks? What was read is kept; links stay. You can connect again any time.`)) qbPost('/office-qbo-disconnect', { companyId: c.companyId }, 'Disconnected') } }, 'Disconnect') : null),
				d.canConnect ? h('div', { class: 'clo-minirow' },
					h('label', { class: 'clo-mini' }, 'Read QuickBooks from', h('input', { type: 'date', value: c.readFrom, onchange: (e) => qbPost('/office-qbo-settings', { companyId: c.companyId, readFrom: e.target.value }, 'Saved: everything from that date is read again on the next read') })),
					h('label', { style: 'display:flex;gap:8px;align-items:center;align-self:flex-end;margin-bottom:10px' },
						h('input', { type: 'checkbox', style: 'margin:0', checked: c.autoJobs, onchange: (e) => qbPost('/office-qbo-settings', { companyId: c.companyId, autoJobs: e.target.checked }, e.target.checked ? 'New jobs will be added within the hour' : 'New jobs are no longer added on their own') }),
						'Add new jobs to QuickBooks automatically')) : null,
				d.canConnect ? h('details', { class: 'clo-chat', open: !Object.keys(c.estimateItems || {}).length },
					h('summary', {}, 'Items for estimates', Object.keys(c.estimateItems || {}).length ? null : h('span', { class: 'clo-warn' }, ' · not picked yet')),
					h('p', { class: 'clo-hint' }, 'The product or service each estimate line uses, by the job’s type of work. Picked from your QuickBooks products and services (read with everything else).'),
					c.items && c.items.length ? h('div', { class: 'clo-minirow' }, Object.entries(QB_WORK).map(([k, label]) =>
						h('label', { class: 'clo-mini' }, label, h('select', { 'aria-label': 'Item for ' + label, onchange: (e) => qbPost('/office-qbo-estimate-items', { companyId: c.companyId, items: { ...(c.estimateItems || {}), [k]: e.target.value } }, 'Saved') },
							[h('option', { value: '' }, k === 'default' ? '—' : 'Same as “Anything else”')].concat(c.items.map((i) => h('option', { value: i.id, selected: (c.estimateItems || {})[k] === i.id }, i.name))))))) : h('p', { class: 'clo-hint' }, 'No products or services read yet: press Read from QuickBooks now.')) : null,
			] : [
				h('p', { class: 'clo-hint' }, 'Not connected.'),
				d.canConnect ? h('button', { class: 'primary', disabled: !d.hasKeys, onclick: () => { window.location.href = d.connectUrl.replace(/0$/, String(c.companyId)) } }, d.hasKeys ? 'Connect to QuickBooks' : 'Save the keys first') : null,
			])
	}

	// --- Bills and card charges (0.8.1): the month-end view and its settings
	async function qbMonth() {
		const T = QB()
		const c = T.data && T.data.companies.find((x) => x.companyId === T.co)
		if (!c || !c.connected) return
		if (!T.month) T.month = today().slice(0, 7)
		const r = await api('GET', `/office-qbo-month?companyId=${T.co}&month=${T.month}`)
		T.mon = r.ok ? r.data : null
		if (!r.ok) T.err = errText(r)
		render()
	}
	function qbMoney() {
		const T = QB()
		const c = T.data.companies.find((x) => x.companyId === T.co)
		if (!c || !c.connected) return null
		const m = T.mon
		if (!m) return h('p', {}, 'Loading…')
		const seer = T.data.canConnect
		const post = async (path, body, done) => { const r = await qbPost(path, body, done); await qbMonth(); return r }
		const set = (settings) => post('/office-qbo-purchase-settings', { companyId: T.co, settings }, 'Saved')
		const pick = (list, cur, label, on, blank) => h('select', { 'aria-label': label, disabled: !seer || state.saving, onchange: (e) => on(e.target.value) },
			[h('option', { value: '' }, blank)].concat(list.map((a) => h('option', { value: a.id, selected: a.id === cur }, a.name + (a.type === 'Cost of Goods Sold' || a.type === 'Credit Card' ? '' : ' · ' + a.type.toLowerCase())))))
		const act = (id, action, qboId) => post('/office-qbo-receipt', { id, action, qboId }, (r) => r.notes.join(' ') || 'Done')
		const open = (x) => async () => {
			if (!leavePanel()) return
			state.rf = { ...state.rf, company: '', month: '', status: 'all', how: '', q: '' }
			state.tab = 'receipts'
			await loadReceipts()
			const row = (state.rrows || []).find((y) => y.id === x.id)
			if (row) edit('receipt', row)
			render()
		}
		const S = m.settings
		const noAcct = !S.job || !S.overhead
		const sup = m.suppliers.filter((x) => x.account)
		const settings = h('details', { class: 'clo-chat', open: noAcct || m.cards.some((x) => !x.account) || !!T.setOpen, ontoggle: (e) => { T.setOpen = e.target.open } },
			h('summary', { style: 'font-weight:bold' }, 'Accounts for bills and cards', noAcct ? h('span', { class: 'clo-warn' }, ' · not picked yet') : null),
			m.costAccounts.length ? null : h('p', { class: 'clo-warn' }, 'No accounts read yet: press Read from QuickBooks now.'),
			h('div', { class: 'clo-minirow' },
				h('label', { class: 'clo-mini' }, 'Invoices on jobs', pick(m.costAccounts, S.job, 'Account for jobs', (v) => set({ job: v }), 'Pick the category…')),
				h('label', { class: 'clo-mini' }, 'Invoices on overhead', pick(m.costAccounts, S.overhead, 'Account for overhead', (v) => set({ overhead: v }), 'Pick the category…'))),
			h('h4', {}, 'Suppliers with their own category'),
			h('p', { class: 'clo-hint' }, 'For a supplier whose invoices usually go somewhere else, such as an outside machine shop. One invoice can still be changed on the receipt itself.'),
			sup.map((x) => h('div', { class: 'clo-minirow' }, h('span', { style: 'min-width:180px' }, x.name), pick(m.costAccounts, x.account, 'Category for ' + x.name, (v) => set({ suppliers: { [x.id]: v } }), 'The usual one (remove)'))),
			seer && m.suppliers.length > sup.length ? h('div', { class: 'clo-minirow' },
				h('select', { 'aria-label': 'Supplier', onchange: (e) => { T.newSup = e.target.value; render() } }, [h('option', { value: '' }, 'Add a supplier…')].concat(m.suppliers.filter((x) => !x.account).map((x) => h('option', { value: x.id, selected: String(x.id) === T.newSup }, x.name)))),
				T.newSup ? pick(m.costAccounts, '', 'Category', (v) => { const id = T.newSup; T.newSup = ''; return set({ suppliers: { [id]: v } }) }, 'Pick the category…') : null) : null,
			h('h4', {}, 'Company cards'),
			m.cards.length ? m.cards.map((x) => h('div', { class: 'clo-minirow' }, h('span', { style: 'min-width:180px' }, x.card), pick(m.cardAccounts, x.account, 'Account of card ' + x.card, (v) => set({ cards: { [x.card]: v } }), 'Pick the card’s account…')))
				: h('p', { class: 'clo-hint' }, 'No cards yet. List them on the Companies tab.'),
			h('label', { class: 'clo-check' }, h('input', { type: 'checkbox', disabled: !seer, checked: S.autoBills, onchange: (e) => set({ autoBills: e.target.checked }) }), ' Send new supplier invoices to QuickBooks automatically, every hour'),
			seer ? null : h('p', { class: 'clo-hint' }, 'Only people ticked “Sees pay rates” can change these.'))
		const ready = m.bills.filter((x) => !x.errors.length && !x.expenses.length)
		const why = { amount: 'No amount on the receipt', card: 'Pick the card’s account above', none: 'No charge fits. It may still be in For review', one: 'One charge fits; matched at the next read', several: 'More than one fits', otherjob: 'The charge has another job on it' }
		const small = (label, on) => h('button', { disabled: state.saving, onclick: (e) => { e.stopPropagation(); on() } }, label)
		return h('div', { style: 'margin-top:16px' },
			h('h3', {}, `${c.code}: bills and card charges`),
			h('div', { class: 'clo-toolbar' },
				h('input', { type: 'month', 'aria-label': 'Month', value: T.month, onchange: (e) => { T.month = e.target.value; T.mon = null; render(); qbMonth() } }),
				h('span', { class: 'clo-hint' }, `Charges with no receipt: ${m.chargesNoReceipt.length} · Receipts with no charge: ${m.receiptsNoCharge.length} · Matched: ${m.matched}`),
				h('button', { style: 'margin-left:auto', disabled: state.saving, onclick: () => post('/office-qbo-month-save', { companyId: T.co, month: T.month }, (r) => 'Saved to ' + r.path + (r.note ? '. ' + r.note : '')) }, 'Save as .ods')),
			settings,
			m.look.length ? [h('h4', {}, 'Needs a look'), table([
				['Date', (x) => fmtDay(x.docDate)], ['Vendor', (x) => x.vendor + (x.invoiceNumber ? ' #' + x.invoiceNumber : '')], ['Amount', (x) => money2(x.amount)], ['What', (x) => h('div', { style: 'white-space:normal;max-width:620px' }, x.text)],
				['', (x) => (x.attach ? small('Attach again', () => act(x.id, 'attach')) : (x.sameAs || []).map((s) => h('div', {}, small('Same as ' + s.name, () => post('/office-supplier-name', { supplierId: s.id, receiptId: x.id }, `“${x.vendor}” is remembered as ${s.name}`)))))]], m.look, (x) => open(x)())] : null,
			h('h4', {}, 'Supplier invoices not in QuickBooks'),
			m.bills.length ? [
				h('div', { class: 'clo-actions' }, h('button', { class: 'primary', disabled: state.saving || !ready.length, onclick: () => { if (window.confirm(`Send ${ready.length} supplier ${ready.length === 1 ? 'invoice' : 'invoices'} to QuickBooks as bills?`)) post('/office-qbo-send-bills', { companyId: T.co }, (r) => `Sent ${r.sent}` + (r.linked ? `, linked ${r.linked} QuickBooks already had` : '') + (r.failed.length ? '. Not sent: ' + r.failed.join('; ') : '')) } }, `Send all ready (${ready.length})`)),
				table([
					['Date', (x) => fmtDay(x.docDate)], ['Supplier', (x) => [h('strong', {}, x.vendor || '?'), x.invoiceNumber ? ' #' + x.invoiceNumber : '']], ['Job', (x) => jobLink(x.jobId, x.jobLabel)], ['Amount', (x) => money2(x.amount)], ['Due', (x) => (x.dueDate ? fmtDay(x.dueDate) : '')],
					['Category', (x) => x.account || h('span', { class: 'clo-warn' }, 'none')],
					['', (x) => (x.errors.length ? h('div', { class: 'clo-warn', style: 'white-space:normal;max-width:420px' }, x.errors.join(' ')) : x.expenses.length ? h('span', { class: 'clo-warn' }, 'QuickBooks may already have its payment. Open it to decide.') : small('Send', () => act(x.id, 'send')))],
				], m.bills, (x) => open(x)())] : h('p', { class: 'clo-hint' }, 'None. Every open supplier invoice is in QuickBooks.'),
			h('h4', {}, 'Charges with no receipt'),
			m.chargesNoReceipt.length ? table([
				['Date', (x) => fmtDay(x.date)], ['Card', (x) => x.account || ''], ['Payee', (x) => x.party || ''], ['Amount', (x) => money2(x.total)], ['Category', (x) => x.categories.join(', ')], ['Job', (x) => x.jobs.flatMap((l, i) => [i ? ', ' : '', jobLink((x.jobIds || [])[i], l)])],
				['Receipts that fit', (x) => x.fits.map((f) => h('div', {}, small(`${f.vendor || 'Receipt'} · ${fmtDay(f.docDate)}`, () => act(f.id, 'link', x.id)), f.jobLabel ? [' ', jobLink(f.jobId, f.jobLabel)] : null))],
			], m.chargesNoReceipt, () => {}) : h('p', { class: 'clo-hint' }, m.cards.some((x) => x.account) ? 'None this month.' : 'Pick each card’s account above to see its charges.'),
			h('h4', {}, 'Card receipts with no charge'),
			m.receiptsNoCharge.length ? table([
				['Date', (x) => fmtDay(x.docDate)], ['Card', (x) => x.card || ''], ['Vendor', (x) => x.vendor || ''], ['Amount', (x) => money2(x.amount)], ['Job', (x) => jobLink(x.jobId, x.jobLabel)], ['Who', (x) => x.personName || ''],
				['Why', (x) => [h('div', { class: 'clo-hint' }, x.note || (x.state === 'off' ? 'Unlinked by the office' : why[x.why]))].concat(x.charges.map((g) => h('div', {}, small(`This charge: ${fmtDay(g.date)} ${g.party}`, () => act(x.id, 'link', g.id)), g.jobs.map((l, i) => [i ? ', ' : ' ', jobLink((g.jobIds || [])[i], l)]))))],
			], m.receiptsNoCharge, (x) => open(x)()) : h('p', { class: 'clo-hint' }, 'None this month.'))
	}

	function qbMatching() {
		const T = QB()
		const m = T.match
		const c = T.data.companies.find((x) => x.companyId === T.co)
		if (!c || !c.connected) return null
		if (!m) return h('p', {}, 'Loading names…')
		const f = T.filter.toLowerCase()
		const hit = (...xs) => !f || xs.some((x) => String(x || '').toLowerCase().includes(f))
		const pick = (list, cur, label, onpick) => h('select', { 'aria-label': label, onclick: (e) => e.stopPropagation(), onchange: (e) => onpick(e.target.value) },
			[h('option', { value: '', selected: !cur }, cur ? 'Unlink' : 'Pick from QuickBooks…')].concat(list.map((o) => h('option', { value: o.id, selected: cur === o.id }, o.name + (o.active ? '' : ' (inactive)')))))
		const how = (x) => (x.how ? h('div', { class: 'clo-hint' }, { name: 'matched by name', hand: 'linked by hand', created: 'added from CrewLedger' }[x.how] || x.how) : null)
		const link = (kind, key, qboId) => qbPost('/office-qbo-link', { companyId: T.co, kind, key, qboId: qboId || null }, qboId ? 'Linked' : 'Unlinked').then(qbMatch)
		const unJobs = m.jobs.filter((j) => j.status === 'open' && !j.qboId).length
		const views = [['jobs', `Jobs (${m.jobs.filter((j) => !j.qboId).length} not linked)`], ['customers', `Customers (${m.customers.filter((x) => !x.qboId).length} not linked)`], ['vendors', `Suppliers (${m.vendors.filter((x) => !x.qboId).length} not linked)`]]
		let body
		if (T.show === 'jobs') {
			body = [
				h('p', { class: 'clo-hint' }, 'Each job is a sub-customer of its customer in QuickBooks, named with the job number first. Jobs already in QuickBooks are linked when their name starts with the job number. Sending adds the customer too if QuickBooks doesn’t have it.'),
				unJobs ? h('button', { disabled: state.saving, onclick: () => { if (window.confirm(`Add ${unJobs} open jobs to QuickBooks as sub-customers?`)) qbPost('/office-qbo-push-jobs', { companyId: T.co }, (r) => `Added ${r.sent.length} jobs` + (r.failed.length ? '. Not added: ' + r.failed.join('; ') : '')).then(qbMatch) } }, `Send all ${unJobs} open jobs not in QuickBooks`) : null,
				table([
					['Job', (j) => [h('strong', {}, jobLink(j.jobId, j.number)), h('div', { class: 'clo-hint' }, [j.customer, j.description].filter(Boolean).join(' · '))]],
					['Status', (j) => j.status],
					['In QuickBooks', (j) => [j.qboName ? h('span', {}, j.qboName) : h('span', { class: 'clo-warn' }, 'not linked'), how(j)]],
					['', (j) => h('div', { style: 'display:flex;gap:6px;flex-wrap:wrap' },
						j.qboId ? null : h('button', { disabled: state.saving, title: 'Adds “' + j.sendAs + '” under the customer', onclick: (e) => { e.stopPropagation(); qbPost('/office-qbo-push-job', { jobId: j.jobId }, 'Added ' + j.sendAs).then(qbMatch) } }, 'Send to QuickBooks'),
						pick(m.qboJobs, j.qboId, 'QuickBooks job for ' + j.number, (v) => link('job', String(j.jobId), v)))],
				], m.jobs.filter((j) => hit(j.number, j.customer, j.description, j.qboName)).map((j) => ({ ...j, id: j.jobId })), () => {}),
			]
		} else if (T.show === 'customers') {
			body = [
				h('p', { class: 'clo-hint' }, 'QuickBooks keeps the customer list. Job customers are linked by name (case, punctuation and Inc/LLC ignored). Pick by hand when the names differ.'),
				table([
					['Customer in CrewLedger', (x) => [h('strong', {}, x.name), h('div', { class: 'clo-hint' }, x.jobs === 1 ? '1 job' : x.jobs + ' jobs')]],
					['In QuickBooks', (x) => [x.qboName ? x.qboName : h('span', { class: 'clo-warn' }, 'not linked'), how(x)]],
					['', (x) => pick(m.qboCustomers, x.qboId, 'QuickBooks customer for ' + x.name, (v) => link('customer', x.name, v))],
				], m.customers.filter((x) => hit(x.name, x.qboName)).map((x) => ({ ...x, id: x.key })), () => {}),
			]
		} else {
			body = [
				h('p', { class: 'clo-hint' }, 'Suppliers ticked for this company, linked to QuickBooks vendors by name. Their invoices go to the vendor as bills (Bills and card charges); you pay them in QuickBooks.'),
				table([
					['Supplier', (x) => h('strong', {}, x.name)],
					['In QuickBooks', (x) => [x.qboName ? x.qboName : h('span', { class: 'clo-warn' }, 'not linked'), how(x)]],
					['', (x) => h('div', { style: 'display:flex;gap:6px;flex-wrap:wrap' },
						x.qboId ? null : h('button', { disabled: state.saving, onclick: (e) => { e.stopPropagation(); qbPost('/office-qbo-push-vendor', { companyId: T.co, supplierId: x.supplierId }, 'Added ' + x.name).then(qbMatch) } }, 'Add to QuickBooks'),
						pick(m.qboVendors, x.qboId, 'QuickBooks vendor for ' + x.name, (v) => link('vendor', String(x.supplierId), v)))],
				], m.vendors.filter((x) => hit(x.name, x.qboName)).map((x) => ({ ...x, id: x.supplierId })), () => {}),
			]
		}
		return h('div', { style: 'margin-top:16px' },
			h('h3', {}, `${c.code}: names and jobs`),
			h('div', { class: 'clo-toolbar' }, views.map(([k, l]) => h('button', { class: T.show === k ? 'primary' : '', onclick: () => { T.show = k; render() } }, l)),
				h('input', { type: 'search', placeholder: 'Find…', 'aria-label': 'Find', value: T.filter, style: 'margin-left:auto', oninput: (e) => { T.filter = e.target.value; render() } })),
			body)
	}

	function viewQbo() {
		const T = QB()
		if (!T.data && !T.err) { qbLoad(); return [h('p', {}, 'Loading…')] }
		if (!T.data) return [h('div', { class: 'clo-err', role: 'alert' }, T.err)]
		return [
			h('p', { class: 'clo-hint' }, 'CrewLedger reads QuickBooks every hour: customers, vendors, invoices, payments, bills and expenses. It adds customers, jobs, vendors, estimates and bills, and puts the job and the photo on card charges. It never deletes anything in QuickBooks. Card charges still waiting in the bank feed’s “For review” list show up once they are accepted.'),
			T.err ? h('div', { class: 'clo-err', role: 'alert' }, T.err) : null,
			T.msg ? h('div', { class: 'clo-note', role: 'status' }, T.msg) : null,
			qbKeys(),
			T.data.companies.map(qbCompany),
			T.view === 'money' ? qbMoney() : qbMatching(),
		]
	}

	// QuickBooks on the job panel: invoiced, paid, open balance and job costs, or a button to add the job.
	// 0.8.0: the job's estimate in QuickBooks (status read live), Send or Update while it's Pending
	function estimateRow(x, d, Q) {
		const e = x.estimate
		const send = async () => {
			state.saving = true; render()
			const r = await api('POST', '/office-qbo-push-estimate', { jobId: d.id })
			state.saving = false
			Q.data = null; Q.err = r.ok ? '' : errText(r)
			if (r.ok) { state.flash = r.data.updated ? 'Estimate updated in QuickBooks' : 'Estimate sent to QuickBooks'; setTimeout(() => { state.flash = ''; render() }, 4000) }
			render()
		}
		if (!e) {
			return h('div', { class: 'clo-minirow' }, h('span', { class: 'clo-hint' }, x.estimateReady.length ? 'No estimate in QuickBooks: ' + x.estimateReady.join(' ') : 'No estimate in QuickBooks yet.'),
				!x.estimateReady.length ? h('button', { disabled: state.saving, onclick: send }, 'Send estimate') : null)
		}
		const open = e.status === 'Pending'
		return h('div', { class: 'clo-minirow' },
			h('span', {}, 'Estimate ', h('strong', {}, e.number || e.qboId), ` · ${money(e.total)} · `, h('strong', { class: open ? '' : 'clo-hint' }, e.error ? 'couldn’t read it: ' + e.error : e.status), h('span', { class: 'clo-hint' }, ' · sent ' + ago(e.sentAt))),
			open && !e.error ? h('button', { disabled: state.saving || x.estimateReady.length > 0, title: x.estimateReady.join(' '), onclick: send }, 'Update estimate') : null,
			!open && !e.error ? h('span', { class: 'clo-hint' }, 'It’s past Pending in QuickBooks, so CrewLedger leaves it alone.') : null)
	}

	function jobQboSection() {
		const d = state.draft
		const Q = state.jobQbo && state.jobQbo.id === d.id ? state.jobQbo : (state.jobQbo = { id: d.id, data: null, err: '' })
		if (!Q.data && !Q.err && !Q.loading) {
			Q.loading = true
			api('GET', '/office-qbo-job?jobId=' + d.id).then((r) => { Q.loading = false; Q.data = r.ok ? r.data : null; Q.err = r.ok ? '' : errText(r); render() })
		}
		if (!Q.data) return Q.err ? h('div', { class: 'clo-err' }, Q.err) : null
		const x = Q.data
		if (!x.connected) return null
		const f = x.figures
		return h('div', { class: 'clo-chat' }, h('h4', {}, 'QuickBooks'),
			x.linked ? [
				h('p', { class: 'clo-hint' }, 'Linked to ', h('strong', {}, x.qboName || '?'), ' · read ' + ago(x.lastSync)),
				h('div', { class: 'clo-minirow' },
					h('label', { class: 'clo-mini' }, 'Invoiced', h('strong', {}, money(f.invoiced))),
					h('label', { class: 'clo-mini' }, 'Paid', h('strong', {}, money(f.paid))),
					h('label', { class: 'clo-mini' }, 'Open balance', h('strong', {}, money(f.balance))),
					h('label', { class: 'clo-mini' }, 'Job costs in QuickBooks', h('strong', {}, money(f.costs)))),
				f.invoices.length ? table([['Invoice', (i) => i.doc || '—'], ['Date', (i) => fmtDay(i.date)], ['Amount', (i) => money(i.amount)], ['Open', (i) => (i.balance ? money(i.balance) : 'paid')]],
					f.invoices.map((i, n) => ({ ...i, id: 'i' + n })), () => {}) : h('p', { class: 'clo-hint' }, 'No invoices on this job in QuickBooks yet.'),
				estimateRow(x, d, Q),
			] : [
				h('p', { class: 'clo-hint' }, 'Not in QuickBooks yet. Sending adds “' + x.sendAs + '” under its customer (and the customer, if QuickBooks doesn’t have it)'
					+ (x.estimateReady.length ? ', without an estimate: ' + x.estimateReady.join(' ') : ', with its estimate (turn it into invoices in QuickBooks).')),
				h('button', { disabled: state.saving, onclick: async () => {
					state.saving = true; render()
					const r = await api('POST', '/office-qbo-push-job', { jobId: d.id })
					state.saving = false
					Q.data = null; Q.err = r.ok ? '' : errText(r)
					if (r.ok) {
						const e = r.data.estimate
						state.flash = 'Added to QuickBooks' + (e && !e.errors.length ? ' with its estimate' : e ? ' (no estimate: ' + e.errors.join(' ') + ')' : '')
						setTimeout(() => { state.flash = ''; render() }, 6000)
					}
					render()
				} }, 'Send to QuickBooks'),
			])
	}

	function rpMonth() {
		const d = RP().data
		if (!d.rows.length) return []
		const cols = [['Month', (r) => h('strong', {}, r.month)], ['Income', (r) => money(r.income)], ['Cost of goods sold', (r) => money(r.cogs)], ['Gross profit', (r) => money(r.gross)], ['Overhead', (r) => money(r.overhead)],
			['Net', (r) => h('strong', { class: r.net < 0 ? 'clo-warn' : '' }, money(r.net))], ['Job hours', (r) => hTxt(r.jobHours)], ['Paid hours', (r) => hTxt(r.paid)], ['Utilization', (r) => pctTxt(r.utilization)],
			['Gross / job hour', (r) => usd(r.grossPerHour)], ['Break-even / job hour', (r) => usd(r.breakEven)]]
		return [table(cols, d.rows.concat(d.totals ? [d.totals] : []).map((r, i) => ({ ...r, id: 'm' + i })), () => {})]
	}

	function rpCommission() {
		const T = RP()
		const d = T.data
		const cid = Number(T.company)
		const cur = (T.meta.commissionPct || {})[cid]
		T.pct = T.pctFor === cid ? T.pct : (T.pctFor = cid, cur === null || cur === undefined ? '' : String(cur))
		return [
			h('div', { class: 'clo-minirow' },
				h('label', { class: 'clo-mini' }, 'Sales rep commission (%)', h('input', { value: T.pct, inputmode: 'decimal', placeholder: 'e.g. 5', oninput: (e) => { T.pct = e.target.value } })),
				h('button', { style: 'align-self:flex-end', disabled: state.saving, onclick: async () => {
					const r = await api('POST', '/office-report-commission', { companyId: cid, pct: T.pct })
					if (!r.ok) { T.err = errText(r); render(); return }
					T.meta.commissionPct = { ...(T.meta.commissionPct || {}), [cid]: T.pct === '' ? null : Number(T.pct.replace('%', '')) }
					rpLoad()
				} }, 'Save')),
			h('p', {}, h('strong', {}, d.rep), d.totals ? ` · ${d.totals.jobs} jobs · paid in range ${money(d.totals.paid)}` + (d.totals.commission !== null ? ` · commission ${money(d.totals.commission)}` : '') : ''),
			table([
				['Job', (r) => [h('strong', {}, jobLink(r.jobId, r.number)), h('div', { class: 'clo-hint' }, [r.customer, r.description].filter(Boolean).join(' · '))]],
				['Status', (r) => r.status], ['Sold', (r) => money(r.sold)], ['Invoiced', (r) => money(r.invoiced)], ['Paid in range', (r) => h('strong', {}, money(r.paid))], ['Open balance', (r) => money(r.balance)],
				...(d.pct !== null ? [['Commission', (r) => money(r.commission)]] : []),
			], d.rows.map((r) => ({ ...r, id: r.jobId })), () => {}),
		]
	}

	// --- Job dashboard: a report until 0.8.13, a tab of its own beside Jobs since 0.8.14. Same people, same cards;
	// it keeps its own company, dates and open or closed, apart from the ones on Reports.
	const DB = () => state.dash || (state.dash = { meta: null, data: null, err: '', company: 'all', from: yearNow() + '-01-01', to: today(), which: 'closed', loading: false })
	async function dashMeta() {
		const T = DB()
		const r = await api('GET', '/office-reports')
		T.meta = r.ok ? r.data : null
		T.err = r.ok ? '' : errText(r, 'Couldn’t load the job dashboard.')
		render()
		if (T.meta) dashLoad()
	}
	async function dashLoad() {
		const T = DB()
		T.loading = true; render()
		const r = await api('GET', `/office-report?report=dashboard&company=${T.company}&from=${T.from}&to=${T.to}&which=${T.which}`)
		T.loading = false
		T.data = r.ok ? r.data : null
		T.err = r.ok ? '' : errText(r, 'Couldn’t load the job dashboard.')
		render()
	}
	function viewDashboard() {
		const T = DB()
		if (!T.meta && !T.err) { dashMeta(); return [h('p', {}, 'Loading…')] }
		if (!T.meta) return [h('div', { class: 'clo-err', role: 'alert' }, T.err)]
		const set = (k, v) => { T[k] = v; dashLoad() }
		const date = (k, label) => h('label', { class: 'clo-hint', style: 'display:flex;gap:6px;align-items:center' }, label === 'From' ? '' : 'and',
			h('input', { type: 'date', 'aria-label': label, value: T[k], style: 'margin:0', onchange: (e) => set(k, e.target.value) }))
		return [
			h('div', { class: 'clo-toolbar' },
				h('select', { 'aria-label': 'Company', onchange: (e) => set('company', e.target.value) },
					[h('option', { value: 'all', selected: T.company === 'all' }, T.meta.combinedName + ' (combined)')].concat(T.meta.companies.map((c) =>
						h('option', { value: String(c.id), selected: T.company === String(c.id) }, `${c.code} · ${c.name}`)))),
				h('select', { 'aria-label': 'Which jobs', onchange: (e) => set('which', e.target.value) },
					h('option', { value: 'closed', selected: T.which === 'closed' }, 'Jobs closed between'),
					h('option', { value: 'open', selected: T.which === 'open' }, 'Open jobs, to date')),
				T.which === 'open' ? null : [date('from', 'From'), date('to', 'To')]),
			T.err ? h('div', { class: 'clo-err', role: 'alert' }, T.err) : null,
			T.data && T.data.notes && T.data.notes.length ? h('div', { class: 'clo-hint' }, T.data.notes.map((n) => h('p', { style: 'margin:2px 0' }, n))) : null,
			T.loading && !T.data ? h('p', {}, 'Working it out…') : T.data ? dashCards() : null,
		]
	}

	function dashCards() {
		const d = DB().data
		const L = d.withLabor
		const jobFolder = (jobId) => { const j = state.data && state.data.jobs ? state.data.jobs.find((x) => x.id === jobId) : null; return j ? j.folderPath : null }
		function bar(label, value, budget, fmt, overLabel) {
			if (budget === null || budget === undefined || budget === 0) {
				return h('div', { class: 'clo-dash-metric' },
					h('div', { class: 'clo-dash-label' }, label),
					h('div', { class: 'clo-dash-value' }, fmt(value)),
					h('div', { class: 'clo-hint' }, 'no budget set'))
			}
			const pct = Math.min(value / budget, 2)
			const over = value > budget
			return h('div', { class: 'clo-dash-metric' },
				h('div', { class: 'clo-dash-label' }, label, h('span', { class: 'clo-hint', style: 'margin-left:6px' }, fmt(value) + ' / ' + fmt(budget))),
				h('div', { class: 'clo-dash-bar-bg' },
					h('div', { class: 'clo-dash-bar' + (over ? ' clo-dash-over' : ''), style: 'width:' + Math.round(Math.min(pct, 1) * 100) + '%' })),
				over ? h('div', { class: 'clo-warn', style: 'font-size:0.85em' }, overLabel || ('+' + fmt(value - budget) + ' over budget')) : null)
		}
		function card(r) {
			const fp = jobFolder(r.jobId)
			const sold = r.sold !== null ? money(r.sold) : null
			const totalCost = r.materials + (L ? r.labor + r.otCost : 0)
			return h('div', { class: 'clo-dash-card' },
				h('div', { class: 'clo-dash-head' },
					h('strong', {}, jobById(r.jobId) ? numberLink(r.number, 'Open job ' + r.number, () => openJob(r.jobId)) : r.number),
					h('span', { class: 'clo-hint', style: 'margin-left:6px' }, [r.company, r.customer, r.description].filter(Boolean).join(' \u00b7 ')),
					fp ? h('a', { class: 'clo-back', href: filesUrl(fp), target: '_blank', rel: 'noopener', style: 'margin-left:auto', onclick: (e) => e.stopPropagation() }, 'Files \u2197') : null),
				h('div', { class: 'clo-dash-body' },
					h('div', { class: 'clo-dash-col' },
						h('div', { class: 'clo-dash-metric' },
							h('div', { class: 'clo-dash-label' }, 'Sold'),
							h('div', { class: 'clo-dash-value' + (sold === null ? ' clo-warn' : '') }, sold || 'not set')),
						bar('Hours', r.hours, r.budgetHours, hTxt, r.hoursOver > 0 ? '+' + hTxt(r.hoursOver) + ' h over budget' : null),
						r.pendingHours > 0 ? h('div', { class: 'clo-hint', style: 'font-size:0.85em' }, hTxt(r.pendingHours) + ' h not yet approved') : null),
					h('div', { class: 'clo-dash-col' },
						h('div', { class: 'clo-dash-metric' },
							h('div', { class: 'clo-dash-label' }, 'Materials and receipts'),
							h('div', { class: 'clo-dash-value' }, money(r.materials)),
							r.committed > 0 ? h('div', { class: 'clo-hint', style: 'font-size:0.85em' }, money(r.committed) + ' on open POs') : null),
						L ? h('div', { class: 'clo-dash-metric' },
							h('div', { class: 'clo-dash-label' }, 'Labor cost'),
							h('div', { class: 'clo-dash-value' }, money(r.labor + r.otCost))) : null,
						sold !== null ? h('div', { class: 'clo-dash-metric' },
							h('div', { class: 'clo-dash-label' }, L ? 'Remaining' : 'Sold less materials'),
							h('div', { class: 'clo-dash-value' + (r.sold - totalCost < 0 ? ' clo-warn' : '') }, money(r.sold - totalCost)),
							r.sold > 0 ? h('div', { class: 'clo-dash-bar-bg' },
								h('div', { class: 'clo-dash-bar' + (totalCost > r.sold ? ' clo-dash-over' : ''), style: 'width:' + Math.round(Math.min(totalCost / r.sold, 1) * 100) + '%' })) : null) : null),
				),
				L && r.margin !== null ? h('div', { class: 'clo-dash-foot' },
					h('span', {}, 'Margin: ', h('strong', { class: r.marginVsTarget < 0 ? 'clo-warn' : '' }, pctTxt(r.margin)),
						r.targetMargin !== null ? h('span', { class: 'clo-hint', style: 'margin-left:6px' }, 'target ' + pctTxt(r.targetMargin)) : null),
					r.perHour !== null ? h('span', { style: 'margin-left:auto' }, usd(r.perHour) + '/h') : null) : null)
		}
		return [
			h('style', {}, `
.clo-dash-card { border: 1px solid var(--color-border); border-radius: 8px; padding: 12px; margin-bottom: 10px; }
.clo-dash-head { display: flex; align-items: center; flex-wrap: wrap; gap: 4px; margin-bottom: 8px; }
.clo-dash-body { display: flex; gap: 16px; flex-wrap: wrap; }
.clo-dash-col { flex: 1; min-width: 200px; display: flex; flex-direction: column; gap: 8px; }
.clo-dash-metric { }
.clo-dash-label { font-size: 0.85em; color: var(--color-text-maxcontrast); }
.clo-dash-value { font-size: 1.1em; font-weight: 600; }
.clo-dash-bar-bg { height: 6px; background: var(--color-background-dark); border-radius: 3px; margin-top: 2px; }
.clo-dash-bar { height: 100%; background: var(--color-primary); border-radius: 3px; transition: width 0.3s; }
.clo-dash-bar.clo-dash-over { background: var(--color-warning); }
.clo-dash-foot { display: flex; align-items: center; margin-top: 8px; padding-top: 8px; border-top: 1px solid var(--color-border); font-size: 0.9em; }
`),
			L ? null : h('p', { class: 'clo-hint' }, 'Labor cost and margin are only shown to people ticked "Sees pay rates".'),
			d.rows.length === 0 ? h('p', { class: 'clo-hint' }, 'No jobs in this range.') : d.rows.map((r) => card(r)),
		]
	}

	function render() {
		const root = document.getElementById('crewledger-office')
		if (!root) return
		let body
		if (state.error && !state.data) body = h('div', { class: 'clo-err' }, state.error)
		else if (!state.data) body = h('p', {}, 'Loading…')
		else {
			const noCompanies = state.data.companies.length === 0
			body = [
				noCompanies && isOffice() && !['load', 'companies'].includes(state.tab)
					? h('div', { class: 'clo-note' }, 'Start by adding your companies, or load a setup file.') : null,
				h('div', { class: 'clo-main' + (state.editing ? (state.editing === 'labor' ? ' with-panel wide' : ' with-panel') : '') },
					h('section', {}, ({ approve: viewApprove, quotes: viewQuotes, jobs: viewJobs, dashboard: viewDashboard, receipts: viewReceipts, purchasing: viewPurchasing, people: viewPeople, pto: viewPto, rates: viewRates, labor: viewLabor, reports: viewReports, qbo: viewQbo, companies: viewCompanies, load: viewLoad })[state.tab]()),
					panel()),
			]
		}
		const active = document.activeElement
		const focusKey = active && root.contains(active) ? (active.id || active.getAttribute('aria-label')) : null
		const caret = focusKey && active.selectionStart !== undefined ? active.selectionStart : null
		const tabs = isStaff()
			? [['quotes', 'Quotes'], ['jobs', 'Jobs'], ['dashboard', 'Job dashboard'], ['receipts', 'Receipts'], ['purchasing', 'Purchasing'], ['reports', 'Reports'], ['qbo', 'QuickBooks']]
			: !state.data || isOffice()
			? []
				.concat(canApprove() || canPayroll() ? [['approve', 'Approve time']] : [])
				.concat([['quotes', 'Quotes'], ['jobs', 'Jobs'], ['dashboard', 'Job dashboard'], ['receipts', 'Receipts'], ['purchasing', 'Purchasing'], ['reports', 'Reports']])
				.concat(canAdmin() ? [['people', 'People']] : [])
				.concat(canPayroll() ? [['pto', 'PTO']] : [])
				.concat(state.data && (state.data.seesRates || state.data.ratesNobodyYet) ? [['rates', 'Pay rates']] : [])
				.concat(state.data && state.data.seesRates ? [['labor', 'Labor cost']] : [])
				.concat([['qbo', 'QuickBooks']])
				.concat(canAdmin() ? [['companies', 'Companies'], ['load', 'Back up and load']] : [])
			: [['quotes', 'Quotes']]
		if (tabs.length && !tabs.some(([k]) => k === state.tab)) state.tab = tabs[0][0]
		hideTip()
		root.replaceChildren(...[
			h('header', { class: 'clo-head' },
				h('h2', {}, 'CrewLedger office'),
				h('nav', { class: 'clo-tabs', 'aria-label': 'Office sections' }, tabs.map(([k, l]) =>
					h('button', { class: state.tab === k ? 'on' : '', 'aria-current': state.tab === k ? 'page' : null, onclick: leaving(() => openTab(k)) }, l))),
				state.flash ? h('span', { class: 'clo-flash', role: 'status' }, state.flash) : null,
				h('a', { class: 'clo-back', href: OC.generateUrl('/apps/crewledger/') }, 'My time')),
			body,
		].flat(Infinity).filter(Boolean))
		if (focusKey) {
			const el = document.getElementById(focusKey) || root.querySelector(`[aria-label="${focusKey}"]`)
			if (el) {
				el.focus()
				if (caret !== null && el.setSelectionRange) el.setSelectionRange(caret, caret)
			}
		}
		panelWatch()
		syncHash()
	}

	// A tab button, or Back and Forward (0.8.10: moved here from the button)
	function openTab(k) {
		state.tab = k; state.editing = null; state.error = state.data ? '' : state.error
		if (k === 'pto') P().data = null
		if (k === 'rates') R().data = null
		if (k === 'labor') { LC().data = null; LC().co = null }
		if (k === 'qbo') { QB().data = null; QB().match = null; QB().msg = ''; QB().err = '' }
		if (k === 'dashboard') { DB().meta = null; DB().data = null; DB().err = '' }
		if (k === 'reports') { RP().meta = null; RP().data = null; RP().msg = null; RP().err = '' }
		if (k === 'purchasing') { PU().msg = ''; PU().err = ''; PU().pos = null; PU().suppliers = null }
		render()
		if (k === 'approve') apprInit()
	}

	document.addEventListener('DOMContentLoaded', load)
})()
