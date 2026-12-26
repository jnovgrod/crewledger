/**
 * SPDX-FileCopyrightText: 2026 Jordan Novgrod
 * SPDX-License-Identifier: AGPL-3.0-or-later
 *
 * Spell check for CrewLedger's free-text boxes (0.8.1), the same on phones and computers. Misspelled
 * words get a red underline (drawn as the box's own background, so nothing moves) and suggestions
 * under the box while it's being typed in. Shop words are shared: "It's a shop word" adds one for
 * everyone. Numbers, part and job numbers (anything with a digit) and short all-capitals words are
 * never marked. Every textarea is checked unless it has data-spell="off"; one-line boxes only with
 * data-spell="on". If the word list can't load, the browser's own spell check stays on.
 */
(function () {
	'use strict'

	const { h, api } = window.CrewLedger
	const SELECT = 'textarea:not([data-spell="off"]), input[data-spell="on"]'

	// General fabrication, machining and field words the dictionary doesn't have.
	const SHOP = `galv galvanize rebar baseplate baseplates kickplate kickplates toeplate toeplates deburr deburred deburring chamfer chamfers chamfered chamfering
		weldment weldments weldout tacked retack regrind countersink countersinks counterbore counterbored counterbores spotface spotfaced drillout tapcon tapcons
		handrails guardrails stairway stringers clevis clevises turnbuckle turnbuckles gussets bollards grating gratings lintel lintels embeds embed joist joists purlin purlins girt girts
		sonotube rigging millwright millwrights ironworker ironworkers connex conex punchlist punchlists sitework jobsite jobsites layout layouts takeoff takeoffs callback callbacks
		changeover changeovers setup setups shimming shimmed torque torqued torquing flatbed forklift forklifts manlift manlifts telehandler skidsteer boomlift scissorlift
		sandblast sandblasted primed topcoat topcoats touchup touchups powdercoat powdercoated anodize anodized anodizing passivate passivated bandsaw bandsaws chopsaw ironworker plasma waterjet waterjets
		lathe lathes endmill endmills mandrel mandrels fixturing toolpath toolpaths programmed reprogrammed unloading offload offloaded offloading hotwork lockout tagout toolbox
		bldg bld matl matls spec specs dwg dwgs qty misc approx mtg appt info ok okay prepped prepping cleanup prefab prefabbed rework reworked reworking flanges sprinkler conveyor conveyors
		stainless aluminum carbon hss smls erw mig tig flux dye penetrant ut mt ndt caulk caulked grout grouted grouting shoring plumb plumbed bevel beveled beveling coped coping`
	const EXTRA = `i'm i'd i'll i've you're you'd you'll you've he's he'd he'll she's she'd she'll it's it'd it'll we're we'd we'll we've they're they'd they'll they've that's that'll there's here's
		who's what's where's when's how's let's isn't aren't wasn't weren't don't doesn't didn't can't couldn't won't wouldn't shan't shouldn't haven't hasn't hadn't mustn't needn't ain't o'clock y'all
		monday tuesday wednesday thursday friday saturday sunday january february march april may june july august september october november december
		american english spanish christmas thanksgiving easter email emails emailed website online app apps text texted wifi`
	// How people often write them, to what's meant: too far off for the letters alone.
	const COMMON = { definately: 'definitely', definatly: 'definitely', wich: 'which', wierd: 'weird', thier: 'their', teh: 'the', untill: 'until', alot: 'a lot', grinded: 'ground', wether: 'whether',
		shure: 'sure', lenth: 'length', ankor: 'anchor', ankors: 'anchors', becuase: 'because', becuz: 'because', cuz: 'because', wensday: 'Wednesday', wendsday: 'Wednesday', febuary: 'February', saterday: 'Saturday', thersday: 'Thursday', tommorow: 'tomorrow', tomarrow: 'tomorrow',
		dosent: 'doesn’t', doesnt: 'doesn’t', didnt: 'didn’t', dont: 'don’t', cant: 'can’t', wont: 'won’t', isnt: 'isn’t', wasnt: 'wasn’t', couldnt: 'couldn’t', wouldnt: 'wouldn’t', havent: 'haven’t', hasnt: 'hasn’t', im: 'I’m', ive: 'I’ve', thats: 'that’s' }

	const CAPS = 'monday tuesday wednesday thursday friday saturday sunday january february august september october november december'.split(' ')
	const S = { dict: null, own: new Set(), loading: null, failed: false, canRemove: false, words: [] }
	const lower = (w) => w.toLowerCase().replace(/’/g, "'")
	const list = (t) => t.split(/\s+/).filter(Boolean)

	function decode(levels) {
		const m = new Map()
		levels.forEach((s, i) => {
			let p = ''
			for (const x of s.split(' ')) { p = p.slice(0, parseInt(x[0], 36)) + x.slice(1); if (!m.has(p)) m.set(p, i) }
		})
		list(EXTRA).forEach((w) => m.set(w, 1))
		list(SHOP).forEach((w) => { if (!m.has(w)) m.set(w, 2) })
		return m
	}

	function load() {
		if (S.loading) return S.loading
		const me = document.querySelector('script[src*="crewledger-spell"]')
		const src = (me && me.src) || OC.filePath('crewledger', 'js', 'crewledger-spell.js')
		S.loading = Promise.all([
			fetch(src.replace('crewledger-spell', 'crewledger-words')).then((r) => { if (!r.ok) throw new Error('words'); return r.text() }),
			api('GET', '/spell'),
		]).then(([t, r]) => {
			const dict = decode(JSON.parse(t.slice(t.lastIndexOf('*/') + 2)))
			use(r.ok ? r.data : null)
			S.dict = dict
			scan()
		}).catch(() => { S.failed = true })
		return S.loading
	}
	function use(d) {
		if (!d) return
		S.words = d.words
		S.canRemove = d.canRemove
		S.own = new Set(d.names.concat(d.words.map((w) => w.word)))
	}

	const known = (w) => S.dict.has(w) || S.own.has(w)
	function right(w) {
		const l = lower(w)
		if (known(l)) return true
		if (l.endsWith("'s") || l.endsWith("s'")) return known(l.slice(0, l.endsWith("'s") ? -2 : -1))
		return false
	}

	/** The misspelled words of a text: [start, end, word]. typingAt: caret of the word still being typed (not judged yet). */
	function check(text, typingAt) {
		const out = []
		const runs = /\S+/g
		let run
		while ((run = runs.exec(text))) {
			const r = run[0]
			// part, job and phone numbers, sizes, addresses, file names
			if (/[\d@_\\#$]/.test(r) || /\p{L}\.\p{L}/u.test(r)) continue
			const words = /\p{L}[\p{L}'’]*/gu
			let m
			while ((m = words.exec(r))) {
				const w = m[0].replace(/['’]+$/, '')
				const a = run.index + m.index
				const b = a + w.length
				if (w.length < 2 || (typingAt !== undefined && b === typingAt)) continue
				if (w === w.toUpperCase() && w.length <= 5) continue // HSS, NTP, CNC
				if (/\p{Ll}\p{Lu}/u.test(w)) continue // McMaster
				if (/^\p{Lu}\p{Ll}/u.test(w)) {
					// a capital in the middle of a sentence is a name
					const before = text.slice(0, a).trimEnd()
					// (except a day or month that's one slip off)
					if (before !== '' && !/[.!?:\n]$/.test(text.slice(0, a).replace(/[ \t]+$/, '')) && !CAPS.some((x) => { const n = distance(lower(w), x, 1); return n === 1 && w.length > 4 })) continue
				}
				if (!right(w)) out.push([a, b, w])
			}
		}
		return out
	}

	/** How a word sounds, roughly: vowels after the first letter dropped, look-alikes joined. */
	function sound(w) {
		const s = w.replace(/'/g, '').replace(/^(kn|gn|pn)/, 'n').replace(/^wr/, 'r').replace(/ph/g, 'f').replace(/([aeiou])gh(?=t|$)/g, '$1').replace(/tion|sion|shun/g, 'xn').replace(/sh|ch|tch/g, 'x')
			.replace(/ck|q/g, 'k').replace(/c(?=[eiy])/g, 's').replace(/c/g, 'k').replace(/z/g, 's').replace(/dg/g, 'j').replace(/x/g, 'x')
		return s.slice(0, 1).replace(/[aeiouy]/, 'a') + s.slice(1).replace(/[aeiouyhw]/g, '').replace(/(.)\1+/g, '$1')
	}

	/** Letters to change, add, drop or swap to get from a to b; more than max gives max + 1. */
	function distance(a, b, max) {
		if (Math.abs(a.length - b.length) > max) return max + 1
		let p2 = []
		let p = Array.from({ length: b.length + 1 }, (_, i) => i)
		for (let i = 1; i <= a.length; i++) {
			const c = [i]
			let best = i
			for (let j = 1; j <= b.length; j++) {
				let v = Math.min(p[j] + 1, c[j - 1] + 1, p[j - 1] + (a[i - 1] === b[j - 1] ? 0 : 1))
				if (i > 1 && j > 1 && a[i - 1] === b[j - 2] && a[i - 2] === b[j - 1]) v = Math.min(v, p2[j - 2] + 1)
				c[j] = v
				if (v < best) best = v
			}
			if (best > max) return max + 1
			p2 = p
			p = c
		}
		return p[b.length]
	}

	function suggest(word, count = 4) {
		const w = lower(word)
		const cap = /^\p{Lu}/u.test(word)
		const shape = (x) => (cap ? x[0].toUpperCase() + x.slice(1) : x).replace(/'/g, '’')
		if (COMMON[w]) return [shape(COMMON[w])]
		const max = w.length <= 4 ? 1 : w.length <= 7 ? 2 : 3
		const snd = sound(w)
		const hits = []
		const look = (x, level) => {
			if (x.length < 2 || Math.abs(x.length - w.length) > max) return
			const d = distance(w, x, max)
			if (d > max) return
			const same = d > 1 || w.length > 3 ? sound(x) === snd : false
			hits.push([d + (same ? -0.9 : 0) + (x[0] === w[0] ? 0 : 0.7) + level * 0.13, x])
		}
		for (const [x, level] of S.dict) look(x, level)
		for (const x of S.own) if (!S.dict.has(x)) look(x, 2)
		// two words run together
		for (let i = 2; i < w.length - 1; i++) {
			const a = w.slice(0, i)
			const b = w.slice(i)
			if (a.length > 2 && b.length > 2 && (S.dict.get(a) ?? 9) <= 2 && (S.dict.get(b) ?? 9) <= 2) hits.push([2.1, a + ' ' + b])
		}
		hits.sort((x, y) => x[0] - y[0])
		return [...new Set(hits.filter((x) => x[0] < (hits[0] ? hits[0][0] + 1.3 : 9)).map((x) => shape(x[1])))].slice(0, count)
	}

	// --- underlines: drawn as the box's background ---------------------------------------------
	let mirror = null
	const COPY = ['fontFamily', 'fontSize', 'fontWeight', 'fontStyle', 'fontVariant', 'fontStretch', 'letterSpacing', 'wordSpacing', 'textTransform', 'textIndent', 'lineHeight', 'tabSize', 'paddingTop', 'paddingRight', 'paddingBottom', 'paddingLeft']
	const iOS = /iP(hone|ad|od)/.test(navigator.userAgent) || (navigator.platform === 'MacIntel' && navigator.maxTouchPoints > 1)
	function paint(el) {
		const bad = el._clBad || []
		if (!bad.length || !el.isConnected || !el.clientWidth) {
			if (el._clPainted) { el.style.backgroundImage = ''; el._clPainted = false }
			return
		}
		if (!mirror) {
			mirror = document.createElement('div')
			mirror.setAttribute('aria-hidden', 'true')
			mirror.style.cssText = 'position:fixed;left:0;top:-10000px;visibility:hidden;pointer-events:none;box-sizing:border-box;border:0;overflow:hidden'
			document.body.append(mirror)
		}
		const area = el.tagName === 'TEXTAREA'
		const cs = getComputedStyle(el)
		for (const k of COPY) mirror.style[k] = cs[k]
		if (iOS && area) { // iOS puts 3 px more inside a textarea
			mirror.style.paddingLeft = parseFloat(cs.paddingLeft) + 3 + 'px'
			mirror.style.paddingRight = parseFloat(cs.paddingRight) + 3 + 'px'
		}
		mirror.style.whiteSpace = area ? 'pre-wrap' : 'pre'
		mirror.style.overflowWrap = area ? 'break-word' : 'normal'
		mirror.style.width = area ? el.clientWidth + 'px' : 'max-content'
		const text = el.value
		const kids = []
		const spans = []
		let at = 0
		for (const [a, b] of bad) {
			kids.push(document.createTextNode(text.slice(at, a)))
			const s = document.createElement('span')
			s.textContent = text.slice(a, b)
			spans.push(s)
			kids.push(s)
			at = b
		}
		kids.push(document.createTextNode(text.slice(at) + '\u200b'))
		mirror.replaceChildren(...kids)
		const box = mirror.getBoundingClientRect()
		// a one-line box centers its line
		const dy = area ? 0 : (el.clientHeight - box.height) / 2
		const size = parseFloat(cs.fontSize)
		let d = ''
		let w = 0
		let hh = 0
		for (const s of spans) {
			for (const r of s.getClientRects()) {
				const x = r.left - box.left
				const y = Math.round((r.top + r.bottom) / 2 - box.top + dy + size * 0.62) + 0.5
				const n = Math.max(1, Math.round(r.width / 4))
				d += `M${x.toFixed(1)} ${y}` + 'q1 -2 2 0t2 0'.repeat(n)
				w = Math.max(w, x + r.width + 6)
				hh = Math.max(hh, y + 4)
			}
		}
		const svg = `<svg xmlns="http://www.w3.org/2000/svg" width="${Math.ceil(w)}" height="${Math.ceil(hh)}"><path d="${d}" fill="none" stroke="#e02d2d" stroke-width="1.5"/></svg>`
		el.style.backgroundImage = `url("data:image/svg+xml,${encodeURIComponent(svg)}")`
		el.style.backgroundRepeat = 'no-repeat'
		el.style.backgroundOrigin = 'padding-box'
		el.style.backgroundSize = 'auto'
		el._clPainted = true
		slide(el)
	}
	const slide = (el) => { if (el._clPainted) el.style.backgroundPosition = `${-el.scrollLeft}px ${-el.scrollTop}px` }

	const ready = (el) => el.matches && el.matches(SELECT) && !el.disabled && !el.readOnly
	function judge(el, typing) {
		if (!S.dict) return
		el.spellcheck = false // ours takes over from the browser's
		el._clBad = check(el.value, typing ? el.selectionStart : undefined)
		paint(el)
	}
	let scanTimer = null
	function scan() {
		clearTimeout(scanTimer)
		scanTimer = setTimeout(() => {
			const all = document.querySelectorAll('#crewledger-app textarea, #crewledger-app input, #crewledger-office textarea, #crewledger-office input')
			let any = false
			for (const el of all) {
				if (!ready(el)) continue
				any = true
				if (!S.dict) { el.spellcheck = true; continue }
				judge(el, el === document.activeElement && el._clTyping)
			}
			if (any && !S.dict && !S.failed) load()
			if (S.dict) popup()
		}, 30)
	}

	// --- suggestions, under the box while it has the cursor ---------------------------------------
	let pop = null
	let popFor = null // [el, word, start]
	function hide() { if (pop) pop.style.display = 'none'; popFor = null }
	function popup() {
		const el = document.activeElement
		if (!S.dict || !el || !ready(el) || !(el._clBad || []).length) { hide(); return }
		const at = el.selectionStart
		const bad = el._clBad.filter(([, , w]) => !(el._clSkip || []).includes(lower(w)))
		const hit = bad.find(([a, b]) => at >= a && at <= b) || bad[0]
		if (!hit) { hide(); return }
		const [a, b, word] = hit
		if (popFor && popFor[0] === el && popFor[1] === word && popFor[2] === a && popFor[3] === bad.length) { place(el); return }
		popFor = [el, word, a, bad.length]
		if (!pop) {
			pop = document.createElement('div')
			pop.className = 'cl-spell'
			pop.setAttribute('role', 'group')
			pop.setAttribute('aria-label', 'Spelling')
			// keep the cursor (and the phone's keyboard) in the box
			pop.addEventListener('pointerdown', (e) => e.preventDefault())
			pop.addEventListener('mousedown', (e) => e.preventDefault())
			document.body.append(pop)
		}
		const put = (text) => {
			el.focus()
			const now = el._clBad.find(([x, , w]) => x === a && w === word)
			if (!now) return
			el.setRangeText(text, a, b, 'end')
			el._clTyping = false
			el.dispatchEvent(new Event('input', { bubbles: true }))
			el._clTyping = false
			judge(el)
			popup()
		}
		const words = suggest(word)
		pop.replaceChildren(
			h('span', { class: 'cl-spell-word' }, word),
			...words.map((w) => h('button', { type: 'button', class: 'fix', onclick: () => put(w) }, w)),
			words.length ? '' : h('span', { class: 'cl-spell-none' }, 'No suggestion'),
			h('button', { type: 'button', onclick: async () => {
				const r = await api('POST', '/spell-word', { word: word.replace(/['’]s$/, '') })
				if (!r.ok) return
				S.own.add(r.data.word)
				S.words = S.words.filter((x) => x.word !== r.data.word).concat([{ word: r.data.word }]).sort((x, y) => x.word.localeCompare(y.word))
				scan()
			} }, 'It’s a shop word'),
			h('button', { type: 'button', onclick: () => { el._clSkip = (el._clSkip || []).concat([lower(word)]); popFor = null; popup() } }, 'Skip'),
			bad.length > 1 ? h('span', { class: 'cl-spell-none' }, `${bad.length - 1} more`) : '')
		pop.style.display = 'flex'
		place(el)
	}
	function place(el) {
		const r = el.getBoundingClientRect()
		const vw = document.documentElement.clientWidth
		pop.style.maxWidth = Math.min(460, vw - 16) + 'px'
		pop.style.left = Math.max(8, Math.min(r.left, vw - pop.offsetWidth - 8)) + window.scrollX + 'px'
		// above the box when there's no room under it (the phone's keyboard counts)
		const vv = window.visualViewport
		const bottom = vv ? vv.offsetTop + vv.height : window.innerHeight
		const above = r.bottom + 4 + pop.offsetHeight > bottom && r.top - pop.offsetHeight - 4 > 50
		pop.style.top = (above ? r.top - pop.offsetHeight - 4 : r.bottom + 4) + window.scrollY + 'px'
	}

	let typeTimer = null
	document.addEventListener('input', (e) => {
		const el = e.target
		if (!ready(el)) return
		el._clTyping = true
		clearTimeout(typeTimer)
		typeTimer = setTimeout(() => { if (el.isConnected) { judge(el, el._clTyping && el === document.activeElement); popup() } }, 180)
	}, true)
	document.addEventListener('focusin', (e) => { if (ready(e.target)) { if (!S.dict && !S.failed) load(); popup() } else if (!pop || !pop.contains(e.target)) hide() })
	document.addEventListener('focusout', (e) => { const el = e.target; if (ready(el)) { el._clTyping = false; judge(el); setTimeout(() => { if (document.activeElement !== el) popup() }, 0) } })
	document.addEventListener('click', (e) => { if (ready(e.target)) { e.target._clTyping = false; judge(e.target); popup() } })
	document.addEventListener('keyup', (e) => { if (/^(Arrow|Home|End)/.test(e.key) && ready(e.target)) popup(); if (e.key === 'Escape') hide() })
	document.addEventListener('scroll', (e) => { if (e.target._clPainted) slide(e.target); if (popFor && popFor[0].isConnected) place(popFor[0]) }, true)
	window.addEventListener('resize', scan)

	document.addEventListener('DOMContentLoaded', () => {
		for (const id of ['crewledger-app', 'crewledger-office']) {
			const root = document.getElementById(id)
			if (root) new MutationObserver(scan).observe(root, { childList: true, subtree: true })
		}
		scan()
	})

	window.CrewLedger.spell = {
		check: (t) => check(t), suggest,
		info: () => load().then(() => S),
		remove: async (word) => { const r = await api('POST', '/office-spell-remove', { word }); const g = await api('GET', '/spell'); if (g.ok) use(g.data); scan(); return r },
	}
})()
