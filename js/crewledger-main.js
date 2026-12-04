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
		job: null, where: 'shop', hours: null, hoursText: '', note: '', tag: null,
		crew: { sheets: [], people: null, draft: null, adding: false, warnings: [], errors: [], tried: false, saving: false },
		pickerFor: 'self',
		tried: false, errors: [], editingId: null, picker: false, query: '', sections: null, closedPrompt: null, saving: false, flash: '',
	}

	const { h, api } = window.CrewLedger

	const addDays = (iso, n) => {
		const d = new Date(iso + 'T12:00:00')
		d.setDate(d.getDate() + n)
		return d.toISOString().slice(0, 10)
	}
	const fmtDay = (iso) => new Date(iso + 'T12:00:00').toLocaleDateString(undefined, { weekday: 'short', month: 'short', day: 'numeric' })
	const sum = (list) => list.reduce((a, e) => a + Number(e.hours), 0)
	const jobLabel = (j) => [j.customer, j.description].filter(Boolean).join(' · ')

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

	async function save() {
		state.tried = true
		state.errors = []
		const hours = state.hours
		if (!state.job || !(hours > 0) || !state.note.trim()) { render(); return }
		state.saving = true
		render()
		const body = { date: state.date, jobId: state.job.id, hours, note: state.note, location: state.where, tag: state.tag }
		const r = state.editingId
			? await api('PUT', '/entries/' + state.editingId, body)
			: await api('POST', '/entries', body)
		state.saving = false
		if (!r.ok) {
			state.errors = (r.data && (r.data.errors || [r.data.message])) || ['Could not save. Check your connection and try again.']
			render()
			return
		}
		Object.assign(state, { job: null, where: 'shop', hours: null, hoursText: '', note: '', tag: null, tried: false, editingId: null, flash: 'Saved' })
		await loadDay()
		await refreshMe()
		render()
		setTimeout(() => { state.flash = ''; render() }, 1800)
	}

	function startEdit(e) {
		Object.assign(state, {
			editingId: e.id, job: e.job, where: e.location, hours: Number(e.hours),
			hoursText: HOURS.includes(Number(e.hours)) ? '' : String(Number(e.hours)),
			note: e.note, tag: e.tag, tried: false, errors: [],
		})
		render()
		window.scrollTo({ top: 0, behavior: 'smooth' })
	}

	function cancelEdit() {
		Object.assign(state, { editingId: null, job: null, where: 'shop', hours: null, hoursText: '', note: '', tag: null, tried: false, errors: [] })
		render()
	}

	async function refreshMe() {
		const r = await api('GET', '/me')
		if (r.ok) state.me = r.data
	}

	async function remove(id) {
		const r = await api('DELETE', '/entries/' + id)
		if (!r.ok) state.errors = [(r.data && r.data.message) || 'Could not remove that entry.']
		if (state.editingId === id) cancelEdit()
		await loadDay()
		await refreshMe()
		render()
	}

	function pick(job) {
		if (job.status === 'closed') {
			state.closedPrompt = job
			state.tag = 'added'
			render()
			return
		}
		choose(job)
	}

	function choose(job) {
		if (state.pickerFor === 'crew') {
			const d = state.crew.draft
			d.job = job
			d.location = job.siteState ? 'site' : 'shop'
			d.tag = job.status === 'closed' ? state.tag : null
			Object.assign(state, { picker: false, query: '', closedPrompt: null, tag: null })
			render()
			return
		}
		const timeoff = job.kind === 'timeoff'
		Object.assign(state, {
			job, picker: false, query: '', closedPrompt: null,
			where: 'shop',
			tag: job.status === 'closed' ? state.tag : null,
		})
		if (timeoff) {
			state.note = job.description || job.number
			if (job.number === 'HOL') { state.hours = 8; state.hoursText = '' }
		}
		render()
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

	function newSheet() {
		const me = state.me.person
		Object.assign(C(), {
			draft: {
				id: null, job: null, location: 'site', note: '', lunch: true, weatherDelay: false, extraNote: '', tag: null, locked: false,
				equipment: [], members: [{ personId: me.id, displayName: me.displayName, hours: '' }],
			},
			warnings: [], errors: [], tried: false,
		})
		render()
		window.scrollTo({ top: 0 })
	}

	function openSheet(sh) {
		Object.assign(C(), {
			draft: {
				id: sh.id, job: sh.job, location: sh.location, note: sh.note || '', lunch: !!sh.lunch, weatherDelay: !!sh.weatherDelay,
				extraNote: sh.extraNote || '', tag: null, locked: sh.locked,
				equipment: sh.equipment.map((e) => ({ ...e, hours: e.hours ?? '' })),
				members: sh.members.map((m) => ({ ...m, hours: String(m.hours) })),
			},
			warnings: [], errors: [], tried: false,
		})
		render()
		window.scrollTo({ top: 0 })
	}

	const crewTotal = (d) => d.members.reduce((a, m) => a + (parseFloat(m.hours) || 0), 0)

	async function saveSheet() {
		const c = C()
		const d = c.draft
		c.tried = true
		c.errors = []
		const members = d.members.filter((m) => parseFloat(m.hours) > 0)
		if (!d.job || !d.note.trim() || members.length === 0) { render(); return }
		c.saving = true
		render()
		const r = await api('POST', '/crew/sheets', {
			sheet: {
				id: d.id, date: state.date, jobId: d.job.id, location: d.location, note: d.note, lunch: d.lunch,
				weatherDelay: d.weatherDelay, extraNote: d.extraNote, tag: d.tag, equipment: d.equipment,
				members: members.map((m) => ({ personId: m.personId, hours: parseFloat(m.hours) })),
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
			sentBack.length ? h('div', { class: 'cl-note warn', style: 'margin-bottom:10px' },
				'The office sent back crew time on ',
				sentBack.map((d, i) => [i ? ', ' : '', h('a', { class: 'cl-link', href: '#', onclick: async (ev) => { ev.preventDefault(); state.date = d; await loadCrew(); render() } }, fmtDay(d))]),
				'.') : null,
			dateBar(loadCrew),
			c.warnings.length ? h('div', { class: 'cl-note warn', role: 'status', style: 'margin-bottom:10px' },
				h('strong', {}, 'Check: '), c.warnings.map((w) => h('div', {}, w))) : null,
			state.flash && h('p', { class: 'cl-muted', style: 'text-align:center' }, state.flash),
			h('div', { class: 'cl-list' }, c.sheets.length === 0
				? h('span', { class: 'cl-muted' }, 'No crew sheets for this day yet.')
				: c.sheets.map((sh) => {
					const back = sh.members.filter((m) => m.status === 'sent_back')
					return h('button', { class: 'cl-row', style: 'width:100%;text-align:left;cursor:pointer', onclick: () => openSheet(sh) },
						h('span', {},
							h('div', {}, h('strong', {}, sh.job ? sh.job.number : '?'), ' ', h('span', { class: 'cl-muted' }, sh.job ? jobLabel(sh.job) : '')),
							h('div', { class: 'cl-muted' }, `${sh.members.length} ${sh.members.length === 1 ? 'person' : 'people'} · ${sh.location === 'site' ? 'site' : 'shop'}${sh.locked ? ' · approved' : ''}`),
							back.length ? h('div', { class: 'cl-review' }, `Sent back: ${back.map((m) => m.displayName).join(', ')} · tap to fix`) : null),
						h('strong', {}, sh.members.reduce((a, m) => a + Number(m.hours), 0).toFixed(1)))
				})),
			state.date <= state.me.today ? h('button', { class: 'cl-save', style: 'margin-top:14px', onclick: newSheet }, '+ New crew sheet') : null,
		]
	}

	function viewCrewSheet() {
		const c = C()
		const d = c.draft
		const ro = d.locked
		const job = d.job
		const total = crewTotal(d)
		const members = d.members
		const missing = (cond) => c.tried && cond
		const toggle = (key, label) => h('button', {
			class: 'cl-chip' + (d[key] ? ' on' : ''), 'aria-pressed': d[key] ? 'true' : 'false', disabled: ro,
			onclick: () => { d[key] = !d[key]; render() },
		}, (d[key] ? '✓ ' : '') + label)
		return [
			h('div', { class: 'cl-datebar' },
				h('button', { class: 'cl-iconbtn', 'aria-label': 'Back to crew sheets', onclick: () => { c.draft = null; render() } }, '‹'),
				h('strong', {}, (d.id ? 'Crew sheet' : 'New crew sheet') + ' · ' + fmtDay(state.date)),
				h('span', { style: 'width:44px' })),
			ro ? h('div', { class: 'cl-note info', style: 'margin-bottom:12px' }, 'This sheet is approved and locked. Ask the office if something needs changing.') : null,
			h('div', { class: 'cl-field' },
				h('span', { class: 'cl-label' }, 'Job'),
				h('button', {
					class: 'cl-jobbtn' + (job ? ' picked' : ''), disabled: ro,
					onclick: () => { state.pickerFor = 'crew'; state.picker = true; state.sections = null; loadPicker(); render() },
				},
				h('span', {}, h('div', { class: 'cl-jobnum' }, job ? job.number : 'Pick a job'), h('div', { class: 'cl-muted' }, job ? jobLabel(job) : '')),
				h('span', { 'aria-hidden': 'true' }, '›')),
				missing(!job) && h('span', { class: 'cl-warn' }, 'Pick a job to save.'),
				job && job.talkToken ? h('a', { class: 'cl-link', href: OC.generateUrl('/call/' + job.talkToken) }, 'Open job chat') : null),
			job && job.siteState && h('div', { class: 'cl-field' },
				h('span', { class: 'cl-label' }, 'Where the crew worked'),
				h('div', { class: 'cl-chips' },
					[['site', `Job site · ${job.sitePlace || ''}, ${job.siteState}`], ['shop', 'Our shop']].map(([k, l]) =>
						h('button', { class: 'cl-chip' + (d.location === k ? ' on' : ''), disabled: ro, onclick: () => { d.location = k; render() } }, l)))),
			h('div', { class: 'cl-field' },
				h('div', { class: 'cl-head', style: 'margin:0' },
					h('span', { class: 'cl-label' }, 'Crew and hours'),
					h('span', { class: 'cl-muted' }, 'Total ', h('strong', { class: 'cl-crew-total' }, total.toFixed(2).replace(/\.?0+$/, '') || '0'), ' h')),
				ro ? null : h('div', { class: 'cl-chips' },
					h('span', { class: 'cl-muted', style: 'align-self:center' }, 'Everyone:'),
					[8, 10].map((n) => h('button', { class: 'cl-chip', onclick: () => { members.forEach((m) => { if (m.status !== 'approved') m.hours = String(n) }); render() } }, n + ' h'))),
				h('div', { class: 'cl-list' }, members.map((m, i) => h('div', { class: 'cl-row' },
					h('span', { style: 'flex:1' },
						h('div', {}, h('strong', {}, m.displayName)),
						m.status === 'sent_back' && m.reviewNote ? h('div', { class: 'cl-review' }, 'Office: ' + m.reviewNote) : null),
					h('input', {
						class: 'cl-input', style: 'width:84px;text-align:right', inputmode: 'decimal', value: m.hours, disabled: ro,
						'aria-label': 'Hours for ' + m.displayName, placeholder: 'hrs',
						oninput: (e) => {
							m.hours = e.target.value
							const t = document.querySelector('.cl-crew-total')
							if (t) t.textContent = crewTotal(d).toFixed(2).replace(/\.?0+$/, '') || '0'
						},
					}),
					ro ? null : h('button', { class: 'cl-iconbtn', 'aria-label': 'Take ' + m.displayName + ' off this sheet', onclick: () => { members.splice(i, 1); render() } }, '✕')))),
				missing(!members.some((m) => parseFloat(m.hours) > 0)) && h('span', { class: 'cl-warn' }, 'Give at least one person hours.'),
				ro ? null : h('button', { class: 'cl-chip', style: 'width:100%', onclick: () => { c.adding = true; render() } }, '+ Add people')),
			h('label', { class: 'cl-field' },
				h('span', { class: 'cl-label' }, 'Work done'),
				h('input', {
					class: 'cl-input' + (missing(!d.note.trim()) ? ' err' : ''), value: d.note, disabled: ro,
					placeholder: 'e.g. set columns, bolt up line 4', oninput: (e) => { d.note = e.target.value },
				}),
				missing(!d.note.trim()) && h('span', { class: 'cl-warn' }, 'Say what the crew worked on to save.')),
			h('div', { class: 'cl-field' },
				h('span', { class: 'cl-label' }, 'The day'),
				h('div', { class: 'cl-chips' }, toggle('lunch', 'Lunch taken'), toggle('weatherDelay', 'Weather delay'))),
			h('div', { class: 'cl-field' },
				h('span', { class: 'cl-label' }, 'Equipment'),
				d.equipment.map((eq, i) => h('div', { class: 'cl-eq' },
					h('input', { class: 'cl-input', value: eq.name, disabled: ro, placeholder: 'e.g. Genie S-60, welder', 'aria-label': 'Equipment name', oninput: (e) => { eq.name = e.target.value } }),
					h('div', { class: 'cl-chips' },
						[['owned', 'Ours'], ['rental', 'Rental']].map(([k, l]) => h('button', { class: 'cl-chip' + (eq.kind === k ? ' on' : ''), disabled: ro, onclick: () => { eq.kind = k; render() } }, l)),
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
		const on = new Set(c.draft.members.map((m) => m.personId))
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
								const ms = c.draft.members
								if (e.target.checked) {
									const hrs = ms.find((m) => m.hours) ? ms.find((m) => m.hours).hours : ''
									ms.push({ personId: p.id, displayName: p.displayName, hours: hrs })
								} else {
									const i = ms.findIndex((m) => m.personId === p.id)
									if (i >= 0 && ms[i].status !== 'approved') ms.splice(i, 1)
								}
							},
						}))),
				]),
				h('button', { class: 'cl-save', style: 'margin-top:16px', onclick: () => { c.adding = false; render() } }, 'Done')))
	}

	function dateBar(reload) {
		return h('div', { class: 'cl-datebar' },
			h('button', { class: 'cl-iconbtn', 'aria-label': 'Previous day', onclick: async () => { state.date = addDays(state.date, -1); state.editingId = null; await reload(); render() } }, '‹'),
			h('strong', {}, fmtDay(state.date) + (state.date === state.me.today ? ' · today' : '')),
			h('button', {
				class: 'cl-iconbtn', 'aria-label': 'Next day', disabled: state.date >= state.me.today,
				onclick: async () => { state.date = addDays(state.date, 1); state.editingId = null; await reload(); render() },
			}, '›'))
	}

	// --- views ---------------------------------------------------------------
	function viewDay() {
		const job = state.job
		const noteMissing = state.tried && !state.note.trim()
		const hoursMissing = state.tried && !(state.hours > 0)
		const jobMissing = state.tried && !job
		const total = sum(state.entries)
		const sentBack = (state.me.sentBack || []).filter((d) => d !== state.date)
		const canEnter = state.me.person.entryMode === 'self' || state.me.person.isForeman
		return [
			sentBack.length ? h('div', { class: 'cl-note warn', style: 'margin-bottom:10px' },
				'The office sent back time to fix on ',
				sentBack.map((d, i) => [i ? ', ' : '', h('a', { class: 'cl-link', href: '#', onclick: async (ev) => { ev.preventDefault(); state.date = d; cancelEdit(); await loadDay(); render() } }, fmtDay(d))]),
				'.') : null,
			dateBar(loadDay),
			...(canEnter ? [
			h('div', { class: 'cl-field' },
				h('span', { class: 'cl-label' }, 'Job'),
				h('button', { class: 'cl-jobbtn' + (job ? ' picked' : ''), onclick: () => { state.pickerFor = 'self'; state.picker = true; state.sections = null; loadPicker(); render() } },
					h('span', {},
						h('div', { class: 'cl-jobnum' }, job ? job.number : 'Pick a job'),
						h('div', { class: 'cl-muted' }, job ? jobLabel(job) : 'Active jobs, quotes, shop and office')),
					h('span', { 'aria-hidden': 'true' }, '›')),
				jobMissing && h('span', { class: 'cl-warn' }, 'Pick a job to save.'),
				job && job.talkToken ? h('a', { class: 'cl-link', href: OC.generateUrl('/call/' + job.talkToken) }, 'Open job chat') : null,
				job && job.status === 'closed' && h('div', { class: 'cl-note warn' }, `Closed job: your hours wait until the office reopens ${job.number}.`),
				job && job.kind === 'quote' && h('div', { class: 'cl-note info' }, 'Quoting time. It counts as quoting overhead unless this quote is won, then moves to the job.')),
			job && job.siteState && h('div', { class: 'cl-field' },
				h('span', { class: 'cl-label' }, 'Where'),
				h('div', { class: 'cl-chips' },
					[['shop', 'Our shop' + (state.me.company && state.me.company.shopState ? ` · ${state.me.company.shopPlace}, ${state.me.company.shopState}` : '')],
						['site', `Job site · ${job.sitePlace || ''}, ${job.siteState}`]].map(([k, l]) =>
						h('button', { class: 'cl-chip' + (state.where === k ? ' on' : ''), onclick: () => { state.where = k; render() } }, l)))),
			h('div', { class: 'cl-field' },
				h('span', { class: 'cl-label' }, 'Hours'),
				h('div', { class: 'cl-chips' }, HOURS.map((n) =>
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
				h('span', { class: 'cl-label' }, 'Work done'),
				h('input', {
					class: 'cl-input' + (noteMissing ? ' err' : ''), value: state.note, placeholder: 'e.g. fit and weld ladder rails',
					oninput: (e) => { state.note = e.target.value },
				}),
				noteMissing && h('span', { class: 'cl-warn' }, 'Say what you worked on to save.')),
			state.errors.length > 0 && h('div', { class: 'cl-note err', role: 'alert' }, state.errors.join(' ')),
			h('button', { class: 'cl-save', disabled: state.saving, onclick: save }, state.saving ? 'Saving…' : (state.editingId ? 'Save changes' : 'Save entry')),
			state.editingId ? h('button', { class: 'cl-chip', style: 'width:100%;margin-top:8px', onclick: cancelEdit }, 'Cancel changes') : null,
			state.flash && h('p', { class: 'cl-muted', style: 'text-align:center' }, state.flash),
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
						h('div', {}, h('strong', {}, e.job ? e.job.number : '?'), ' ', h('span', { class: 'cl-muted' }, e.note)),
						h('div', { class: 'cl-status ' + e.status }, statusText(e)),
						e.crewDayId ? h('div', { class: 'cl-muted' }, 'From a foreman’s crew sheet') : null,
						e.status === 'sent_back' && e.reviewNote && !e.crewDayId ? h('div', { class: 'cl-review' }, 'Office: ' + e.reviewNote + ' · tap to fix') : null),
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
		return [
			h('div', { class: 'cl-datebar' },
				h('button', { class: 'cl-iconbtn', 'aria-label': 'Previous week', onclick: async () => { state.date = addDays(state.date, -7); await loadWeek(); render() } }, '‹'),
				h('strong', {}, `${fmtDay(start)} – ${fmtDay(addDays(start, 6))}`),
				h('button', {
					class: 'cl-iconbtn', 'aria-label': 'Next week', disabled: addDays(start, 7) > state.me.today,
					onclick: async () => { state.date = addDays(state.date, 7); await loadWeek(); render() },
				}, '›')),
			h('div', { class: 'cl-week-total' }, h('span', { class: 'cl-muted' }, 'Week total'), h('strong', {}, sum(state.week).toFixed(1) + ' h')),
			h('div', { class: 'cl-list' }, days.map((d) => {
				const list = state.week.filter((e) => e.workDate === d)
				const future = d > state.me.today
				return h('button', {
					class: 'cl-row', style: 'width:100%;text-align:left;cursor:pointer', disabled: future,
					onclick: async () => { state.date = d; state.tab = 'day'; await loadDay(); render() },
				},
				h('span', {}, h('div', {}, h('strong', {}, fmtDay(d))), h('div', { class: 'cl-muted' }, future ? '' : (list.length ? [...new Set(list.map((e) => e.job ? e.job.number : '?'))].join(' · ') : 'No time'))),
				h('strong', {}, future ? '' : (list.length ? sum(list).toFixed(1) : '—')))
			})),
		]
	}

	function viewPicker() {
		const s = state.sections
		const row = (j) => h('button', { class: 'cl-pick', onclick: () => pick(j) },
			h('span', {}, h('div', { class: 'cl-jobnum' }, j.number), h('div', { class: 'cl-muted' }, jobLabel(j))),
			h('span', { class: 'cl-muted' }, j.status === 'closed' ? 'Closed' : (j.kind === 'quote' ? 'Quote' : '')))
		const sec = (title, list, cls) => list && list.length ? [h('div', { class: 'cl-sec' + (cls ? ' ' + cls : '') }, title), ...list.map(row)] : []
		let timer = null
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
						h('button', { class: 'cl-pick', onclick: () => pick(j) }, h('div', { class: 'cl-jobnum' }, j.number), h('div', { class: 'cl-muted' }, j.description || '')))) : null,
					sec('My recent', s.recent),
					sec('Active jobs', s.active),
					sec('Other overhead', s.overhead),
					sec('Quotes · quoting overhead unless won', s.quotes),
					sec('Closed jobs', s.closed, 'closed'),
					state.query && !['active', 'quotes', 'closed'].some((k) => s[k] && s[k].length)
						? h('p', { class: 'cl-muted' }, 'No jobs match that search.') : null,
					!state.query && h('p', { class: 'cl-muted', style: 'margin-top:16px' }, 'Looking for an old job? Search for it to see closed jobs.'),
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
				h('h2', {}, { week: 'My week', crew: 'Crew sheets', day: 'My time' }[state.tab]),
				h('span', { class: 'cl-muted' }, `${state.me.person.displayName} · ${state.me.company ? state.me.company.name : ''}`,
					state.me.canManage ? [' · ', h('a', { class: 'cl-link', href: OC.generateUrl('/apps/crewledger/office') }, 'Office')] : null)))
			if (state.tab === 'crew') kids.push(...(C().draft ? viewCrewSheet() : viewCrewList()))
			else kids.push(...(state.tab === 'week' ? viewWeek() : viewDay()))
			const tabs = state.me.person.isForeman ? [['crew', 'Crew'], ['day', 'My day'], ['week', 'Week']] : [['day', 'Day'], ['week', 'Week']]
			kids.push(h('nav', { class: 'cl-tabs', style: `grid-template-columns:repeat(${tabs.length},minmax(0,1fr))`, 'aria-label': 'Time sections' },
				tabs.map(([k, l]) => h('button', {
					class: state.tab === k ? 'on' : '',
					onclick: async () => {
						state.tab = k
						C().draft = null
						if (k === 'week') await loadWeek()
						else if (k === 'crew') await loadCrew()
						else await loadDay()
						render()
					},
				}, l))))
			if (state.tab === 'crew' && C().adding) kids.push(viewAddPeople())
			if (state.picker) kids.push(viewPicker())
			if (state.closedPrompt) kids.push(viewClosedPrompt())
		}
		const focused = document.activeElement && document.activeElement.getAttribute('aria-label') === 'Search jobs'
		root.replaceChildren(...kids.flat(Infinity).filter((k) => k !== null && k !== undefined && k !== false))
		if (focused) {
			const s = root.querySelector('[aria-label="Search jobs"]')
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
