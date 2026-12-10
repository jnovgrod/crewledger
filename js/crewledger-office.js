/**
 * SPDX-FileCopyrightText: 2026 Jordan Novgrod
 * SPDX-License-Identifier: AGPL-3.0-or-later
 *
 * Office setup page (desktop): jobs, people, companies and loading a setup file.
 */
(function () {
	'use strict'

	const { h, api, prepareFile, uploadFile } = window.CrewLedger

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
	}
	const isOffice = () => state.data && state.data.role !== 'followup'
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
			['siteState', 'Job site state', 'text', 'Two letters, e.g. MD'],
			['salesRef', 'Sales reference', 'text', 'Sales rep’s job number'],
			['prevailing', 'Prevailing wage job', 'check'],
			...(state.draft && state.draft.prevailing ? [
				['pwDetermination', 'Wage determination number', 'text', 'e.g. the number on the determination in the contract'],
				['pwDeterminationDate', 'Determination date', 'date'],
				['pwContract', 'Contract number', 'text'],
				['pwPrime', 'Prime contractor', 'text'],
				['pwOtRule', 'Overtime on this job', 'select', [['', 'Over 40 h a week (usual)'], ['daily8', 'Over 8 h a day or 40 h a week']]],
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
			const jobs = state.data.jobs.filter((j) => ['job', 'standing', 'overhead'].includes(j.kind) && (j.status === 'open' || j.id === Number(state.draft.jobId)))
				.sort((a, b) => (a.companyId - b.companyId) || String(a.number).localeCompare(String(b.number)))
			return [
				['jobId', 'Job or overhead code', 'select', [['', 'Pick one…']].concat(jobs.map((j) => [j.id, `${companyName(j.companyId)} ${j.number} ${j.kind === 'overhead' ? j.description || '' : j.customer || ''}`]))],
				['kind', 'Type', 'select', Object.entries(RK)],
				['paidHow', 'How it was paid', 'select', Object.entries(RP)],
				state.draft.paidHow === 'card' ? ['card', 'Card', 'text', co && co.cards ? 'This company’s cards: ' + co.cards : 'Last 4 digits or the card’s name'] : null,
				['vendor', 'Vendor', 'text'],
				['amount', 'Amount', 'text', 'e.g. 123.45'],
				['docDate', 'Date on it', 'date'],
				['invoiceNumber', 'Invoice number', 'text'],
				state.draft.paidHow === 'invoice' ? ['dueDate', 'Due', 'date'] : null,
				['personId', 'Who bought it / added it', 'select', [['', '—']].concat(state.data.people.map((p) => [p.id, p.displayName]))],
				['note', 'Note', 'textarea'],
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
				['description', 'Description', 'text', 'Part number, scope or building'],
				['workType', 'Type of work', 'select', [['', '—']].concat(Object.entries(WORK_LABEL)), 'Decides the crew folder and Deck board'],
				['jobCode', 'Job code', 'text', 'Type of work code from the company’s list, e.g. PM or SS'],
				['sitePlace', 'Job site town', 'text', 'Leave empty for shop-only work'],
				['siteState', 'Job site state', 'text', 'Two letters, e.g. MD'],
				['siteCounty', 'Site county or city', 'text', 'From the company’s locality list'],
				['prevailing', 'Prevailing wage job', 'check'],
				['notes', 'Notes', 'textarea'],
			].filter(Boolean)
		},
		quote: () => [
			['companyId', 'Company', 'select', companyOptions()],
			['customer', 'Customer', 'text'],
			['jobCode', 'Job code', 'text', 'Type of work code, e.g. PM or SS; it goes on the job when the quote is won'],
			['siteCounty', 'Site county or city', 'text', 'From the company’s locality list'],
			['description', 'Description or part', 'text', 'Part number, scope or building'],
			['dueDate', 'Due', 'date'],
			['estimatorId', 'Quoted by', 'select', estimatorOptions()],
			['workType', 'Type of work', 'select', [['', '—']].concat(Object.entries(WORK_LABEL))],
			['sitePlace', 'Job site town', 'text', 'Leave empty for shop work'],
			['siteState', 'Job site state', 'text', 'Two letters, e.g. VA'],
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
			['isApprover', 'Approves time and uses this office page', 'check'],
			['quoteFollowup', 'Quote follow-up: sees their company’s quotes, sets follow-up, marks won or lost (can’t add or edit quotes)', 'check'],
			['multiCompany', 'Paid by both companies: each company pays for its own hours, and their job picker shows both companies’ jobs and overhead (vacation and holiday stay with the main company)', 'check'],
			['multiCompanyFrom', 'Both companies pay from', 'date', 'Before this date the main company pays for all their hours. Leave empty for “now”.'],
			['startQuotes', 'Can start quotes and quote chats from the phone (sees no prices or estimates)', 'check'],
			['active', 'Active', 'check'],
		],
		company: () => [
			['code', 'Short code', 'text', 'e.g. LT, EPI'],
			['name', 'Name', 'text'],
			['shopPlace', 'Shop town', 'text'],
			['shopState', 'Shop state', 'text', 'Two letters'],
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

	async function load() {
		const r = await api('GET', '/office/setup')
		if (!r.ok) {
			state.error = (r.data && r.data.message) || 'Could not load setup.'
		} else {
			state.data = r.data
			if (!isOffice()) state.tab = 'quotes'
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
			const body = { jobId: d.jobId ? Number(d.jobId) : null, kind: d.kind, paidHow: d.paidHow, card: d.card, vendor: d.vendor, amount: d.amount, docDate: d.docDate, invoiceNumber: d.invoiceNumber, dueDate: d.dueDate, note: d.note, personId: d.personId === '' ? null : d.personId }
			const r = d.id ? await api('POST', '/receipt-update', { id: d.id, data: body }) : await api('POST', '/receipts', { data: Object.assign(body, { uploads }) })
			state.saving = false
			if (!r.ok) { state.errors = (r.data && (r.data.errors || [r.data.message])) || ['Could not save.']; render(); return }
			state.rfiles = []
			state.draft = { ...r.data.receipt }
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
		const row = newQuote ? r.data.row : r.data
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
		const r = await api('GET', '/periods/' + a.companyId)
		a.periods = r.ok ? r.data : []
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

	function entryActions(e, closed) {
		const a = A()
		if (closed) return null
		if (a.backId === e.id) {
			return h('div', { class: 'clo-sendback' },
				h('textarea', { id: 'clo-backnote', rows: 2, placeholder: 'What needs fixing? The person sees this on their phone.', oninput: (ev) => { a.backNote = ev.target.value } }, a.backNote),
				h('div', { class: 'clo-actions' },
					h('button', { class: 'primary', disabled: a.busy, onclick: () => {
						if (!a.backNote.trim()) { a.err = 'Say what needs fixing before sending it back.'; render(); return }
						apprDo('/approvals/send-back', { id: e.id, note: a.backNote }, 'Sent back')
					} }, 'Send back'),
					h('button', { onclick: () => { a.backId = null; a.backNote = ''; render() } }, 'Cancel')))
		}
		const btns = []
		if (e.status === 'submitted') btns.push(h('button', { class: 'primary', disabled: a.busy, onclick: () => apprDo('/approvals/approve', { ids: [e.id] }, 'Approved') }, 'Approve'))
		if (e.status === 'pending_reopen' && e.job) {
			btns.push(h('button', { class: 'primary', disabled: a.busy, onclick: () => apprDo('/approvals/reopen-job', { jobId: e.job.id }, (d) => `Reopened ${e.job.number}; ${d.released} held entries released`) }, 'Reopen job ' + e.job.number))
		}
		if (e.status === 'approved') btns.push(h('button', { disabled: a.busy, onclick: () => apprDo('/approvals/unapprove', { id: e.id }, 'Un-approved') }, 'Un-approve'))
		if (e.status !== 'sent_back') btns.push(h('button', { onclick: () => { a.backId = e.id; a.backNote = ''; render(); const t = document.getElementById('clo-backnote'); if (t) t.focus() } }, 'Send back'))
		return h('div', { class: 'clo-btns' }, btns)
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
					[['Regular', t.regular], ['OT', t.overtime], ['PTO', t.vacation], ['HOL', t.holiday], ['Total', t.total]].concat(t.unpaid ? [['Unpaid off', t.unpaid]] : []).map(([l, v]) =>
						h('span', { class: l === 'OT' && v > 0 ? 'ot' : '' }, h('small', {}, l), ' ', h('strong', {}, fmtH(v)))))),
			row.flags.map((f) => h('div', { class: 'clo-flag' }, f)),
			row.entries.length ? h('table', { class: 'clo-table clo-entries' },
				h('thead', {}, h('tr', {}, ['Date', 'Job', 'Hours', 'Where', 'Work done', 'Status', ''].map((c) => h('th', {}, c)))),
				h('tbody', {}, row.entries.map((e) => h('tr', { class: e.flags.length ? 'flag' : '' },
					h('td', {}, fmtDate(e.workDate)),
					h('td', {}, h('strong', {}, e.job ? e.job.number : '?'), e.quoteNumber && e.job && e.job.kind === 'overhead' ? h('span', {}, ' · ', e.quoteNumber) : null, h('div', { class: 'clo-hint' }, e.job ? [e.job.customer, e.job.description].filter(Boolean).join(' · ') : '')),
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
						e.reviewNote && e.status === 'sent_back' ? h('div', { class: 'clo-hint' }, 'You: ' + e.reviewNote) : null),
					h('td', {}, h('span', { class: 'clo-st ' + e.status }, STATUS[e.status] || e.status), e.flags.map((f) => h('div', { class: 'clo-flag' }, f))),
					h('td', {}, entryActions(e, closed)))))) : null)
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
		const jobs = s.jobs.join(', ')
		if (!closed) {
			return h('div', { class: 'clo-note' }, `${s.repName} sign-off: ${fmtH(s.hours)} h on ${jobs} this period. The sheet is made when the period closes. `,
				h('a', { class: 'clo-back', href: url, target: '_blank', rel: 'noopener' }, 'Preview ↗'))
		}
		if (!s.path) return null
		return h('div', { class: 'clo-note' },
			h('strong', {}, `${s.repName} sign-off: `), `${fmtH(s.hours)} h on ${jobs}. `,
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
		if (!rv) return [toolbar, a.err ? h('div', { class: 'clo-err' }, a.err) : h('p', {}, 'Loading…')]

		const clean = rv.people.flatMap((r) => r.entries).filter((e) => e.status === 'submitted' && e.flags.length === 0)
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
				a.confirm === 'reopen'
					? h('div', { class: 'clo-sendback' },
						h('p', {}, h('strong', {}, 'Are you sure? '), 'Reopening lets you change approved time. The current payroll sheet is renamed “replaced”, and a new one is made when you close again. This is logged.'),
						h('textarea', { id: 'clo-reason', rows: 2, placeholder: 'Reason for reopening (required)', oninput: (ev) => { a.reason = ev.target.value } }, a.reason),
						h('div', { class: 'clo-actions' },
							h('button', { class: 'clo-danger', disabled: a.busy, onclick: () => {
								if (!a.reason.trim()) { a.err = 'Give a reason for reopening.'; render(); return }
								apprDo('/approvals/reopen', { companyId: a.companyId, start: a.start, reason: a.reason }, 'Pay period reopened')
							} }, 'Yes, reopen it'),
							h('button', { onclick: () => { a.confirm = null; render() } }, 'Cancel')))
					: h('button', { onclick: () => { a.confirm = 'reopen'; a.reason = ''; render() } }, 'Reopen pay period…'))
		} else {
			closeBar = h('div', { class: 'clo-closebar' },
				h('button', { class: 'primary', disabled: a.busy || clean.length === 0, onclick: () => apprDo('/approvals/approve', { ids: clean.map((e) => e.id) }, (d) => `Approved ${d.approved}`) },
					`Approve all without flags (${clean.length})`),
				a.confirm === 'close'
					? [h('span', {}, ' Close and make the payroll sheet? '),
						h('button', { class: 'primary', disabled: a.busy, onclick: () => apprDo('/approvals/close', { companyId: a.companyId, start: a.start }, (d) => 'Closed. Sheet saved to ' + d.filePath) }, 'Yes, close it'),
						h('button', { onclick: () => { a.confirm = null; render() } }, 'Cancel')]
					: h('button', { disabled: a.busy || remaining > 0, title: remaining > 0 ? 'Approve or resolve every entry first' : '', onclick: () => { a.confirm = 'close'; render() } }, 'Close pay period'),
				remaining > 0 ? h('span', { class: 'clo-hint' }, `${remaining} left to approve or resolve before closing`) : null)
		}
		return [toolbar, closeBar, signoffBar(rv, closed), a.err ? h('div', { class: 'clo-err', role: 'alert' }, a.err) : null, people.map((r) => personCard(r, closed))]
	}

	// --- views -----------------------------------------------------------------
	function field([name, label, type, extra]) {
		const v = state.draft[name]
		const set = (val) => { state.draft[name] = val; if ((state.editing === 'newjob' && (name === 'companyId' || name === 'salesRep')) || name === 'prevailing') render() }
		const id = 'clo-f-' + name
		if (type === 'check') {
			return h('label', { class: 'clo-check' },
				h('input', { type: 'checkbox', checked: !!v, onchange: (e) => set(e.target.checked) }), ' ', label)
		}
		let input
		if (type === 'select') {
			input = h('select', { id, onchange: (e) => { set(e.target.value); render() } },
				extra.map(([val, text]) => h('option', { value: String(val), selected: String(v ?? '') === String(val) }, text)))
		} else if (type === 'textarea') {
			input = h('textarea', { id, rows: 3, oninput: (e) => set(e.target.value) }, v || '')
		} else {
			input = h('input', { id, type: type === 'date' ? 'date' : 'text', value: v ?? '', oninput: (e) => set(e.target.value) })
		}
		return h('div', { class: 'clo-field' },
			h('label', { for: id }, label), input,
			type !== 'select' && extra ? h('span', { class: 'clo-hint' }, extra) : null)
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
			Object.assign(state.draft, { talkToken: r.data.talkToken, folderPath: r.data.folderPath })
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
			state.draft.folderPath = r.data.row.folderPath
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
			d.status === 'won' ? null : h('p', { class: 'clo-hint' }, 'Changing the customer or description later doesn’t rename the folder.'))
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
		if (fresh) Object.assign(state.draft, fresh)
		state.notes = r.data.notes || []
		state.flash = okMsg(r.data)
		setTimeout(() => { state.flash = ''; render() }, 4000)
		render()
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
				job ? [h('p', {}, 'Job ', h('strong', {}, job.number), job.folderPath ? [' · ', h('a', { class: 'clo-back', href: filesUrl(job.folderPath), target: '_blank', rel: 'noopener' }, 'folder ↗')] : null,
					job.talkToken ? [' · ', h('a', { class: 'clo-back', href: chatUrl(job.talkToken), target: '_blank', rel: 'noopener' }, 'chat ↗')] : null),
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
						} else if (!window.confirm(`Mark ${d.number} won and make the job?`)) return
						quoteAction('/office-quote-won', { jobId: d.id, salesNumber }, (r) => 'Won: job ' + r.job.number)
					} }, state.saving ? 'Working…' : 'Won'),
					d.status !== 'lost' ? h('button', { disabled: state.saving, onclick: () => quoteAction('/office-quote-lost', { jobId: d.id }, () => d.number + ' marked lost') }, 'Lost') : null))
		}
		return [fu, close]
	}

	function jobWonSection() {
		const d = state.draft
		const byHand = !d.quoteId && parseSteps(d).via === 'new job'
		if (d.kind !== 'job' || (!d.quoteId && !byHand)) return null
		const quote = jobById(d.quoteId)
		const m = d.targetMargin !== null && d.targetMargin !== undefined ? (d.targetMargin * 100).toFixed(1) + ' %' : '—'
		return h('div', { class: 'clo-chat' }, h('h4', {}, byHand ? 'Added by hand' : 'From quote ' + (quote ? quote.number : '')),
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
			h('div', { class: 'clo-actions' }, h('button', { onclick: () => { state.editing = null; render() } }, 'Close')))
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
				h('select', { 'aria-label': 'Year', onchange: (e) => { T.year = Number(e.target.value); T.data = null; state.editing = null; render() } },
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
				['Unpaid off', (r) => (r.unpaid ? hrs(r.unpaid) : '')],
				['Time off asked for', (r) => r.ahead.join(', ')],
			], rows.map((r) => ({ ...r, id: r.personId })), ptoOpen, state.editing === 'pto' && T.sel ? T.sel.personId : null),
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
					[['Given', b.given], ['Used', b.used], [b.over ? 'Over by' : 'Left', Math.abs(b.left)], ['Unpaid off', b.unpaid]].map(([l, v]) =>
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
					h('input', { id: 'clo-pto-note', value: A.note, oninput: (e) => { A.note = e.target.value } })),
			],
			state.errors.length ? h('div', { class: 'clo-err', role: 'alert' }, state.errors.map((e) => h('div', {}, e))) : null,
			h('div', { class: 'clo-actions' },
				h('button', { class: 'primary', disabled: state.saving || !b, onclick: () => addLine(A.kind, A.hours, A.note) }, state.saving ? 'Saving…' : 'Add'),
				h('button', { onclick: () => { state.editing = null; render() } }, 'Close')))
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
		const others = state.data.people.filter((p) => p.active && p.uid && !d.seers.some((x) => x.id === p.id))
		return [
			h('p', { class: 'clo-hint' }, `Rates start on a date and stay until the next one. Cost per hour = pay + benefit value per hour; a salary is spread over ${d.yearHours} hours (52 × 40). Payroll sheets don’t show rates.`),
			table([
				['Name', (r) => h('strong', {}, r.displayName)],
				['Company', (r) => companyName(r.companyId)],
				['Pay', (r) => (r.current ? rateText(r.current) : h('span', { class: 'clo-warn' }, 'not entered'))],
				['Benefits / h', (r) => (r.current && r.current.benefitPerHour !== null ? usd(r.current.benefitPerHour) : '')],
				['Cost / h', (r) => (r.current ? usd(r.current.costPerHour) : '')],
				['Since', (r) => (r.current ? fmtDay(r.current.effectiveFrom) : '')],
				['Next change', (r) => (r.next ? `${rateText(r.next)} from ${fmtDay(r.next.effectiveFrom)}` : '')],
			], d.people.map((r) => ({ ...r, id: r.personId })), rateOpen, state.editing === 'rate' && T.sel ? T.sel.personId : null),
			h('h3', { style: 'margin-top:24px' }, 'Who sees pay rates'),
			h('ul', {}, d.seers.map((p) => h('li', {}, p.displayName, p.active ? '' : ' (not active)', ' ',
				h('button', { onclick: () => { if (confirm(`${p.displayName} won’t see pay rates any more. Go ahead?`)) ratesAccess(p.id, false) } }, 'Remove')))),
			others.length ? h('div', { class: 'clo-toolbar' },
				h('select', { 'aria-label': 'Give pay rates to', onchange: (e) => { T.grant = e.target.value } },
					[h('option', { value: '' }, 'Add someone…')].concat(others.map((p) => h('option', { value: String(p.id), selected: String(T.grant || '') === String(p.id) }, p.displayName)))),
				h('button', { onclick: () => { const p = others.find((x) => String(x.id) === String(T.grant)); if (p && confirm(`${p.displayName} will see everyone’s pay rates. Go ahead?`)) ratesAccess(p.id, true) } }, 'Let them see pay rates')) : null,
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
					h('td', {}, rateText(x), x.benefitPerHour !== null ? h('div', { class: 'clo-hint' }, '+ ' + usd(x.benefitPerHour) + ' / h benefits') : null,
						h('div', { class: 'clo-hint' }, 'Cost ' + usd(x.costPerHour) + ' / h'), x.note ? h('div', { class: 'clo-hint' }, x.note) : null),
					h('td', { style: 'white-space:nowrap' },
						h('button', { 'aria-label': 'Change this rate', title: 'Change', onclick: () => { T.draft = { id: x.id, personId: row.personId, effectiveFrom: x.effectiveFrom, payType: x.payType, amount: String(x.amount), benefitPerHour: x.benefitPerHour === null ? '' : String(x.benefitPerHour), note: x.note || '' }; render() } }, '✎'),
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
			inp('effectiveFrom', 'Starts', null, 'date'),
			h('div', { class: 'clo-field' }, h('label', { for: 'clo-rate-type' }, 'Pay type'),
				h('select', { id: 'clo-rate-type', onchange: (e) => { d.payType = e.target.value; render() } },
					[['hourly', 'Hourly'], ['salary', 'Salary']].map(([v, l]) => h('option', { value: v, selected: d.payType === v }, l)))),
			inp('amount', d.payType === 'salary' ? 'Salary per year ($)' : 'Rate per hour ($)', d.payType === 'salary' ? 'e.g. 65000' : 'e.g. 28.50'),
			inp('benefitPerHour', 'Benefit value per hour ($)', 'Health, retirement and other benefits per hour worked; used for loaded wage and prevailing-wage fringe credit. Empty = none.'),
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
				d.id ? h('button', { onclick: () => rateOpen(row) }, 'New rate instead') : null,
				h('button', { onclick: () => { state.editing = null; render() } }, 'Close')))
	}

	function panel() {
		if (!state.editing) return null
		if (state.editing === 'quote' && !isOffice()) return followupPanel()
		if (state.editing === 'pto') return ptoPanel()
		if (state.editing === 'rate') return ratePanel()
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
			state.editing === 'job' && state.draft.id && state.draft.prevailing ? pwSection() : null,
			state.editing === 'person' && state.draft.id ? mergeSection() : null,
			state.editing === 'receipt' ? receiptSection() : null,
			chatSection(),
			state.errors.length ? h('div', { class: 'clo-err', role: 'alert' }, state.errors.map((e) => h('div', {}, e))) : null,
			h('div', { class: 'clo-actions' },
				h('button', { class: 'primary', disabled: state.saving, onclick: save }, state.saving ? 'Saving…' : 'Save'),
				h('button', { onclick: () => { state.editing = null; render() } }, 'Cancel')))
	}

	function table(cols, rows, onRow, selectedId) {
		return h('table', { class: 'clo-table' },
			h('thead', {}, h('tr', {}, cols.map(([label]) => h('th', {}, label)))),
			h('tbody', {}, rows.length === 0
				? h('tr', {}, h('td', { colspan: cols.length, class: 'clo-empty' }, 'Nothing here yet.'))
				: rows.map((r) => h('tr', {
					class: r.id === selectedId ? 'sel' : '', tabindex: 0,
					onclick: () => onRow(r), onkeydown: (e) => { if (e.key === 'Enter') onRow(r) },
				}, cols.map(([, get]) => h('td', {}, get(r)))))))
	}

	function viewJobs() {
		const f = state.filter
		const q = f.q.trim().toLowerCase()
		const rows = state.data.jobs.filter((j) => j.kind !== 'quote'
			&& (!f.company || String(j.companyId) === f.company)
			&& (f.status === 'all' || (f.status === 'open' ? j.status === 'open' : j.status !== 'open'))
			&& (!q || [j.number, j.customer, j.description, (jobById(j.quoteId) || {}).number].some((s) => s && s.toLowerCase().includes(q))))
		return [
			h('div', { class: 'clo-toolbar' },
				h('select', { 'aria-label': 'Company', onchange: (e) => { f.company = e.target.value; render() } },
					h('option', { value: '' }, 'All companies'),
					state.data.companies.map((c) => h('option', { value: String(c.id), selected: f.company === String(c.id) }, c.code))),
				h('select', { 'aria-label': 'Status', onchange: (e) => { f.status = e.target.value; render() } },
					[['open', 'Open'], ['done', 'Closed, won or lost'], ['all', 'All']].map(([v, l]) => h('option', { value: v, selected: f.status === v }, l))),
				h('input', { type: 'search', placeholder: 'Search number, customer, part', value: f.q, 'aria-label': 'Search jobs', oninput: (e) => { f.q = e.target.value; render() } }),
				h('span', { class: 'clo-count' }, `${rows.length} shown`),
				state.data.talk && f.company ? h('button', {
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
				h('button', { onclick: () => edit('job') }, '+ Overhead or standing job'),
				h('button', { class: 'primary', onclick: () => edit('newjob') }, '+ New job')),
			table([
				['Co', (j) => companyName(j.companyId)],
				['Number', (j) => h('strong', {}, j.number)],
				['Type', (j) => KIND_LABEL[j.kind] || j.kind],
				['Quote', (j) => (jobById(j.quoteId) || {}).number || ''],
				['Customer', (j) => j.customer || ''],
				['Code', (j) => j.jobCode || ''],
				['Description', (j) => j.description || ''],
				['Site', (j) => [j.sitePlace, j.siteState].filter(Boolean).join(', ')],
				['PW', (j) => yesNo(j.prevailing)],
				['Status', (j) => j.status],
				['Chat', (j) => (j.talkToken ? h('a', { class: 'clo-back', href: chatUrl(j.talkToken), target: '_blank', rel: 'noopener', onclick: (e) => e.stopPropagation() }, 'Open') : '')],
			], rows, (j) => edit('job', j), state.editing === 'job' && state.draft.id),
		]
	}

	// --- receipts and supplier invoices (06) -----------------------------------
	const RPAID = { card: 'Company card', personal: 'Paid personally', invoice: 'Invoice to pay', company: 'Company check or cash' }
	const money2 = (v) => (v === null || v === undefined || v === '' ? '' : '$' + Number(v).toLocaleString(undefined, { minimumFractionDigits: 2, maximumFractionDigits: 2 }))
	const rStatus = (x) => x.paidHow === 'personal' ? (x.settledAt ? 'Paid back ' + fmtDay(x.settledAt) : 'To pay back')
		: x.paidHow === 'invoice' ? (x.settledAt ? 'Paid ' + fmtDay(x.settledAt) : 'Unpaid' + (x.dueDate ? ', due ' + fmtDay(x.dueDate) : '')) : ''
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
					[['all', 'All'], ['open', 'Still owed (to pay / pay back)'], ['paid', 'Settled']].map(([k, l]) => h('option', { value: k, selected: f.status === k }, l))),
				h('select', { 'aria-label': 'How paid', onchange: set('how') }, h('option', { value: '' }, 'Any way paid'),
					Object.entries(RPAID).map(([k, l]) => h('option', { value: k, selected: f.how === k }, l))),
				h('input', { 'aria-label': 'Search receipts', placeholder: 'Vendor, job, invoice #, who', value: f.q,
					oninput: (e) => { f.q = e.target.value; clearTimeout(rTimer); rTimer = setTimeout(loadReceipts, 300) } }),
				h('a', { class: 'clo-back', href: OC.generateUrl('/apps/crewledger/receipts/export') + '?' + rQuery() }, 'Download list (.ods)'),
				h('button', { class: 'primary', onclick: () => { state.rfiles = []; edit('receipt') } }, '+ Add receipt or invoice')),
			h('p', { class: 'clo-hint' }, `${rows.length} shown · total ${money2(total)}${owed ? ' · still owed ' + money2(owed) : ''}`),
			table([
				['Date', (x) => fmtDay(x.docDate)],
				['Co', (x) => companyName(x.companyId)],
				['Job', (x) => x.jobLabel || ''],
				['Vendor', (x) => [x.vendor || (x.kind === 'invoice' ? 'Invoice' : 'Receipt'), x.invoiceNumber ? ' #' + x.invoiceNumber : ''].join('')],
				['Amount', (x) => money2(x.amount)],
				['Paid how', (x) => RPAID[x.paidHow] + (x.card ? ' ' + x.card : '')],
				['Who', (x) => x.personName || ''],
				['Status', (x) => h('span', { class: x.open ? 'clo-warn' : '' }, rStatus(x))],
				['File', (x) => x.files.map((fl, i) => h('a', { class: 'clo-back', href: OC.generateUrl(`/apps/crewledger/receipt/${x.id}/${i}`), target: '_blank', rel: 'noopener', onclick: (e) => e.stopPropagation() }, x.files.length > 1 ? `p${i + 1} ` : 'Open'))],
			], rows, (x) => edit('receipt', x), state.editing === 'receipt' && state.draft.id),
		]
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
			state.draft = { ...r.data.receipt }
			await loadReceipts()
		}
		return h('div', { class: 'clo-chat' },
			h('h4', {}, 'File' + (d.files.length > 1 ? 's' : '')),
			h('p', {}, d.files.map((fl, i) => h('a', { class: 'clo-back', href: OC.generateUrl(`/apps/crewledger/receipt/${d.id}/${i}`), target: '_blank', rel: 'noopener' }, fl.name + ' ↗ ')),
				d.files[0] ? h('span', { class: 'clo-hint' }, ' Filed at ' + d.files[0].path.replace(/\/[^/]*$/, '')) : null),
			d.ocrPending ? h('p', { class: 'clo-hint' }, 'The server is still reading the picture.') : null,
			owedKind ? h('div', {},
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
			&& (!q || [j.number, j.customer, j.description, j.salesRef, j.jobCode, (jobById(j.wonJobId) || {}).number].some((s) => s && s.toLowerCase().includes(q))))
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
				isOffice() ? h('button', { class: 'primary', disabled: !state.data.companies.length, onclick: () => edit('quote') }, '+ New quote') : null),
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
				['Job', (j) => (jobById(j.wonJobId) || {}).number || ''],
				['Folder', (j) => (j.folderPath ? h('a', { class: 'clo-back', href: filesUrl(j.folderPath), target: '_blank', rel: 'noopener', onclick: (e) => e.stopPropagation() }, 'Open') : h('span', { class: 'clo-warn' }, 'none'))],
			], rows, (j) => edit('quote', { ...j, estimatorId: j.estimatorId ?? '', workType: j.workType ?? '' }), state.editing === 'quote' && state.draft.id),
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
				h('button', { class: 'primary', onclick: () => edit('person') }, '+ New person')),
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
				['Approver', (p) => yesNo(p.isApprover)],
				['Quote follow-up', (p) => yesNo(p.quoteFollowup)],
				['Payroll', (p) => (p.onPayroll ? 'Yes' : 'No')],
				['Active', (p) => (p.active ? 'Yes' : 'No')],
			], state.data.people, (p) => edit('person', { ...p, uid: p.uid || '' }), state.editing === 'person' && state.draft.id),
		]
	}

	function viewCompanies() {
		return [
			h('div', { class: 'clo-toolbar' }, h('button', { class: 'primary', onclick: () => edit('company') }, '+ New company')),
			table([
				['Code', (c) => h('strong', {}, c.code)],
				['Name', (c) => c.name],
				['Shop', (c) => c.shopState ? `${c.shopPlace}, ${c.shopState}` : ''],
				['Pay period', (c) => (Number(c.payPeriodDays) === 14 ? 'Every 2 weeks' : 'Weekly')],
				['Period starts', (c) => c.payPeriodAnchor || h('span', { class: 'clo-warn' }, 'not set')],
			], state.data.companies, (c) => edit('company', c), state.editing === 'company' && state.draft.id),
		]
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
			h('p', {}, 'Download everything CrewLedger keeps (companies, people, jobs, quotes, time, crew sheets, pay periods, receipts, time-off requests, PTO hours; pay rates only if you see pay rates) as one file for your own backup. Nothing is changed.'),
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
				h('div', { class: 'clo-main' + (state.editing ? ' with-panel' : '') },
					h('section', {}, ({ approve: viewApprove, quotes: viewQuotes, jobs: viewJobs, receipts: viewReceipts, people: viewPeople, pto: viewPto, rates: viewRates, companies: viewCompanies, load: viewLoad })[state.tab]()),
					panel()),
			]
		}
		const active = document.activeElement
		const focusKey = active && root.contains(active) ? (active.id || active.getAttribute('aria-label')) : null
		const caret = focusKey && active.selectionStart !== undefined ? active.selectionStart : null
		const tabs = !state.data || isOffice()
			? [['approve', 'Approve time'], ['quotes', 'Quotes'], ['jobs', 'Jobs'], ['receipts', 'Receipts'], ['people', 'People'], ['pto', 'PTO']]
				.concat(state.data && (state.data.seesRates || state.data.ratesNobodyYet) ? [['rates', 'Pay rates']] : [])
				.concat([['companies', 'Companies'], ['load', 'Back up and load']])
			: [['quotes', 'Quotes']]
		root.replaceChildren(...[
			h('header', { class: 'clo-head' },
				h('h2', {}, 'CrewLedger office'),
				h('nav', { class: 'clo-tabs', 'aria-label': 'Office sections' }, tabs.map(([k, l]) =>
					h('button', { class: state.tab === k ? 'on' : '', 'aria-current': state.tab === k ? 'page' : null, onclick: () => { state.tab = k; state.editing = null; state.error = state.data ? '' : state.error; if (k === 'pto') P().data = null; if (k === 'rates') R().data = null; render(); if (k === 'approve') apprInit() } }, l))),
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
	}

	document.addEventListener('DOMContentLoaded', load)
})()
