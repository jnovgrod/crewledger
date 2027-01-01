/**
 * SPDX-FileCopyrightText: 2026 Jordan Novgrod
 * SPDX-License-Identifier: AGPL-3.0-or-later
 *
 * Phone time entry: day view, foreman crew sheets, job picker and week totals.
 */
(function () {
	'use strict'

	const HOURS = [0.5, 1, 2, 4, 8, 10]
	const TAGS = [['added', 'Added work'], ['warranty', 'Warranty or callback'], ['rework', 'Rework']]

	const state = {
		me: null, tab: 'day', date: null, entries: [], week: [],
		job: null, where: { location: 'shop', shopCompanyId: null, sitePlace: '', siteState: '' }, hours: null, hoursText: '', note: '', tag: null,
		crew: { sheets: [], people: null, draft: null, adding: false, warnings: [], errors: [], tried: false, saving: false },
		pickerFor: 'self',
		fq: { data: null, draft: null, errors: [], saving: false, flash: '' },
		rc: { data: null, draft: null, files: [], errors: [], saving: false, flash: '', jobQuery: '' },
		to: { data: null, draft: null, errors: [], saving: false, flash: '' },
		rv: { open: false, data: null, po: null, qty: {}, files: [], note: '', on: '', errors: [], saving: false, flash: '', query: '' },
		pto: null,
		tried: false, errors: [], editingId: null, picker: false, query: '', sections: null, closedPrompt: null, saving: false, flash: '',
	}

	const { h, api, prepareFile, uploadFile, STATES, stateOptions, shownCode, jobWhat, isLwop, nameHits } = window.CrewLedger

	const addDays = (iso, n) => {
		const d = new Date(iso + 'T12:00:00')
		d.setDate(d.getDate() + n)
		return d.toISOString().slice(0, 10)
	}
	const fmtDay = (iso) => new Date(iso + 'T12:00:00').toLocaleDateString(undefined, { weekday: 'short', month: 'short', day: 'numeric' })
	const sum = (list) => list.reduce((a, e) => a + Number(e.hours), 0)
	// Another company's job shows its company code (people who work for both companies see both).
	const otherCo = (j) => (j.companyCode && state.me && state.me.company && j.companyCode !== state.me.company.code ? j.companyCode : null)
	// 0.8.0: people who work for both companies see the company on every job and code (an overhead number can be the same length in both).
	const bothCos = () => !!(state.me && state.me.person && state.me.person.multiCompany)
	// An overhead code says its company in its name ("AB Shop") for everyone since 0.8.4.
	const coTag = (j) => (j && j.kind !== 'overhead' && j.companyCode && (bothCos() || otherCo(j)) ? j.companyCode : null)
	const jobLabel = (j) => [coTag(j), j.jobCode, jobWhat(j)].filter(Boolean).join(' · ')
	// On saved time the customer is left out when the description already tells the job.
	const jobShort = (j) => (j.kind === 'overhead' ? jobWhat(j) : j.description || jobWhat(j))
	// The job as one short line: company (when it matters), number and what it is.
	const jobLine = (j) => (j ? [coTag(j), shownCode(j.number)].filter(Boolean).join(' ') + (jobShort(j) ? ' · ' + jobShort(j) : '') : '?')
	// The job number as crews write it. The job code, state and locality are kept on the job (and searchable) but not shown in the number.
	const jobNum = (j) => shownCode(j.number)
	// 0.8.1: time off can go in for days still to come; nothing else can.
	const isAhead = (d) => !!(state.me && d > state.me.today)
	const lastDay = () => (state.me && state.me.timeOffUntil) || (state.me && state.me.today)
	async function goDay(d, reload) {
		state.date = d
		state.editingId = null
		state.flash = ''
		if (isAhead(d) && state.job && state.job.kind !== 'timeoff') { state.job = null; state.note = ''; state.hours = null; state.hoursText = '' }
		await reload()
		render()
	}

	// --- data ----------------------------------------------------------------
	async function loadDay() {
		const r = await api('GET', `/entries?from=${state.date}&to=${state.date}`)
		state.entries = r.ok ? r.data : []
	}

	async function loadWeek() {
		const start = weekStart(state.date)
		const r = await api('GET', `/entries?from=${start}&to=${addDays(start, 6)}`)
		state.week = r.ok ? r.data : []
	}

	function weekStart(iso) {
		const d = new Date(iso + 'T12:00:00')
		const dow = (d.getDay() + 6) % 7
		return addDays(iso, -dow)
	}

	async function loadPicker() {
		const r = await api('GET', '/jobs?q=' + encodeURIComponent(state.query))
		state.sections = r.ok ? r.data : {}
		render()
	}

	const hoursOk = () => state.hours > 0 || (isLwop(state.job) && state.hours === 0)
	async function save() {
		state.tried = true
		state.errors = []
		const hours = state.hours
		if (!state.job || !hoursOk() || !(state.note.trim() || isLwop(state.job)) || whereMissing(state.where, state.job)) { render(); return }
		state.saving = true
		render()
		const body = { date: state.date, jobId: state.job.id, hours, note: state.note, tag: state.tag, ...whereBody(state.where), revision: state.editingRevision || null }
		const r = state.editingId
			? await api('PUT', '/entries/' + state.editingId, body)
			: await api('POST', '/entries', body)
		state.saving = false
		if (!r.ok) {
			state.errors = (r.data && (r.data.errors || [r.data.message])) || ['Could not save. Check your connection and try again.']
			if (r.data && r.data.stale) { state.editingRevision = r.data.stale.revision }
			render()
			return
		}
		// PTO hours come back with how many are left this year (0.4.6).
		const notes = (r.data && r.data.notes) || []
		Object.assign(state, { job: null, where: { location: 'shop', shopCompanyId: null, sitePlace: '', siteState: '' }, hours: null, hoursText: '', note: '', tag: null, tried: false, editingId: null, editingRevision: null, flash: ['Saved.'].concat(notes).join(' ') })
		if (notes.length) state.pto = null
		await loadDay()
		await refreshMe()
		render()
		setTimeout(() => { state.flash = ''; render() }, notes.length ? 8000 : 1800)
	}

	function startEdit(e) {
		Object.assign(state, {
			editingId: e.id, editingRevision: e.revision, job: e.job, where: whereFrom(e.location, e.locPlace, e.locState, e.job), hours: Number(e.hours),
			hoursText: HOURS.includes(Number(e.hours)) || Number(e.hours) === 0 ? '' : String(Number(e.hours)),
			note: e.note, tag: e.tag, tried: false, errors: [],
		})
		render()
		window.scrollTo({ top: 0, behavior: 'smooth' })
	}

	function cancelEdit() {
		Object.assign(state, { editingId: null, editingRevision: null, job: null, where: { location: 'shop', shopCompanyId: null, sitePlace: '', siteState: '' }, hours: null, hoursText: '', note: '', tag: null, tried: false, errors: [] })
		render()
	}

	async function refreshMe() {
		const r = await api('GET', '/me')
		if (r.ok) state.me = r.data
		await loadOfficeChanges()
	}

	// Changes the office made to this person's hours (0.7.4), with a Seen button.
	async function loadOfficeChanges() {
		const r = await api('GET', '/my-office-changes')
		state.officeChanges = r.ok ? r.data : []
	}
	function describeChange(c) {
		const s = (x) => x ? `${fmtDay(x.workDate)}, ${x.job || '?'}, ${x.hours} h, ${x.location === 'site' ? 'job site' : 'shop'}` : ''
		if (c.action === 'add') return `Added: ${s(c.after)}`
		if (c.action === 'remove') return `Removed: ${s(c.before)}`
		return `Changed: ${s(c.before)} → ${s(c.after)}` + (c.after && c.after.offCrewSheet ? ' (off the crew sheet)' : '')
	}
	function officeChangesBanner() {
		const list = (state.officeChanges || []).filter((c) => !c.seenAt)
		if (!list.length) return null
		return h('div', { class: 'cl-note warn', style: 'margin-bottom:10px' },
			h('strong', {}, list.length === 1 ? 'The office changed your hours' : `The office changed your hours (${list.length})`),
			list.map((c) => h('div', { style: 'margin-top:6px' },
				h('div', {}, describeChange(c)),
				h('div', { class: 'cl-muted' }, `Why: ${c.reason} (${c.changedByName || c.changedBy})`),
				h('button', { class: 'cl-chip', style: 'margin-top:4px', onclick: async () => {
					const r = await api('POST', `/my-office-changes/${c.id}/seen`)
					if (r.ok) c.seenAt = Math.floor(Date.now() / 1000)
					render()
				} }, 'Seen'))))
	}
	const changeFor = (entryId) => (state.officeChanges || []).filter((c) => c.entryId === entryId && c.action !== 'remove').pop()

	async function remove(id) {
		const entry = Object.values(state.sections).flat().find(e => e.id === id)
		const r = await api('DELETE', '/entries/' + id + (entry && entry.revision ? '?revision=' + entry.revision : ''))
		if (!r.ok) state.errors = [(r.data && r.data.message) || 'Could not remove that entry.']
		if (state.editingId === id) cancelEdit()
		await loadDay()
		await refreshMe()
		render()
	}

	function pick(job) {
		if (job.quoting && !state.quoteFor) {
			// The Quoting code asks which quote the time was for (02).
			state.quoteFor = job
			render()
			return
		}
		state.quoteFor = null
		if (held(job)) {
			state.closedPrompt = job
			state.tag = 'added'
			render()
			return
		}
		choose(job)
	}

	// A closed job takes time as usual for a week after it closes (closingUntil); after that hours are held.
	const held = (job) => job.status === 'closed' && !job.closingUntil
	const fmtShort = (d) => new Date(d + 'T12:00:00').toLocaleDateString(undefined, { month: 'short', day: 'numeric' })

	function choose(job) {
		if (state.pickerFor === 'crew') {
			const l = state.crew.draft.lines[state.pickerLine || 0]
			l.job = job
			// Crews work on site unless they say otherwise; overhead and time off are the shop.
			Object.assign(l.where, { location: ['overhead', 'timeoff'].includes(job.kind) ? 'shop' : 'site', shopCompanyId: null })
			l.tag = held(job) ? state.tag : null
			Object.assign(state, { picker: false, query: '', closedPrompt: null, tag: null })
			render()
			return
		}
		const timeoff = job.kind === 'timeoff'
		Object.assign(state, {
			job, picker: false, query: '', closedPrompt: null,
			where: { location: 'shop', shopCompanyId: null, sitePlace: '', siteState: '' },
			tag: held(job) ? state.tag : null,
		})
		if (!isLwop(job) && state.hours === 0) { state.hours = null; state.hoursText = '' }
		if (timeoff) {
			state.note = isLwop(job) ? '' : job.description || job.number
			// a day off without pay starts at 0 hours; type hours for part of a day
			if (isLwop(job) && !state.editingId) { state.hours = 0; state.hoursText = '' }
			if (job.number === 'HOL') { state.hours = 8; state.hoursText = '' }
			if (job.number === 'VAC') loadPto().then(render)
		}
		render()
	}

	// --- PTO (0.4.6): one balance for vacation and sick, per calendar year ------------
	async function loadPto() {
		const r = await api('GET', '/pto')
		state.pto = r.ok ? r.data : null
	}
	const fmtHrs = (n) => (Math.round(Number(n) * 100) / 100).toString() + ' h'
	const ptoYear = (iso) => (state.pto ? state.pto.years.find((y) => String(y.year) === String(iso).slice(0, 4)) : null)
	function ptoLine(y) {
		if (!y) return null
		if (!y.hasLines) return `No PTO hours entered for ${y.year} yet (the office adds them). Used so far: ${fmtHrs(y.used)}.`
		return y.over
			? `PTO ${y.year}: ${fmtHrs(y.given)}, used ${fmtHrs(y.used)}: ${fmtHrs(-y.left)} over.`
			: `PTO ${y.year}: ${fmtHrs(y.left)} left of ${fmtHrs(y.given)}.`
	}
	function viewPto() {
		if (!state.pto) return [h('p', { class: 'cl-muted' }, 'Loading PTO…')]
		return state.pto.years.map((y) => h('div', { class: 'cl-pto' },
			h('div', { class: 'cl-sec' }, `PTO ${y.year} (vacation or sick)`),
			y.hasLines
				? h('div', { class: 'cl-pto-nums' },
					[['Given', y.given], ['Used', y.used], [y.over ? 'Over by' : 'Left', Math.abs(y.left)]].map(([l, v]) =>
						h('div', { class: 'cl-pto-num' + (l === 'Over by' ? ' over' : '') }, h('strong', {}, fmtHrs(v)), h('span', { class: 'cl-muted' }, l))))
				: h('p', { class: 'cl-muted' }, `No PTO hours entered for ${y.year} yet; the office adds them.` + (y.used ? ` Used so far: ${fmtHrs(y.used)}.` : '')),
			y.hasLines && y.lines.length > 1 ? h('div', { class: 'cl-muted' }, y.lines.map((l) => `${l.kindLabel} ${fmtHrs(l.hours)}`).join(' · ')) : null,
			y.booked ? h('div', { class: 'cl-muted' }, `${fmtHrs(y.booked)} of it is booked for days still to come.`) : null,
			y.used > y.usedApproved ? h('div', { class: 'cl-muted' }, `${fmtHrs(y.used - y.usedApproved)} of it not approved yet.`) : null,
			y.unpaid ? h('div', { class: 'cl-muted' }, `LWOP (time off without pay): ${fmtHrs(y.unpaid)}.`) : null))
			.concat([h('p', { class: 'cl-muted' }, 'Log PTO hours on VAC in your timesheet; time off without pay on LWOP. Both can go in ahead of time.')])
	}


	// --- where the work was done ---------------------------------------------------
	// w = { location: 'shop'|'site', shopCompanyId, sitePlace, siteState }. Shops: every company's shop.
	const homeShopId = () => (state.me.company ? state.me.company.id : null)
	function whereBody(w) {
		return {
			location: w.location,
			shopCompanyId: w.location === 'shop' ? (w.shopCompanyId || null) : null,
			sitePlace: w.location === 'site' ? (w.sitePlace || null) : null,
			siteState: w.location === 'site' ? (w.siteState || null) : null,
			siteCounty: w.location === 'site' ? (w.siteCounty || null) : null,
		}
	}
	// Restore the chips from a saved entry's town and state.
	function whereFrom(location, place, st, job) {
		const w = { location: location || 'shop', shopCompanyId: null, sitePlace: '', siteState: '' }
		if (w.location === 'shop') {
			const s = (state.me.shops || []).find((x) => x.state === st && (x.place || '') === (place || ''))
			w.shopCompanyId = s && s.id !== homeShopId() ? s.id : null
		} else if (!(job && job.siteState)) {
			w.sitePlace = place || ''
			w.siteState = st || ''
		}
		return w
	}
	function whereMissing(w, job) {
		return w.location === 'site' && !(job && job.siteState) && !STATES.some(([c]) => c === (w.siteState || '').trim().toUpperCase())
	}
	function whereField(w, job, ro, label, tried) {
		const shops = [...(state.me.shops || [])].sort((a, b) => (b.id === homeShopId()) - (a.id === homeShopId()))
		const on = (k, id) => w.location === k && (k === 'site' || (w.shopCompanyId || homeShopId()) === id)
		const chips = shops.map((s) => h('button', {
			class: 'cl-chip' + (on('shop', s.id) ? ' on' : ''), disabled: ro,
			onclick: () => { w.location = 'shop'; w.shopCompanyId = s.id === homeShopId() ? null : s.id; render() },
		}, `${s.code} shop · ${s.place ? s.place + ', ' : ''}${s.state}`))
		chips.push(h('button', {
			class: 'cl-chip' + (on('site') ? ' on' : ''), disabled: ro,
			onclick: () => { w.location = 'site'; render() },
		}, job && job.siteState ? `Job site · ${job.sitePlace ? job.sitePlace + ', ' : ''}${job.siteState}` : 'Job site'))
		const needSite = w.location === 'site' && !(job && job.siteState)
		return h('div', { class: 'cl-field' },
			h('span', { class: 'cl-label' }, label),
			h('div', { class: 'cl-chips' }, chips),
			needSite ? h('div', { class: 'cl-chips' },
				h('input', { class: 'cl-input', style: 'flex:1;min-width:140px', value: w.sitePlace || '', disabled: ro, placeholder: 'Town', 'aria-label': 'Job site town', oninput: (e) => { w.sitePlace = e.target.value } }),
				h('select', { class: 'cl-input' + (tried && whereMissing(w, job) ? ' err' : ''), style: 'width:auto;min-width:120px', disabled: ro, 'aria-label': 'Job site state', onchange: (e) => { w.siteState = e.target.value } },
					stateOptions(w.siteState, 'State…').map(([c, t]) => h('option', { value: c, selected: c === (w.siteState || '').toUpperCase() }, t))),
				h('input', { class: 'cl-input', style: 'flex:1;min-width:160px', value: w.siteCounty || '', disabled: ro, placeholder: 'County or city (if known)', 'aria-label': 'Job site county', list: 'cl-localities', oninput: (e) => { w.siteCounty = e.target.value } }),
				h('datalist', { id: 'cl-localities' }, ((state.me.shops || []).find((x) => x.code === job.companyCode) || { localities: [] }).localities.map((n) => h('option', { value: n })))) : null,
			needSite ? h('span', { class: 'cl-muted' }, 'This job has no site yet. The town and state you type are kept on the job.') : null,
			tried && whereMissing(w, job) ? h('span', { class: 'cl-warn' }, 'Type the job site’s town and pick its state.') : null)
	}

	// --- crew sheets (foremen) ---------------------------------------------------
	const C = () => state.crew

	async function loadCrew() {
		const r = await api('GET', '/crew/sheets?date=' + state.date)
		C().sheets = r.ok ? r.data : []
		if (C().people === null) {
			const p = await api('GET', '/crew/people')
			C().people = p.ok ? p.data : []
		}
	}

	const blankWhere = () => ({ location: 'site', shopCompanyId: null, sitePlace: '', siteState: '' })
	const newLine = (prev) => ({
		id: null, job: prev ? prev.job : null, note: '', tag: prev ? prev.tag : null, hours: {}, members: {},
		where: prev ? { ...prev.where } : blankWhere(),
	})

	function newSheet() {
		const me = state.me.person
		Object.assign(C(), {
			draft: {
				id: null, lunch: true, weatherDelay: false, extraNote: '', locked: false, equipment: [],
				crew: [{ personId: me.id, displayName: me.displayName }],
				lines: [newLine(null)],
			},
			warnings: [], errors: [], tried: false,
		})
		render()
		window.scrollTo({ top: 0 })
	}

	function openSheet(sh) {
		Object.assign(C(), {
			draft: {
				id: sh.id, lunch: !!sh.lunch, weatherDelay: !!sh.weatherDelay, extraNote: sh.extraNote || '', locked: sh.locked,
				equipment: sh.equipment.map((e) => ({ ...e, hours: e.hours ?? '' })),
				crew: sh.crew.map((m) => ({ personId: m.personId, displayName: m.displayName })),
				lines: sh.lines.map((l) => ({
					id: l.id, job: l.job, note: l.note || '', tag: null,
					where: whereFrom(l.location, l.locPlace, l.locState, l.job),
					hours: Object.fromEntries(l.members.map((m) => [m.personId, String(m.hours)])),
					members: Object.fromEntries(l.members.map((m) => [m.personId, m])),
				})),
			},
			warnings: [], errors: [], tried: false,
		})
		render()
		window.scrollTo({ top: 0 })
	}

	const fmtH = (n) => n.toFixed(2).replace(/\.?0+$/, '') || '0'
	const lineTotal = (l) => Object.values(l.hours).reduce((a, v) => a + (parseFloat(v) || 0), 0)
	const personTotal = (d, pid) => d.lines.reduce((a, l) => a + (parseFloat(l.hours[pid]) || 0), 0)
	// Time off without pay: a typed 0 counts, and no note is needed.
	const lineHours = (l) => (isLwop(l.job) ? Object.values(l.hours).some((v) => parseFloat(v) >= 0) : lineTotal(l) > 0)
	const lineNote = (l) => !!l.note.trim() || isLwop(l.job)
	const lineBad = (l) => !l.job || !lineNote(l) || !lineHours(l) || whereMissing(l.where, l.job)

	async function saveSheet() {
		const c = C()
		const d = c.draft
		c.tried = true
		c.errors = []
		if (d.lines.some(lineBad)) { render(); return }
		c.saving = true
		render()
		const r = await api('POST', '/crew/sheets', {
			sheet: {
				id: d.id, date: state.date, lunch: d.lunch, weatherDelay: d.weatherDelay, extraNote: d.extraNote, equipment: d.equipment,
				lines: d.lines.map((l) => ({
					id: l.id, jobId: l.job.id, note: l.note, tag: l.tag, ...whereBody(l.where),
					members: d.crew.filter((m) => parseFloat(l.hours[m.personId]) > 0 || (isLwop(l.job) && parseFloat(l.hours[m.personId]) === 0))
						.map((m) => ({ personId: m.personId, hours: parseFloat(l.hours[m.personId]) })),
				})),
			},
		})
		c.saving = false
		if (!r.ok) {
			c.errors = (r.data && (r.data.errors || [r.data.message])) || ['Could not save. Check your connection and try again.']
			render()
			return
		}
		c.draft = null
		c.warnings = r.data.warnings || []
		state.flash = 'Crew sheet saved'
		await loadCrew()
		await refreshMe()
		render()
		setTimeout(() => { state.flash = ''; render() }, 2500)
	}

	async function deleteSheet() {
		const c = C()
		const r = await api('DELETE', '/crew/sheets/' + c.draft.id)
		if (!r.ok) {
			c.errors = (r.data && (r.data.errors || [r.data.message])) || ['Could not remove the sheet.']
			render()
			return
		}
		c.draft = null
		await loadCrew()
		render()
	}

	function viewCrewList() {
		const c = C()
		const sentBack = (state.me.crewSentBack || []).filter((d) => d !== state.date)
		return [
			officeChangesBanner(),
			sentBack.length ? h('div', { class: 'cl-note warn', style: 'margin-bottom:10px' },
				'The office sent back crew time on ',
				sentBack.map((d, i) => [i ? ', ' : '', h('a', { class: 'cl-link', href: '#', onclick: async (ev) => { ev.preventDefault(); state.date = d; await loadCrew(); render() } }, fmtDay(d))]),
				'.') : null,
			dateBar(loadCrew),
			c.warnings.length ? h('div', { class: 'cl-note warn', role: 'status', style: 'margin-bottom:10px' },
				h('strong', {}, 'Check: '), c.warnings.map((w) => h('div', {}, w))) : null,
			state.flash && (state.flash.startsWith('Saved. ')
				? h('div', { class: 'cl-note info', role: 'status', style: 'margin-top:8px' }, state.flash)
				: h('p', { class: 'cl-muted', style: 'text-align:center' }, state.flash)),
			h('div', { class: 'cl-list' }, c.sheets.length === 0
				? h('span', { class: 'cl-muted' }, 'No crew sheets for this day yet.')
				: c.sheets.map((sh) => {
					const back = sh.lines.flatMap((l) => l.members.filter((m) => m.status === 'sent_back').map((m) => m.displayName))
					const nums = [...new Set(sh.lines.map((l) => jobLine(l.job)))]
					const total = sh.lines.reduce((a, l) => a + l.members.reduce((b, m) => b + Number(m.hours), 0), 0)
					return h('button', { class: 'cl-row', style: 'width:100%;text-align:left;cursor:pointer', onclick: () => openSheet(sh) },
						h('span', {},
							h('div', {}, h('strong', {}, nums.join(', ')), sh.lines.length === 1 && sh.lines[0].job ? [' ', h('span', { class: 'cl-muted' }, jobLabel(sh.lines[0].job))] : null),
							h('div', { class: 'cl-muted' }, `${sh.crew.length} ${sh.crew.length === 1 ? 'person' : 'people'} · ${sh.lines.length} ${sh.lines.length === 1 ? 'line' : 'lines'}${sh.locked ? ' · approved' : ''}`),
							back.length ? h('div', { class: 'cl-review' }, `Sent back: ${[...new Set(back)].join(', ')} · tap to fix`) : null),
						h('strong', {}, total.toFixed(1)))
				})),
			state.date <= state.me.today ? h('button', { class: 'cl-save', style: 'margin-top:14px', onclick: newSheet }, '+ New crew sheet') : null,
		]
	}

	function viewLine(d, l, i, ro) {
		const c = C()
		const missing = (cond) => c.tried && cond
		const job = l.job
		const many = d.lines.length > 1
		return h('div', { class: 'cl-line', style: 'border:1px solid var(--color-border, #ccc);border-radius:10px;padding:10px;margin-bottom:12px' },
			h('div', { class: 'cl-head', style: 'margin:0 0 6px' },
				h('strong', {}, many ? `Line ${i + 1}` : 'Work'),
				h('span', { class: 'cl-muted' }, fmtH(lineTotal(l)) + ' h'),
				!ro && many ? h('button', { class: 'cl-iconbtn', 'aria-label': `Remove line ${i + 1}`, onclick: () => { d.lines.splice(i, 1); render() } }, '✕') : null),
			h('div', { class: 'cl-field' },
				h('span', { class: 'cl-label' }, 'Job'),
				h('button', {
					class: 'cl-jobbtn' + (job ? ' picked' : ''), disabled: ro,
					onclick: () => { state.pickerFor = 'crew'; state.pickerLine = i; state.picker = true; state.quoteFor = null; state.sections = null; loadPicker(); render() },
				},
				h('span', {}, h('div', { class: 'cl-jobnum' }, job ? jobNum(job) : 'Pick a job'), h('div', { class: 'cl-muted' }, job ? jobLabel(job) : '')),
				h('span', { 'aria-hidden': 'true' }, '›')),
				missing(!job) && h('span', { class: 'cl-warn' }, 'Pick a job.'),
				job && job.talkToken ? h('a', { class: 'cl-link', href: OC.generateUrl('/call/' + job.talkToken) }, 'Open job chat') : null),
			job ? whereField(l.where, job, ro, 'Where the crew worked', c.tried) : null,
			h('label', { class: 'cl-field' },
				h('span', { class: 'cl-label' }, isLwop(job) ? 'Note (optional)' : 'Work done'),
				h('input', {
					class: 'cl-input' + (missing(!lineNote(l)) ? ' err' : ''), 'data-spell': 'on', value: l.note, disabled: ro,
					placeholder: isLwop(job) ? '' : 'e.g. set columns, bolt up line 4', oninput: (e) => { l.note = e.target.value },
				}),
				missing(!lineNote(l)) && h('span', { class: 'cl-warn' }, 'Say what the crew worked on.')),
			h('div', { class: 'cl-field' },
				h('span', { class: 'cl-label' }, 'Hours'),
				ro ? null : h('div', { class: 'cl-chips' },
					h('span', { class: 'cl-muted', style: 'align-self:center' }, 'Everyone:'),
					(isLwop(job) ? [0, 4, 8, 10] : [2, 4, 8, 10]).map((n) => h('button', {
						class: 'cl-chip',
						onclick: () => { d.crew.forEach((m) => { if (!(l.members[m.personId] && l.members[m.personId].status === 'approved')) l.hours[m.personId] = String(n) }); render() },
					}, n + ' h'))),
				h('div', { class: 'cl-list' }, d.crew.map((m) => {
					const mem = l.members[m.personId]
					return h('div', { class: 'cl-row' },
						h('span', { style: 'flex:1' }, h('div', {}, m.displayName),
							mem && mem.status === 'sent_back' && mem.reviewNote ? h('div', { class: 'cl-review' }, 'Office: ' + mem.reviewNote) : null),
						h('input', {
							class: 'cl-input', style: 'width:84px;text-align:right', inputmode: 'decimal', value: l.hours[m.personId] || '', disabled: ro,
							'aria-label': `Hours for ${m.displayName}${many ? ' on line ' + (i + 1) : ''}`, placeholder: 'hrs',
							oninput: (e) => { l.hours[m.personId] = e.target.value },
							onchange: () => render(),
						}))
				})),
				missing(!lineHours(l)) && h('span', { class: 'cl-warn' }, isLwop(job) ? 'Type the hours for whoever is off (0 for the whole day off).' : 'Give at least one person hours on this line.')))
	}

	function viewCrewSheet() {
		const c = C()
		const d = c.draft
		const ro = d.locked
		const toggle = (key, label) => h('button', {
			class: 'cl-chip' + (d[key] ? ' on' : ''), 'aria-pressed': d[key] ? 'true' : 'false', disabled: ro,
			onclick: () => { d[key] = !d[key]; render() },
		}, (d[key] ? '✓ ' : '') + label)
		const total = d.crew.reduce((a, m) => a + personTotal(d, m.personId), 0)
		return [
			h('div', { class: 'cl-datebar' },
				h('button', { class: 'cl-iconbtn', 'aria-label': 'Back to crew sheets', onclick: () => { c.draft = null; render() } }, '‹'),
				h('strong', {}, (d.id ? 'Crew sheet' : 'New crew sheet') + ' · ' + fmtDay(state.date)),
				h('span', { style: 'width:44px' })),
			ro ? h('div', { class: 'cl-note info', style: 'margin-bottom:12px' }, 'This sheet is approved and locked. Ask the office if something needs changing.') : null,
			h('div', { class: 'cl-field' },
				h('div', { class: 'cl-head', style: 'margin:0' },
					h('span', { class: 'cl-label' }, 'Crew'),
					h('span', { class: 'cl-muted' }, 'Total ', h('strong', {}, fmtH(total)), ' h')),
				h('div', { class: 'cl-list' }, d.crew.map((m, i) => h('div', { class: 'cl-row' },
					h('span', { style: 'flex:1' }, h('strong', {}, m.displayName)),
					h('span', { class: 'cl-muted' }, fmtH(personTotal(d, m.personId)) + ' h'),
					ro ? null : h('button', {
						class: 'cl-iconbtn', 'aria-label': 'Take ' + m.displayName + ' off this sheet',
						onclick: () => { d.crew.splice(i, 1); d.lines.forEach((l) => { delete l.hours[m.personId] }); render() },
					}, '✕')))),
				ro ? null : h('button', { class: 'cl-chip', style: 'width:100%', onclick: () => { c.adding = true; render() } }, '+ Add people')),
			d.lines.map((l, i) => viewLine(d, l, i, ro)),
			ro ? null : h('button', { class: 'cl-chip', style: 'width:100%;margin-bottom:12px', onclick: () => { d.lines.push(newLine(d.lines[d.lines.length - 1])); render() } }, '+ Add a line (another job or task)'),
			h('div', { class: 'cl-field' },
				h('span', { class: 'cl-label' }, 'The day'),
				h('div', { class: 'cl-chips' }, toggle('lunch', 'Lunch taken'), toggle('weatherDelay', 'Weather delay'))),
			h('div', { class: 'cl-field' },
				h('span', { class: 'cl-label' }, 'Equipment'),
				d.equipment.map((eq, i) => h('div', { class: 'cl-eq' },
					h('input', { class: 'cl-input', value: eq.name, disabled: ro, placeholder: 'e.g. Genie S-60, welder', 'aria-label': 'Equipment name', oninput: (e) => { eq.name = e.target.value } }),
					h('div', { class: 'cl-chips' },
						[['owned', 'Ours'], ['rental', 'Rental']].map(([k, lb]) => h('button', { class: 'cl-chip' + (eq.kind === k ? ' on' : ''), disabled: ro, onclick: () => { eq.kind = k; render() } }, lb)),
						h('input', { class: 'cl-input', style: 'width:84px', inputmode: 'decimal', value: eq.hours, disabled: ro, placeholder: 'hrs', 'aria-label': 'Equipment hours', oninput: (e) => { eq.hours = e.target.value } }),
						ro ? null : h('button', { class: 'cl-iconbtn', 'aria-label': 'Remove equipment', onclick: () => { d.equipment.splice(i, 1); render() } }, '✕')))),
				ro ? null : h('button', { class: 'cl-chip', style: 'width:100%', onclick: () => { d.equipment.push({ name: '', kind: 'owned', hours: '' }); render() } }, '+ Add equipment')),
			h('label', { class: 'cl-field' },
				h('span', { class: 'cl-label' }, 'Subs, customer requests, change orders (optional)'),
				h('textarea', { class: 'cl-input', style: 'min-height:70px;padding:8px 10px', disabled: ro, oninput: (e) => { d.extraNote = e.target.value } }, d.extraNote)),
			c.errors.length ? h('div', { class: 'cl-note err', role: 'alert' }, c.errors.map((e) => h('div', {}, e))) : null,
			ro ? null : h('button', { class: 'cl-save', disabled: c.saving, onclick: saveSheet }, c.saving ? 'Saving…' : 'Save crew sheet'),
			!ro && d.id ? h('button', { class: 'cl-chip', style: 'width:100%;margin-top:8px', onclick: deleteSheet }, 'Delete this sheet') : null,
		]
	}

	function viewAddPeople() {
		const c = C()
		const d = c.draft
		const on = new Set(d.crew.map((m) => m.personId))
		const groups = {}
		for (const p of c.people || []) (groups[p.company || ''] ||= []).push(p)
		return h('div', { class: 'cl-sheet', role: 'dialog', 'aria-label': 'Add people' },
			h('div', { class: 'cl-sheet-head' },
				h('button', { class: 'cl-iconbtn', 'aria-label': 'Done', onclick: () => { c.adding = false; render() } }, '‹'),
				h('strong', {}, 'Who was on this crew?')),
			h('div', { class: 'cl-sheet-body' },
				Object.entries(groups).map(([co, list]) => [
					h('div', { class: 'cl-sec' }, co || 'Other'),
					list.map((p) => h('label', { class: 'cl-pick', style: 'cursor:pointer' },
						h('span', {}, h('div', { class: 'cl-jobnum', style: 'font-size:15px' }, p.displayName), p.isForeman ? h('div', { class: 'cl-muted' }, 'Foreman') : null),
						h('input', {
							type: 'checkbox', checked: on.has(p.id), style: 'width:24px;height:24px',
							onchange: (e) => {
								if (e.target.checked) {
									d.crew.push({ personId: p.id, displayName: p.displayName })
									// Same hours as the first person on each line, to save typing.
									d.lines.forEach((l) => { const first = d.crew.find((m) => l.hours[m.personId]); if (first) l.hours[p.id] = l.hours[first.personId] })
								} else {
									const locked = d.lines.some((l) => l.members[p.id] && l.members[p.id].status === 'approved')
									const i = d.crew.findIndex((m) => m.personId === p.id)
									if (i >= 0 && !locked) { d.crew.splice(i, 1); d.lines.forEach((l) => { delete l.hours[p.id] }) }
								}
							},
						}))),
				]),
				h('button', { class: 'cl-save', style: 'margin-top:16px', onclick: () => { c.adding = false; render() } }, 'Done')))
	}

	function dateBar(reload, ahead) {
		return h('div', { class: 'cl-datebar' },
			h('button', { class: 'cl-iconbtn', 'aria-label': 'Previous day', onclick: () => goDay(addDays(state.date, -1), reload) }, '‹'),
			h('strong', {}, fmtDay(state.date) + (state.date === state.me.today ? ' · today' : '')),
			h('button', {
				class: 'cl-iconbtn', 'aria-label': 'Next day', disabled: state.date >= (ahead ? lastDay() : state.me.today),
				onclick: () => goDay(addDays(state.date, 1), reload),
			}, '›'))
	}

	// --- views ---------------------------------------------------------------
	function viewDay() {
		const job = state.job
		const lwop = isLwop(job)
		const noteMissing = state.tried && !state.note.trim() && !lwop
		const hoursMissing = state.tried && !hoursOk()
		const jobMissing = state.tried && !job
		const total = sum(state.entries)
		const sentBack = (state.me.sentBack || []).filter((d) => d !== state.date)
		const canEnter = state.me.person.entryMode === 'self' || state.me.person.isForeman
		return [
			officeChangesBanner(),
			sentBack.length ? h('div', { class: 'cl-note warn', style: 'margin-bottom:10px' },
				'The office sent back time to fix on ',
				sentBack.map((d, i) => [i ? ', ' : '', h('a', { class: 'cl-link', href: '#', onclick: async (ev) => { ev.preventDefault(); state.date = d; cancelEdit(); await loadDay(); render() } }, fmtDay(d))]),
				'.') : null,
			dateBar(loadDay, canEnter),
			canEnter && isAhead(state.date) ? h('div', { class: 'cl-note info', style: 'margin-bottom:10px' }, 'This day is still to come. Only time off can go in ahead: PTO, LWOP or holiday. You can change it until the office approves it with its pay period.',
				h('div', {}, h('a', { class: 'cl-link', href: '#', onclick: (ev) => { ev.preventDefault(); goDay(state.me.today, loadDay) } }, 'Back to today'))) : null,
			...(canEnter ? [
			h('div', { class: 'cl-field' },
				h('span', { class: 'cl-label' }, 'Job'),
				h('button', { class: 'cl-jobbtn' + (job ? ' picked' : ''), onclick: () => { state.pickerFor = 'self'; state.picker = true; state.quoteFor = null; state.sections = null; loadPicker(); render() } },
					h('span', {},
						h('div', { class: 'cl-jobnum' }, job ? jobNum(job) : isAhead(state.date) ? 'Pick the time off' : 'Pick a job'),
						h('div', { class: 'cl-muted' }, job ? jobLabel(job) : isAhead(state.date) ? 'PTO, LWOP or holiday' : 'Active jobs, quotes, shop and office')),
					h('span', { 'aria-hidden': 'true' }, '›')),
				jobMissing && h('span', { class: 'cl-warn' }, 'Pick a job to save.'),
				job && job.talkToken ? h('a', { class: 'cl-link', href: OC.generateUrl('/call/' + job.talkToken) }, 'Open job chat') : null,
				job && held(job) && h('div', { class: 'cl-note warn' }, `Closed job: your hours wait until the office reopens ${job.number}.`),
				job && job.closingUntil && h('div', { class: 'cl-note info' }, `${job.number} is closed. Time for it still goes in as usual until ${fmtShort(job.closingUntil)}.`),
				job && job.kind === 'quote' && h('div', { class: 'cl-note info' }, 'Quoting time. It counts as quoting overhead unless this quote is won, then moves to the job.'),
				job && job.kind === 'timeoff' && job.number === 'VAC' && ptoYear(state.date) ? h('div', { class: 'cl-note info' }, ptoLine(ptoYear(state.date))) : null,
				job && job.kind === 'timeoff' && job.number === 'UNP' ? h('div', { class: 'cl-note info' }, 'Time off without pay: kept on record, not paid and not taken from your PTO. Hours can be 0, and a note is optional.') : null),
			job && job.kind !== 'timeoff' ? whereField(state.where, job, false, 'Where', state.tried) : null,
			h('div', { class: 'cl-field' },
				h('span', { class: 'cl-label' }, 'Hours'),
				h('div', { class: 'cl-chips' }, (lwop ? [0].concat(HOURS) : HOURS).map((n) =>
					h('button', { class: 'cl-chip' + (state.hours === n && !state.hoursText ? ' on' : ''), onclick: () => { state.hours = n; state.hoursText = ''; render() } }, String(n)))),
				h('label', { class: 'cl-muted' }, 'Other ',
					h('input', {
						class: 'cl-input', style: 'width:100px', inputmode: 'decimal', value: state.hoursText,
						oninput: (e) => {
							state.hoursText = e.target.value
							const v = parseFloat(e.target.value)
							state.hours = isNaN(v) ? null : v
							e.target.closest('.cl-field').querySelectorAll('.cl-chip').forEach((c) => c.classList.remove('on'))
						},
					})),
				hoursMissing && h('span', { class: 'cl-warn' }, 'Enter your hours to save.')),
			h('label', { class: 'cl-field' },
				h('span', { class: 'cl-label' }, lwop ? 'Note (optional)' : 'Work done'),
				h('input', {
					class: 'cl-input' + (noteMissing ? ' err' : ''), 'data-spell': 'on', 'aria-label': lwop ? 'Note' : 'Work done', value: state.note, placeholder: lwop ? '' : 'e.g. fit and weld ladder rails',
					oninput: (e) => { state.note = e.target.value },
				}),
				noteMissing && h('span', { class: 'cl-warn' }, 'Say what you worked on to save.')),
			state.errors.length > 0 && h('div', { class: 'cl-note err', role: 'alert' }, state.errors.join(' ')),
			h('button', { class: 'cl-save', disabled: state.saving, onclick: save }, state.saving ? 'Saving…' : (state.editingId ? 'Save changes' : 'Save entry')),
			state.editingId ? h('button', { class: 'cl-chip', style: 'width:100%;margin-top:8px', onclick: cancelEdit }, 'Cancel changes') : null,
			state.flash && (state.flash.startsWith('Saved. ')
				? h('div', { class: 'cl-note info', role: 'status', style: 'margin-top:8px' }, state.flash)
				: h('p', { class: 'cl-muted', style: 'text-align:center' }, state.flash)),
			] : [h('div', { class: 'cl-note info', style: 'margin-bottom:10px' }, 'Your time is entered by your foreman on the crew sheet. It shows here once it’s in.')]),
			h('div', { class: 'cl-head', style: 'margin-top:18px' },
				h('span', { class: 'cl-label' }, `Logged · ${total.toFixed(1)} h`)),
			h('div', { class: 'cl-list' }, state.entries.length === 0
				? h('span', { class: 'cl-muted' }, 'Nothing logged for this day yet.')
				: state.entries.map((e) => {
					const can = e.status !== 'approved' && !e.crewDayId
					return h('div', { class: 'cl-row' + (state.editingId === e.id ? ' editing' : '') },
					h('span', {
						class: can ? 'cl-tap' : '', role: can ? 'button' : null, tabindex: can ? 0 : null,
						'aria-label': can ? 'Change this entry' : null,
						onclick: () => { if (can) startEdit(e) },
					},
						h('div', {}, h('strong', {}, e.job ? [coTag(e.job), shownCode(e.job.number)].filter(Boolean).join(' ') : '?'), e.job && jobShort(e.job) ? h('span', {}, ' · ' + jobShort(e.job)) : null, h('div', { class: 'cl-muted' }, e.note)),
						h('div', { class: 'cl-status ' + e.status }, statusText(e)),
						e.crewDayId ? h('div', { class: 'cl-muted' }, 'From a foreman’s crew sheet') : null,
						e.status === 'sent_back' && e.reviewNote && !e.crewDayId ? h('div', { class: 'cl-review' }, 'Office: ' + e.reviewNote + ' · tap to fix') : null,
						changeFor(e.id) ? h('div', { class: 'cl-review' }, ({ add: 'Added', change: 'Changed' }[changeFor(e.id).action] || 'Changed') + ' by the office: ' + changeFor(e.id).reason) : null),
					h('span', { style: 'display:flex;gap:8px;align-items:center' },
						h('strong', {}, Number(e.hours).toFixed(1)),
						can && h('button', { 'aria-label': 'Remove entry', onclick: () => remove(e.id) }, '✕')))
				})),
		]
	}

	function statusText(e) {
		const where = e.locState ? ` · ${e.location === 'site' ? 'site' : 'shop'}, ${e.locState}` : ''
		return ({ submitted: 'Submitted', approved: 'Approved', sent_back: 'Sent back', pending_reopen: 'Waiting for reopen' }[e.status] || e.status) + where
	}

	function viewWeek() {
		const start = weekStart(state.date)
		const days = [...Array(7).keys()].map((i) => addDays(start, i))
		const canAhead = state.me.person.entryMode === 'self' || state.me.person.isForeman
		return [
			h('div', { class: 'cl-datebar' },
				h('button', { class: 'cl-iconbtn', 'aria-label': 'Previous week', onclick: async () => { state.date = addDays(state.date, -7); await loadWeek(); render() } }, '‹'),
				h('strong', {}, `${fmtDay(start)} – ${fmtDay(addDays(start, 6))}`),
				h('button', {
					class: 'cl-iconbtn', 'aria-label': 'Next week', disabled: addDays(start, 7) > (canAhead ? lastDay() : state.me.today),
					onclick: async () => { state.date = addDays(state.date, 7); await loadWeek(); render() },
				}, '›')),
			h('div', { class: 'cl-week-total' }, h('span', { class: 'cl-muted' }, 'Week total'), h('strong', {}, sum(state.week).toFixed(1) + ' h')),
			h('div', { class: 'cl-list' }, days.map((d) => {
				const list = state.week.filter((e) => e.workDate === d)
				const future = isAhead(d)
				return h('button', {
					class: 'cl-row', style: 'width:100%;text-align:left;cursor:pointer', disabled: future && !canAhead && !list.length,
					onclick: () => { state.tab = 'day'; return goDay(d, loadDay) },
				},
				h('span', {}, h('div', {}, h('strong', {}, fmtDay(d))), h('div', { class: 'cl-muted' }, list.length ? [...new Set(list.map((e) => jobLine(e.job)))].join(', ') : future ? (canAhead ? 'Add time off' : '') : 'No time')),
				h('strong', {}, list.length ? sum(list).toFixed(1) : future ? '' : '—'))
			})),
		]
	}

	function viewPicker() {
		let s = state.sections
		if (s && state.pickerFor !== 'crew' && isAhead(state.date)) {
			// a day still to come takes time off only
			const off = [...new Map(Object.values(s).flat().filter((j) => j && j.kind === 'timeoff').map((j) => [j.id, j])).values()]
			s = { overhead: off }
		}
		const row = (j) => h('button', { class: 'cl-pick', onclick: () => pick(j) },
			h('span', {}, h('div', { class: 'cl-jobnum' }, (coTag(j) ? coTag(j) + ' ' : '') + jobNum(j)), h('div', { class: 'cl-muted' }, [j.jobCode, jobWhat(j)].filter(Boolean).join(' · '))),
			h('span', { class: 'cl-muted' }, j.closingUntil ? 'Closing ' + fmtShort(j.closingUntil) : j.status === 'closed' ? 'Closed' : (j.kind === 'quote' ? 'Quote' : '')))
		const sec = (title, list, cls) => list && list.length ? [h('div', { class: 'cl-sec' + (cls ? ' ' + cls : '') }, title), ...list.map(row)] : []
		let timer = null
		const qf = state.quoteFor
		if (qf) {
			const quotes = s && s.quotes ? s.quotes.filter((q) => q.companyId === qf.companyId) : []
			return h('div', { class: 'cl-sheet', role: 'dialog', 'aria-label': 'Which quote?' },
				h('div', { class: 'cl-sheet-head' },
					h('button', { class: 'cl-iconbtn', 'aria-label': 'Back', onclick: () => { state.quoteFor = null; render() } }, '‹'),
					h('input', {
						class: 'cl-input', placeholder: 'Search quote number or customer', value: state.query, 'aria-label': 'Search quotes',
						oninput: (e) => { state.query = e.target.value; clearTimeout(timer); timer = setTimeout(loadPicker, 250) },
					})),
				h('div', { class: 'cl-sheet-body' },
					h('div', { class: 'cl-sec' }, `${jobNum(qf)} ${jobWhat(qf) || 'Quoting'}: which quote?`),
					quotes.map(row),
					s && !quotes.length ? h('p', { class: 'cl-muted' }, state.query ? 'No open quote matches that search.' : 'No open quotes.') : null,
					h('button', { class: 'cl-pick', onclick: () => pick(qf) },
						h('span', {}, h('div', { class: 'cl-jobnum' }, 'No particular quote'), h('div', { class: 'cl-muted' }, 'General quoting time'))))) 
		}
		return h('div', { class: 'cl-sheet', role: 'dialog', 'aria-label': 'Pick a job' },
			h('div', { class: 'cl-sheet-head' },
				h('button', { class: 'cl-iconbtn', 'aria-label': 'Back', onclick: () => { state.picker = false; render() } }, '‹'),
				h('input', {
					class: 'cl-input', placeholder: 'Search number, customer, part', value: state.query, 'aria-label': 'Search jobs',
					oninput: (e) => { state.query = e.target.value; clearTimeout(timer); timer = setTimeout(loadPicker, 250) },
				})),
			h('div', { class: 'cl-sheet-body' },
				s === null ? h('p', { class: 'cl-muted' }, 'Loading…') : [
					s.pinned && s.pinned.length ? h('div', { class: 'cl-pinned' }, s.pinned.map((j) =>
						h('button', { class: 'cl-pick', onclick: () => pick(j) }, h('div', { class: 'cl-jobnum' }, (coTag(j) ? coTag(j) + ' ' : '') + jobNum(j)), h('div', { class: 'cl-muted' }, jobWhat(j))))) : null,
					sec('My recent', s.recent),
					sec('Active jobs', s.active),
					sec(state.pickerFor !== 'crew' && isAhead(state.date) ? 'Time off' : 'Other overhead', s.overhead),
					sec('Quotes · quoting overhead unless won', s.quotes),
					sec('Closed jobs', s.closed, 'closed'),
					state.query && !['active', 'overhead', 'quotes', 'closed'].some((k) => s[k] && s[k].length)
						? h('p', { class: 'cl-muted' }, 'No jobs match that search.') : null,
					!state.query && (state.pickerFor === 'crew' || !isAhead(state.date)) && h('p', { class: 'cl-muted', style: 'margin-top:16px' }, 'Looking for an old job? Search for it to see closed jobs.'),
				]))
	}

	function viewClosedPrompt() {
		const j = state.closedPrompt
		return h('div', { class: 'cl-modal' },
			h('div', { class: 'cl-modal-card', role: 'dialog', 'aria-label': 'Closed job' },
				h('strong', { style: 'font-size:18px' }, `${j.number} is closed`),
				h('span', { class: 'cl-muted' }, `${jobLabel(j)}. Your hours will wait as pending until the office reopens the job.`),
				h('span', { class: 'cl-label' }, 'What is this work?'),
				h('div', { class: 'cl-chips' }, TAGS.map(([k, l]) => h('button', { class: 'cl-chip' + (state.tag === k ? ' on' : ''), onclick: () => { state.tag = k; render() } }, l))),
				h('button', { class: 'cl-save', onclick: () => choose(j) }, 'Log as pending'),
				h('button', { class: 'cl-chip', onclick: () => { state.closedPrompt = null; state.tag = null; render() } }, 'Cancel')))
	}

	// --- quotes started from the phone (no prices) -----------------------------
	async function loadQuotes() {
		const r = await api('GET', '/field-quotes')
		state.fq.data = r.ok ? r.data : { companies: [], quotes: [] }
	}

	// Photos picked for a quote: shrunk, sent in pieces, then filed in the quote's Pictures folder and
	// posted in its chat (0.7.1).
	async function sendQuotePhotos(quoteId, files, caption) {
		const f = state.fq
		const tokens = []
		for (let i = 0; i < files.length; i++) {
			f.progress = `Sending photo ${i + 1} of ${files.length}…`
			render()
			const t = await uploadFile(await prepareFile(files[i]))
			if (t) tokens.push(t)
		}
		f.progress = ''
		if (!tokens.length) return { ok: false, errors: ['The photos didn’t send. Try again with a better signal.'] }
		const r = await api('POST', '/field-quote-photos', { quoteId, tokens, caption: caption || '' })
		return { ok: r.ok, added: r.data && r.data.added, errors: (r.data && (r.data.errors || [r.data.message])) || [] }
	}

	function photoPicker(onPick) {
		return h('label', { class: 'cl-chip', style: 'display:inline-block;cursor:pointer' }, '📷 Add photos',
			h('input', { type: 'file', accept: 'image/*', multiple: true, style: 'display:none', onchange: (e) => { onPick(Array.from(e.target.files || [])); e.target.value = '' } }))
	}

	function viewQuotes() {
		const f = state.fq
		const WORK = [['field', 'Field'], ['fab', 'Fabrication'], ['mach', 'Machining'], ['mix', 'Fab and machining']]
		if (!f.data) return [h('p', { class: 'cl-muted' }, 'Loading…')]
		if (f.draft) {
			const d = f.draft
			d.photos = d.photos || []
			const input = (key, label, ph, extra) => h('label', { class: 'cl-field' },
				h('span', { class: 'cl-label' }, label),
				h('input', Object.assign({ class: 'cl-input', value: d[key] || '', placeholder: ph || '', oninput: (e) => { d[key] = e.target.value } }, extra || {})))
			return [
				f.data.companies.length > 1 ? h('div', { class: 'cl-field' },
					h('span', { class: 'cl-label' }, 'What company?'),
					h('div', { class: 'cl-chips' }, f.data.companies.map((c) => h('button', { class: 'cl-chip' + (String(d.companyId) === String(c.id) ? ' on' : ''), onclick: () => { d.companyId = c.id; render() } }, c.code)))) : null,
				input('customer', 'Who is it for? (customer)', 'e.g. the plant or contractor'),
				input('quoteContact', 'Contact person (optional)', 'Who asked for it'),
				input('quoteContactPhone', 'Contact’s phone (optional)', '', { type: 'tel', inputmode: 'tel' }),
				input('description', 'Short description', 'e.g. new handrail on the line 4 platform', { 'data-spell': 'on' }),
				h('div', { class: 'cl-field' },
					h('span', { class: 'cl-label' }, 'Photos'),
					h('div', {}, photoPicker((list) => { d.photos = d.photos.concat(list).slice(0, 20); render() }),
						d.photos.length ? h('span', { class: 'cl-muted' }, ` ${d.photos.length} picked `) : null,
						d.photos.length ? h('button', { class: 'cl-chip', onclick: () => { d.photos = []; render() } }, 'Clear') : null)),
				h('details', {},
					h('summary', { class: 'cl-muted' }, 'More (optional): type of work, site, notes'),
					h('div', { class: 'cl-field' },
						h('span', { class: 'cl-label' }, 'Type of work'),
						h('div', { class: 'cl-chips' }, WORK.map(([k, l]) => h('button', { class: 'cl-chip' + (d.workType === k ? ' on' : ''), onclick: () => { d.workType = k; render() } }, l)))),
					input('sitePlace', 'Job site town', 'Leave empty for shop work'),
					h('label', { class: 'cl-field' },
						h('span', { class: 'cl-label' }, 'State'),
						h('select', { class: 'cl-input', style: 'width:auto', onchange: (e) => { d.siteState = e.target.value } },
							stateOptions(d.siteState, '—').map(([c, t]) => h('option', { value: c, selected: c === (d.siteState || '') }, t)))),
					h('label', { class: 'cl-field' },
						h('span', { class: 'cl-label' }, 'Notes for the estimator'),
						h('textarea', { class: 'cl-input', rows: 3, oninput: (e) => { d.notes = e.target.value } }, d.notes || ''))),
				h('p', { class: 'cl-muted' }, 'You get the quote number and a chat with the office; what you typed and the photos go into that chat.'),
				f.progress ? h('div', { class: 'cl-note info', role: 'status' }, f.progress) : null,
				f.errors.length ? h('div', { class: 'cl-note warn', role: 'alert' }, f.errors.map((e) => h('div', {}, e))) : null,
				h('button', {
					class: 'cl-save', disabled: f.saving,
					onclick: async () => {
						f.errors = []
						if (f.data.companies.length > 1 && !d.companyId) { f.errors = ['Pick the company.']; render(); return }
						if (!(d.customer || '').trim() || !(d.description || '').trim()) { f.errors = ['Enter who it’s for and a short description.']; render(); return }
						f.saving = true; render()
						const { photos, ...data } = d
						const r = await api('POST', '/field-quotes', { data })
						if (!r.ok) { f.saving = false; f.errors = (r.data && (r.data.errors || [r.data.message])) || ['That didn’t work.']; render(); return }
						const q = r.data.quote
						let msg = `Quote ${q.number} started.` + (r.data.notes && r.data.notes.length ? ' ' + r.data.notes.join(' ') : '')
						if (photos.length) {
							const p = await sendQuotePhotos(q.id, photos)
							msg += p.ok ? ` ${p.added} photo${p.added === 1 ? '' : 's'} added to the chat.` : ' Photos: ' + p.errors.join(' ') + ' Use “Add photos” on the quote to try again.'
						}
						f.saving = false
						f.draft = null
						f.flash = msg
						await loadQuotes()
						render()
					},
				}, f.saving ? 'Starting…' : 'Start quote'),
				h('button', { class: 'cl-chip', onclick: () => { f.draft = null; f.errors = []; render() } }, 'Cancel'),
			]
		}
		const STATUS = { open: 'Open', won: 'Won', lost: 'Lost' }
		const addTo = async (q, list) => {
			if (!list.length) return
			f.flash = ''; f.errors = []
			const p = await sendQuotePhotos(q.id, list)
			f.flash = p.ok ? `${p.added} photo${p.added === 1 ? '' : 's'} added to ${q.number}’s chat.` + (p.errors.length ? ' ' + p.errors.join(' ') : '') : ''
			f.errors = p.ok ? [] : p.errors
			render()
		}
		return [
			f.flash ? h('div', { class: 'cl-note info', role: 'status' }, f.flash) : null,
			f.progress ? h('div', { class: 'cl-note info', role: 'status' }, f.progress) : null,
			f.errors.length ? h('div', { class: 'cl-note warn', role: 'alert' }, f.errors.map((e) => h('div', {}, e))) : null,
			h('button', { class: 'cl-save', onclick: () => { f.flash = ''; f.errors = []; f.draft = { companyId: f.data.companies.length === 1 ? f.data.companies[0].id : null, workType: 'field', photos: [] }; render() } }, '+ Start a quote'),
			h('div', { class: 'cl-sec' }, 'Quotes you started'),
			f.data.quotes.length === 0 ? h('p', { class: 'cl-muted' }, 'None yet.') : null,
			h('div', { class: 'cl-list' }, f.data.quotes.map((q) => h('div', { class: 'cl-row' },
				h('span', {},
					h('div', {}, h('strong', {}, q.number), ' ', h('span', { class: 'cl-muted' }, [q.companyCode, STATUS[q.status] || q.status, q.wonJobNumber ? 'job ' + q.wonJobNumber : null].filter(Boolean).join(' · '))),
					h('div', { class: 'cl-muted' }, [q.customer, q.quoteContact, q.description].filter(Boolean).join(' · '))),
				h('span', { style: 'display:flex;gap:6px;align-items:center' },
					q.status === 'open' ? photoPicker((list) => addTo(q, list)) : null,
					q.talkToken ? h('a', { class: 'cl-link', href: OC.generateUrl('/call/' + q.talkToken) }, 'Chat') : null)))),
		]
	}

	// --- receipts and supplier invoices (06) ------------------------------------
	const money = (v) => (v === null || v === undefined || v === '' ? '' : '$' + Number(v).toLocaleString(undefined, { minimumFractionDigits: 2, maximumFractionDigits: 2 }))

	async function loadReceipts() {
		const r = await api('GET', '/receipts')
		state.rc.data = r.ok ? r.data : { receipts: [], jobs: [], companies: [], kinds: {}, paid: {}, error: (r.data && r.data.message) || 'Couldn’t load receipts.' }
	}

	function receiptStatus(x) {
		if (x.paidHow === 'personal') return x.settledAt ? 'Paid back ' + x.settledAt : 'To pay you back'
		if (x.paidHow === 'invoice') return x.settledAt ? 'Paid ' + x.settledAt : x.invoiceToCome ? 'Invoice to come' : 'Unpaid' + (x.dueDate ? ', due ' + x.dueDate : '')
		return ''
	}

	function viewReceipts() {
		const R = state.rc
		if (!R.data) return [h('p', { class: 'cl-muted' }, 'Loading…')]
		if (R.data.error) return [h('div', { class: 'cl-note warn' }, R.data.error)]
		if (R.draft) return viewReceiptForm()
		if (state.rv.open) return viewReceiving()
		return [
			R.flash ? h('div', { class: 'cl-note info', role: 'status' }, R.flash) : null,
			R.data.pos && R.data.pos.length ? h('button', { class: 'cl-chip', style: 'margin-bottom:8px', onclick: async () => { state.rv.open = true; state.rv.po = null; state.rv.flash = ''; state.rv.data = null; render(); await loadReceiving(); render() } }, '📦 Receive material on a PO') : null,
			h('button', {
				class: 'cl-save',
				onclick: () => {
					R.flash = ''; R.errors = []; R.files = []; R.jobQuery = ''
					R.draft = { kind: 'receipt', paidHow: 'card', jobId: R.data.todayJobId || '', docDate: (() => { const t = new Date(); return new Date(t.getTime() - t.getTimezoneOffset() * 60000).toISOString().slice(0, 10) })(), vendor: '', amount: '', card: '', note: '' }
					render()
				},
			}, '+ Add a receipt'),
			h('div', { class: 'cl-sec' }, 'Yours'),
			R.data.receipts.length === 0 ? h('p', { class: 'cl-muted' }, 'None yet.') : null,
			h('div', { class: 'cl-list' }, R.data.receipts.map((x) => h('div', { class: 'cl-row' },
				h('span', {},
					h('div', {}, h('strong', {}, x.vendor || (R.data.kinds[x.kind] || 'Receipt')), ' ', h('span', {}, money(x.amount))),
					h('div', { class: 'cl-muted' }, [x.docDate, x.jobLabel, x.poNumber ? 'PO ' + x.poNumber : null, R.data.paid[x.paidHow] + (x.card ? ' ' + x.card : ''), receiptStatus(x), x.ocrPending ? 'reading the picture…' : null].filter(Boolean).join(' · '))),
				h('span', {},
					x.files.length ? h('a', { class: 'cl-link', href: OC.generateUrl(`/apps/crewledger/receipt/${x.id}/0`), target: '_blank', rel: 'noopener' }, 'View') : null,
					!x.settledAt ? h('button', { class: 'cl-chip', onclick: () => { R.errors = []; R.files = []; R.draft = { ...x }; render() } }, 'Edit') : null)))),
		]
	}

	function viewReceiptForm() {
		const R = state.rc
		const d = R.draft
		const D = R.data
		const job = D.jobs.find((j) => String(j.id) === String(d.jobId))
		const co = job ? D.companies.find((c) => c.id === job.companyId) : null
		const termList = job ? ((D.terms || {})[String(job.companyId)] || []) : []
		const input = (key, label, extra) => h('label', { class: 'cl-field' },
			h('span', { class: 'cl-label' }, label),
			h('input', Object.assign({ class: 'cl-input', value: d[key] || '', oninput: (e) => { d[key] = e.target.value } }, extra || {})))
		const chips = (key, opts, after) => h('div', { class: 'cl-chips' }, Object.entries(opts).map(([k, l]) =>
			h('button', { class: 'cl-chip' + (d[key] === k ? ' on' : ''), onclick: () => { d[key] = k; if (after) after(k); render() } }, l)))
		// 0.8.11: suppliers of the job's company are suggested as the vendor is typed; a store that isn't on the
		// list is just typed. Only this box changes while typing, so the keyboard stays open.
		const supList = (D.suppliers || {})[job ? String(job.companyId) : ''] || []
		const vendorBox = () => {
			const hits = h('div', { class: 'cl-chips', style: 'scroll-margin-bottom:96px', 'aria-label': 'Suppliers that fit' })
			const box = h('input', { class: 'cl-input', value: d.vendor || '', placeholder: 'e.g. the supply house', autocomplete: 'off',
				oninput: (e) => { d.vendor = e.target.value; d.supplierId = null; paint(); hits.scrollIntoView({ block: 'nearest' }) } })
			const paint = () => {
				const on = d.supplierId && supList.find((s) => String(s.id) === String(d.supplierId))
				hits.replaceChildren(...(on ? [h('span', { class: 'cl-muted' }, '✓ On our supplier list')]
					: nameHits(supList, d.vendor, 5).map((s) => h('button', { type: 'button', class: 'cl-chip', onclick: () => { d.supplierId = s.id; d.vendor = s.name; box.value = s.name; paint() } }, s.name))))
			}
			paint()
			return h('div', { class: 'cl-field' }, h('label', { class: 'cl-field', style: 'margin:0' }, h('span', { class: 'cl-label' }, 'Vendor'), box), hits)
		}
		const q = R.jobQuery.trim().toLowerCase()
		const jobs = D.jobs.filter((j) => !q || j.label.toLowerCase().includes(q)).slice(0, 60)
		const picker = h('input', { type: 'file', accept: 'image/*,application/pdf', multiple: true, style: 'display:none', id: 'cl-rc-file',
			onchange: async (e) => { for (const f of e.target.files) R.files.push({ name: f.name, file: f, url: f.type.startsWith('image/') ? URL.createObjectURL(f) : null }); e.target.value = ''; render() } })
		const camera = h('input', { type: 'file', accept: 'image/*', capture: 'environment', style: 'display:none', id: 'cl-rc-cam',
			onchange: async (e) => { for (const f of e.target.files) R.files.push({ name: f.name, file: f, url: URL.createObjectURL(f) }); e.target.value = ''; render() } })
		return [
			!d.id ? h('div', { class: 'cl-field' },
				h('span', { class: 'cl-label' }, 'Photo or scan'),
				picker, camera,
				h('div', { class: 'cl-chips' },
					h('button', { class: 'cl-chip', onclick: () => document.getElementById('cl-rc-cam').click() }, '📷 Take photo'),
					h('button', { class: 'cl-chip', onclick: () => document.getElementById('cl-rc-file').click() }, 'Choose file or PDF')),
				R.files.length ? h('div', { class: 'cl-chips' }, R.files.map((f, i) => h('span', { class: 'cl-chip on' },
					f.url ? h('img', { src: f.url, alt: '', style: 'height:48px;vertical-align:middle;margin-right:6px' }) : null,
					f.name.length > 24 ? f.name.slice(0, 22) + '…' : f.name, ' ',
					h('button', { class: 'cl-iconbtn', 'aria-label': 'Remove ' + f.name, onclick: () => { R.files.splice(i, 1); render() } }, '×')))) : null,
				h('span', { class: 'cl-muted' }, 'Several photos for a long receipt are fine.')) : null,
			h('div', { class: 'cl-field' },
				h('span', { class: 'cl-label' }, 'Job or overhead code'),
				h('input', { class: 'cl-input', placeholder: 'Search number, customer or code', value: R.jobQuery, 'aria-label': 'Search receipt jobs',
					oninput: (e) => { R.jobQuery = e.target.value; render() } }),
				h('select', { class: 'cl-input', 'aria-label': 'Job', onchange: (e) => { d.jobId = e.target.value; render() } },
					h('option', { value: '' }, 'Pick one…'),
					job && !jobs.includes(job) ? h('option', { value: String(job.id), selected: true }, job.label) : null,
					jobs.map((j) => h('option', { value: String(j.id), selected: String(j.id) === String(d.jobId) }, (j.kind === 'overhead' ? '(overhead) ' : '') + j.label)))),
			(D.pos || []).length ? h('label', { class: 'cl-field' }, h('span', { class: 'cl-label' }, 'For a PO? (material ordered ahead)'),
				h('select', { class: 'cl-input', 'aria-label': 'PO', onchange: (e) => { d.poId = e.target.value; const po = D.pos.find((x) => String(x.id) === e.target.value); if (po) d.jobId = po.jobId; render() } },
					h('option', { value: '' }, 'No'),
					D.pos.filter((x) => !d.jobId || String(x.jobId) === String(d.jobId) || String(x.id) === String(d.poId)).map((x) => h('option', { value: String(x.id), selected: String(x.id) === String(d.poId || '') }, `${x.number} ${x.supplierName || ''}`)))) : null,
			h('div', { class: 'cl-field' }, h('span', { class: 'cl-label' }, 'How was it paid?'),
				// 0.7.3: "Invoiced (we have terms)" only when the job's company has terms with a supplier.
				chips('paidHow', Object.fromEntries(Object.entries(D.paid).filter(([k]) => k !== 'invoice' || termList.length || d.paidHow === 'invoice')
					.map(([k, l]) => [k, k === 'invoice' ? 'Invoiced (we have terms)' : l])))),
			d.paidHow === 'invoice' ? h('div', { class: 'cl-field' }, h('span', { class: 'cl-label' }, 'Which supplier?'),
				termList.length
					? h('div', { class: 'cl-chips' }, termList.map((s) => h('button', { class: 'cl-chip' + (String(d.supplierId) === String(s.id) ? ' on' : ''), onclick: () => { d.supplierId = s.id; d.vendor = s.name; render() } }, s.name + (s.terms ? ' · ' + s.terms : ''))))
					: h('span', { class: 'cl-warn' }, job ? 'This job’s company has no terms with any supplier. Pick another way it was paid.' : 'Pick the job first.'),
				h('span', { class: 'cl-muted' }, 'The supplier bills us. The office adds their invoice when it comes.')) : null,
			d.paidHow === 'card' ? (co && co.cards.length
				? h('div', { class: 'cl-field' }, h('span', { class: 'cl-label' }, 'Which card?'),
					h('div', { class: 'cl-chips' }, co.cards.map((c) => h('button', { class: 'cl-chip' + (d.card === c ? ' on' : ''), onclick: () => { d.card = c; render() } }, c))))
				: input('card', 'Which card? (last 4 digits)', { inputmode: 'numeric', maxlength: 30 })) : null,
			d.paidHow !== 'invoice' ? vendorBox() : null,
			input('amount', d.paidHow === 'invoice' ? 'Amount on the ticket (if it shows one)' : 'Amount', { inputmode: 'decimal', placeholder: '0.00' }),
			input('docDate', 'Date', { type: 'date' }),
			h('label', { class: 'cl-field' }, h('span', { class: 'cl-label' }, 'Note'),
				h('textarea', { class: 'cl-input', rows: 2, oninput: (e) => { d.note = e.target.value } }, d.note || '')),
			!d.id ? h('p', { class: 'cl-muted' }, 'Leave vendor or amount empty if you’re in a hurry; the office can fill them in.') : null,
			R.errors.length ? h('div', { class: 'cl-note warn', role: 'alert' }, R.errors.map((e) => h('div', {}, e))) : null,
			h('button', {
				class: 'cl-save', disabled: R.saving,
				onclick: async () => {
					R.errors = []
					if (!d.jobId) R.errors.push('Pick the job or overhead code.')
					if (d.paidHow === 'invoice' && !termList.some((s) => String(s.id) === String(d.supplierId)) && !(d.id && d.supplierId)) R.errors.push('Pick the supplier we have terms with.')
					if (!d.id && !R.files.length) R.errors.push('Add a photo or scan.')
					if (R.errors.length) { render(); return }
					R.saving = true; R.flash = 'Sending…'; render()
					const uploads = []
					for (const f of R.files) {
						const blob = await prepareFile(f.file)
						const token = await uploadFile(blob)
						if (!token) { R.saving = false; R.errors = ['A photo didn’t send. Check the connection and try again.']; render(); return }
						uploads.push({ token, name: f.name })
					}
					const body = { kind: d.kind || 'receipt', paidHow: d.paidHow, jobId: Number(d.jobId), card: d.card, vendor: d.vendor, amount: d.amount, docDate: d.docDate, note: d.note, poId: d.poId ? Number(d.poId) : null, supplierId: d.supplierId ? Number(d.supplierId) : null }
					const r = d.id ? await api('POST', '/receipt-update', { id: d.id, data: body }) : await api('POST', '/receipts', { data: Object.assign(body, { uploads }) })
					R.saving = false
					if (!r.ok) { R.flash = ''; R.errors = (r.data && (r.data.errors || [r.data.message])) || ['That didn’t work.']; render(); return }
					R.draft = null; R.files = []
					R.flash = (d.id ? 'Saved.' : 'Added.') + (r.data.notes && r.data.notes.length ? ' ' + r.data.notes.join(' ') : '')
					await loadReceipts()
					render()
				},
			}, R.saving ? 'Sending…' : (d.id ? 'Save' : 'Add')),
			h('div', { class: 'cl-chips' },
				h('button', { class: 'cl-chip', onclick: () => { R.draft = null; R.files = []; R.errors = []; render() } }, 'Cancel'),
				d.id ? h('button', { class: 'cl-chip', onclick: async () => {
					if (!confirm('Take this off your list? The photo stays filed with the job.')) return
					const r = await api('POST', '/receipt-remove', { id: d.id })
					if (!r.ok) { R.errors = (r.data && r.data.errors) || ['That didn’t work.']; render(); return }
					R.draft = null; R.flash = 'Removed from the list.'; await loadReceipts(); render()
				} }, 'Remove') : null),
		]
	}

	// --- receiving material against a PO (06; 0.4.7): no prices on the phone -------------
	async function loadReceiving() {
		const r = await api('GET', '/receiving')
		state.rv.data = r.ok ? r.data : { pos: [], error: (r.data && r.data.message) || 'Couldn’t load POs.' }
	}

	function viewReceiving() {
		const V = state.rv
		if (!V.data) return [h('p', { class: 'cl-muted' }, 'Loading…')]
		if (V.data.error) return [h('div', { class: 'cl-note warn' }, V.data.error)]
		const back = h('button', { class: 'cl-chip', onclick: () => { V.open = false; V.po = null; render() } }, '← Receipts')
		if (!V.po) {
			const q = (V.query || '').trim().toLowerCase()
			const list = V.data.pos.filter((p) => !q || [p.number, p.supplierName, p.jobLabel].some((x) => x && x.toLowerCase().includes(q)))
			return [
				back,
				V.flash ? h('div', { class: 'cl-note info', role: 'status' }, V.flash) : null,
				h('input', { class: 'cl-input', placeholder: 'Search PO, supplier or job', value: V.query || '', 'aria-label': 'Search POs', oninput: (e) => { V.query = e.target.value; render() } }),
				list.length === 0 ? h('p', { class: 'cl-muted' }, 'No open POs.') : null,
				h('div', { class: 'cl-list' }, list.map((p) => h('button', { class: 'cl-row', style: 'text-align:left;width:100%', onclick: () => { V.po = p; V.qty = {}; V.files = []; V.note = ''; V.on = V.data.today; V.errors = []; V.flash = ''; render() } },
					h('span', {}, h('div', {}, h('strong', {}, p.number), ' ', p.supplierName || ''),
						h('div', { class: 'cl-muted' }, [p.jobLabel, p.allReceived ? 'all in' : p.lines.filter((l) => Number(l.left) > 0).length + ' line(s) to come'].join(' · ')))))),
			]
		}
		const p = V.po
		const picker = h('input', { type: 'file', accept: 'image/*,application/pdf', multiple: true, style: 'display:none', id: 'cl-rv-file',
			onchange: (e) => { for (const f of e.target.files) V.files.push({ name: f.name, file: f, url: f.type.startsWith('image/') ? URL.createObjectURL(f) : null }); e.target.value = ''; render() } })
		const camera = h('input', { type: 'file', accept: 'image/*', capture: 'environment', style: 'display:none', id: 'cl-rv-cam',
			onchange: (e) => { for (const f of e.target.files) V.files.push({ name: f.name, file: f, url: URL.createObjectURL(f) }); e.target.value = ''; render() } })
		return [
			h('button', { class: 'cl-chip', onclick: () => { V.po = null; render() } }, '← All open POs'),
			h('h3', {}, `PO ${p.number}`),
			h('p', { class: 'cl-muted' }, [p.supplierName, p.jobLabel].filter(Boolean).join(' · ')),
			h('p', { class: 'cl-muted' }, 'Count what came in. Part deliveries are fine.'),
			p.lines.map((l) => h('div', { class: 'cl-field' },
				h('span', { class: 'cl-label' }, l.description),
				h('span', { class: 'cl-muted' }, `Ordered ${l.qty} ${l.unit || ''} · in so far ${l.received}`),
				h('div', { style: 'display:flex;gap:6px;align-items:center' },
					h('input', { class: 'cl-input', inputmode: 'decimal', placeholder: 'How many came in', 'aria-label': 'Received ' + l.description, value: V.qty[l.id] || '', oninput: (e) => { V.qty[l.id] = e.target.value } }),
					Number(l.left) > 0 ? h('button', { class: 'cl-chip', onclick: () => { V.qty[l.id] = l.left; render() } }, 'All ' + l.left) : null))),
			h('div', { class: 'cl-field' }, h('span', { class: 'cl-label' }, 'Packing slip (optional)'), picker, camera,
				h('div', { class: 'cl-chips' },
					h('button', { class: 'cl-chip', onclick: () => document.getElementById('cl-rv-cam').click() }, '📷 Take photo'),
					h('button', { class: 'cl-chip', onclick: () => document.getElementById('cl-rv-file').click() }, 'Choose file')),
				V.files.length ? h('div', { class: 'cl-chips' }, V.files.map((f, i) => h('span', { class: 'cl-chip on' },
					f.url ? h('img', { src: f.url, alt: '', style: 'height:48px;vertical-align:middle;margin-right:6px' }) : null, f.name.length > 24 ? f.name.slice(0, 22) + '…' : f.name, ' ',
					h('button', { class: 'cl-iconbtn', 'aria-label': 'Remove ' + f.name, onclick: () => { V.files.splice(i, 1); render() } }, '×')))) : null),
			h('label', { class: 'cl-field' }, h('span', { class: 'cl-label' }, 'Date received'), h('input', { class: 'cl-input', type: 'date', value: V.on || '', max: V.data.today, oninput: (e) => { V.on = e.target.value } })),
			h('label', { class: 'cl-field' }, h('span', { class: 'cl-label' }, 'Note'), h('textarea', { class: 'cl-input', rows: 2, oninput: (e) => { V.note = e.target.value } }, V.note || '')),
			V.errors.length ? h('div', { class: 'cl-note warn', role: 'alert' }, V.errors.map((e) => h('div', {}, e))) : null,
			h('button', {
				class: 'cl-save', disabled: V.saving,
				onclick: async () => {
					V.errors = []
					const lines = Object.entries(V.qty).filter(([, q]) => String(q).trim() !== '').map(([lineId, qty]) => ({ lineId: Number(lineId), qty }))
					if (!lines.length) { V.errors = ['Enter how many came in on at least one line.']; render(); return }
					V.saving = true; render()
					const uploads = []
					for (const f of V.files) {
						const token = await uploadFile(await prepareFile(f.file))
						if (!token) { V.saving = false; V.errors = ['A photo didn’t send. Check the connection and try again.']; render(); return }
						uploads.push({ token, name: f.name })
					}
					const r = await api('POST', '/po-receive', { data: { poId: p.id, receivedOn: V.on, note: V.note, lines, uploads } })
					V.saving = false
					if (!r.ok) { V.errors = (r.data && (r.data.errors || [r.data.message])) || ['That didn’t work.']; render(); return }
					V.flash = `Received on PO ${p.number}.` + (r.data.notes && r.data.notes.length ? ' ' + r.data.notes.join(' ') : '')
					V.po = null
					await loadReceiving()
					render()
				},
			}, V.saving ? 'Saving…' : 'Save'),
		]
	}

	// --- time off requests (04): posted in the company's time-off chat ---------
	const localToday = () => { const t = new Date(); return new Date(t.getTime() - t.getTimezoneOffset() * 60000).toISOString().slice(0, 10) }

	async function loadTimeOff() {
		const r = await api('GET', '/timeoff')
		state.to.data = r.ok ? r.data : { mine: [], upcoming: [], chatSet: false, error: (r.data && r.data.message) || 'Couldn’t load time off.' }
	}

	// 0.8.1: the hours for a request, entered in one go as PTO or LWOP.
	const entered = (x) => (x.hours ? fmtHrs(x.hours) : x.daysIn + (x.daysIn === 1 ? ' day' : ' days'))
	const canEnterOwn = () => state.me.person.entryMode === 'self' || state.me.person.isForeman
	function hoursDraft(x) {
		const days = []
		for (let d = x.startDate; d <= x.endDate && days.length < 100; d = addDays(d, 1)) days.push(d)
		// Monday to Friday to start with; tap a day to change it
		const work = days.filter((d) => ![0, 6].includes(new Date(d + 'T12:00:00').getDay()))
		return { id: x.id, span: x.span, days, on: work.length ? work : days, kind: '', hours: '', errors: [] }
	}
	function viewTimeOffHours() {
		const T = state.to
		const d = T.hours
		const n = Number(d.hours)
		const pto = ptoYear(d.on[0] || d.days[0])
		const sizes = d.kind === 'unpaid' ? [0, 4, 8, 10] : [4, 8, 10]
		const good = d.hours !== '' && (n > 0 || (d.kind === 'unpaid' && n === 0))
		const daysOn = d.on.length + (d.on.length === 1 ? ' day' : ' days')
		return h('div', { class: 'cl-note info', style: 'margin:10px 0;display:flex;flex-direction:column;gap:10px' },
			h('strong', {}, `Enter the hours for ${d.span}?`),
			h('div', { class: 'cl-chips' }, [['pto', 'PTO'], ['unpaid', 'LWOP (without pay)']].map(([k, l]) =>
				h('button', { class: 'cl-chip' + (d.kind === k ? ' on' : ''), onclick: () => { d.kind = k; if (k === 'unpaid' && d.hours === '') d.hours = '0'; else if (k === 'pto' && Number(d.hours) === 0) d.hours = ''; render() } }, l))),
			d.kind === 'pto' && pto ? h('div', {}, ptoLine(pto)) : null,
			h('div', {}, h('span', { class: 'cl-label' }, 'Hours a day'),
				h('div', { class: 'cl-chips' }, sizes.map((x) => h('button', { class: 'cl-chip' + (d.hours !== '' && n === x ? ' on' : ''), onclick: () => { d.hours = String(x); render() } }, String(x))),
					h('input', { class: 'cl-input', style: 'width:90px', inputmode: 'decimal', 'aria-label': 'Hours a day', placeholder: 'Other', value: sizes.includes(n) ? '' : d.hours, oninput: (e) => { d.hours = e.target.value }, onchange: render }))),
			h('div', {}, h('span', { class: 'cl-label' }, 'Days'),
				h('div', { class: 'cl-chips' }, d.days.map((x) => h('button', {
					class: 'cl-chip' + (d.on.includes(x) ? ' on' : ''), 'aria-pressed': d.on.includes(x) ? 'true' : 'false',
					onclick: () => { d.on = d.on.includes(x) ? d.on.filter((y) => y !== x) : d.on.concat([x]).sort(); render() },
				}, fmtDay(x))))),
			d.errors.length ? h('div', { class: 'cl-warn', role: 'alert' }, d.errors.map((e) => h('div', {}, e))) : null,
			h('button', {
				class: 'cl-save', disabled: T.saving,
				onclick: async () => {
					d.errors = [!d.kind && 'Pick PTO or LWOP.', !good && 'Enter the hours a day.', !d.on.length && 'Pick at least one day.'].filter(Boolean)
					if (d.errors.length) { render(); return }
					T.saving = true; render()
					const r = await api('POST', '/timeoff-hours', { id: d.id, kind: d.kind, hours: n, dates: d.on })
					T.saving = false
					if (!r.ok) { d.errors = (r.data && (r.data.errors || [r.data.message])) || ['That didn’t work.']; render(); return }
					T.flash = `Entered ${n ? fmtHrs(n * d.on.length) : daysOn} of ${d.kind === 'pto' ? 'PTO' : 'LWOP'} for ${d.span}. ${r.data.notes.join(' ')}`
					T.hours = null
					await loadTimeOff(); await loadPto()
					render()
				},
			}, T.saving ? 'Saving…' : d.on.length && good ? `Enter ${n ? fmtHrs(n * d.on.length) : daysOn}` : 'Enter the hours'),
			h('button', { class: 'cl-chip', onclick: () => { T.hours = null; render() } }, 'Not now'))
	}

	function viewTimeOff() {
		const T = state.to
		if (!T.data) return [h('p', { class: 'cl-muted' }, 'Loading…')]
		if (T.data.error) return [h('div', { class: 'cl-note warn' }, T.data.error)]
		const d = T.draft
		if (d) {
			return [
				h('label', { class: 'cl-field' }, h('span', { class: 'cl-label' }, 'First day off'),
					h('input', { class: 'cl-input', type: 'date', value: d.from, min: localToday(), onchange: (e) => { d.from = e.target.value; if (!d.to || d.to < d.from) d.to = d.from; render() } })),
				h('label', { class: 'cl-field' }, h('span', { class: 'cl-label' }, 'Last day off'),
					h('input', { class: 'cl-input', type: 'date', value: d.to, min: d.from || localToday(), onchange: (e) => { d.to = e.target.value } })),
				h('label', { class: 'cl-field' }, h('span', { class: 'cl-label' }, 'Reason'),
					h('textarea', { class: 'cl-input', rows: 2, placeholder: 'e.g. vacation, appointment, family', oninput: (e) => { d.reason = e.target.value } }, d.reason || '')),
				h('p', { class: 'cl-muted' }, 'This goes in the time-off chat, so everyone sees who is off when. The office notes it; no approval needed.'),
				T.errors.length ? h('div', { class: 'cl-note warn', role: 'alert' }, T.errors.map((e) => h('div', {}, e))) : null,
				h('button', {
					class: 'cl-save', disabled: T.saving,
					onclick: async () => {
						T.errors = []
						if (!d.from) T.errors.push('Pick the first day off.')
						if (!(d.reason || '').trim()) T.errors.push('Give a reason.')
						if (T.errors.length) { render(); return }
						T.saving = true; render()
						const r = await api('POST', '/timeoff', { from: d.from, to: d.to || d.from, reason: d.reason })
						T.saving = false
						if (!r.ok) { T.errors = (r.data && (r.data.errors || [r.data.message])) || ['That didn’t work.']; render(); return }
						T.draft = null
						T.hours = canEnterOwn() ? hoursDraft(r.data.request) : null
						T.flash = 'Posted: off ' + r.data.request.span + '.' + (r.data.notes && r.data.notes.length ? ' ' + r.data.notes.join(' ') : '')
						await loadTimeOff()
						render()
					},
				}, T.saving ? 'Sending…' : 'Send request'),
				h('button', { class: 'cl-chip', onclick: () => { T.draft = null; T.errors = []; render() } }, 'Cancel'),
			]
		}
		const today = localToday()
		return [
			T.flash ? h('div', { class: 'cl-note info', role: 'status' }, T.flash) : null,
			T.hours ? viewTimeOffHours() : null,
			...viewPto(),
			!T.data.chatSet ? h('div', { class: 'cl-note warn' }, 'The office hasn’t picked the time-off chat yet, so requests are saved but not posted.') : null,
			h('button', { class: 'cl-save', onclick: () => { T.flash = ''; T.errors = []; T.hours = null; T.draft = { from: today, to: today, reason: '' }; render() } }, '+ Request time off'),
			h('div', { class: 'cl-sec' }, 'Who’s off'),
			T.data.upcoming.length === 0 ? h('p', { class: 'cl-muted' }, 'Nobody has asked for time off coming up.') : null,
			h('div', { class: 'cl-list' }, T.data.upcoming.map((x) => h('div', { class: 'cl-row' },
				h('span', {}, h('strong', {}, x.personName || ''), h('div', { class: 'cl-muted' }, x.span))))),
			h('div', { class: 'cl-sec' }, 'Your requests'),
			T.data.mine.length === 0 ? h('p', { class: 'cl-muted' }, 'None yet.') : null,
			h('div', { class: 'cl-list' }, T.data.mine.map((x) => h('div', { class: 'cl-row' },
				h('span', {},
					h('div', {}, h('strong', {}, x.span), x.status === 'cancelled' ? h('span', { class: 'cl-muted' }, ' · cancelled') : null),
					h('div', { class: 'cl-muted' }, x.reason || ''),
					x.daysIn ? h('div', { class: 'cl-muted' }, `${entered(x)} entered`)
						: x.status !== 'cancelled' && x.endDate >= today && canEnterOwn() && !(T.hours && T.hours.id === x.id) ? h('button', { class: 'cl-chip', style: 'margin-top:6px', onclick: () => { T.flash = ''; T.hours = hoursDraft(x); render(); window.scrollTo({ top: 0 }) } }, 'Enter the hours') : null),
				x.status !== 'cancelled' && x.endDate >= today ? h('button', {
					class: 'cl-chip',
					onclick: async () => {
						if (!confirm(`Cancel time off ${x.span}? The chat gets a note that you’re not off after all.`)) return
						const off = x.daysIn > 0 && confirm(`Also take off the ${entered(x)} entered for it?`)
						const r = await api('POST', '/timeoff-cancel', { id: x.id, removeHours: off })
						if (!r.ok) { T.flash = ((r.data && r.data.errors) || ['That didn’t work.']).join(' '); render(); return }
						const hr = r.data.hours
						T.flash = 'Cancelled.' + (hr && hr.removed ? ` ${fmtHrs(hr.removed)} taken off.` : hr && hr.daysRemoved ? ` ${hr.daysRemoved} day${hr.daysRemoved === 1 ? '' : 's'} taken off.` : '') + (hr && hr.kept ? ` ${fmtHrs(hr.kept)} already approved stay; ask the office to change them.` : hr && hr.daysKept ? ` ${hr.daysKept} day${hr.daysKept === 1 ? '' : 's'} already approved stay; ask the office to change them.` : '')
						if (T.hours && T.hours.id === x.id) T.hours = null
						await loadTimeOff(); await loadPto()
						render()
					},
				}, 'Cancel') : null))),
		]
	}

	function render() {
		const root = document.getElementById('crewledger-app')
		if (!root) return
		const kids = []
		if (state.me && state.me.error) {
			kids.push(h('div', { class: 'cl-note warn', role: 'alert', style: 'margin-top:24px' }, state.me.error))
			if (state.me.canManage) kids.push(h('p', {}, h('a', { class: 'cl-link', href: OC.generateUrl('/apps/crewledger/office') }, 'Open office setup to add people and jobs →')))
		} else if (!state.me) {
			kids.push(h('p', { class: 'cl-muted' }, 'Loading…'))
		} else {
			kids.push(h('div', { class: 'cl-head' },
				h('h2', {}, { week: 'My week', crew: 'Crew sheets', day: 'My time', quotes: 'Quotes', receipts: 'Receipts', timeoff: 'Time off' }[state.tab]),
				h('span', { class: 'cl-muted' }, `${state.me.person.displayName} · ${state.me.company ? state.me.company.name : ''}`,
					state.me.canManage ? [' · ', h('a', { class: 'cl-link', href: OC.generateUrl('/apps/crewledger/office') }, 'Office')] : null)))
			// The timesheet has its own views: crew sheets (foremen), my day, my week.
			const sheetViews = state.me.person.isForeman ? [['crew', 'Crew'], ['day', 'My day'], ['week', 'Week']] : [['day', 'Day'], ['week', 'Week']]
			const onSheet = sheetViews.some(([k]) => k === state.tab)
			const go = async (k) => {
				state.tab = k
				C().draft = null
				if (k === 'crew' && isAhead(state.date)) state.date = state.me.today
				if (k === 'week') await loadWeek()
				else if (k === 'crew') await loadCrew()
				else if (k === 'quotes') await loadQuotes()
				else if (k === 'receipts') { state.rv.open = false; await loadReceipts() }
				else if (k === 'timeoff') { await loadTimeOff(); await loadPto() }
				else await loadDay()
				render()
			}
			if (onSheet) {
				state.lastSheet = state.tab
				kids.push(h('div', { class: 'cl-chips', role: 'tablist', 'aria-label': 'Timesheet views' }, sheetViews.map(([k, l]) =>
					h('button', { class: 'cl-chip' + (state.tab === k ? ' on' : ''), role: 'tab', 'aria-selected': state.tab === k ? 'true' : 'false', onclick: () => go(k) }, l))))
			}
			if (state.tab === 'crew') kids.push(...(C().draft ? viewCrewSheet() : viewCrewList()))
			else if (state.tab === 'quotes') kids.push(...viewQuotes())
			else if (state.tab === 'receipts') kids.push(...viewReceipts())
			else if (state.tab === 'timeoff') kids.push(...viewTimeOff())
			else kids.push(...(state.tab === 'week' ? viewWeek() : viewDay()))
			const tabs = [['sheet', 'Timesheet'], ['receipts', 'Receipts'], ['timeoff', 'Time off']]
				.concat(state.me.person.startQuotes || state.me.person.isForeman ? [['quotes', 'Quotes']] : [])
			kids.push(h('nav', { class: 'cl-tabs', style: `grid-template-columns:repeat(${tabs.length},minmax(0,1fr))`, 'aria-label': 'Sections' },
				tabs.map(([k, l]) => h('button', {
					class: (k === 'sheet' ? onSheet : state.tab === k) ? 'on' : '',
					onclick: () => go(k === 'sheet' ? (state.lastSheet || sheetViews[0][0]) : k),
				}, l))))
			if (state.tab === 'crew' && C().adding) kids.push(viewAddPeople())
			if (state.picker) kids.push(viewPicker())
			if (state.closedPrompt) kids.push(viewClosedPrompt())
		}
		const focusLabel = document.activeElement && document.activeElement.getAttribute('aria-label')
		const focused = ['Search jobs', 'Search quotes', 'Search receipt jobs', 'Search POs'].includes(focusLabel)
		root.replaceChildren(...kids.flat(Infinity).filter((k) => k !== null && k !== undefined && k !== false))
		if (focused) {
			const s = root.querySelector(`[aria-label="${focusLabel}"]`)
			if (s) { s.focus(); s.setSelectionRange(s.value.length, s.value.length) }
		}
	}

	async function start() {
		render()
		const r = await api('GET', '/me')
		if (!r.ok) {
			state.me = { error: (r.data && r.data.message) || 'CrewLedger could not load.', canManage: r.data && r.data.canManage }
			render()
			return
		}
		state.me = r.data
		state.date = r.data.today
		await loadOfficeChanges()
		if (r.data.person.isForeman && r.data.person.entryMode === 'crew') {
			state.tab = 'crew'
			await loadCrew()
		} else {
			await loadDay()
		}
		render()
	}

	document.addEventListener('DOMContentLoaded', start)
})()
