/**
 * SPDX-FileCopyrightText: 2026 Jordan Novgrod
 * SPDX-License-Identifier: AGPL-3.0-or-later
 *
 * Shared helpers: a tiny element builder and the OCS API call.
 */
(function () {
	'use strict'

	const API = OC.linkToOCS('apps/crewledger/api/v1', 2)

	function h(tag, attrs, ...kids) {
		const el = document.createElement(tag)
		for (const [k, v] of Object.entries(attrs || {})) {
			if (v === false || v === null || v === undefined) continue
			if (k === 'class') el.className = v
			else if (k === 'value') el.value = v
			else if (k === 'checked') el.checked = !!v
			else if (k.startsWith('on')) el.addEventListener(k.slice(2), v)
			else el.setAttribute(k, v === true ? '' : v)
		}
		for (const kid of kids.flat(Infinity)) {
			if (kid === null || kid === undefined || kid === false) continue
			el.append(kid instanceof Node ? kid : document.createTextNode(String(kid)))
		}
		return el
	}

	async function api(method, path, body) {
		const res = await fetch(API + path, {
			method,
			headers: { 'OCS-APIRequest': 'true', Accept: 'application/json', 'Content-Type': 'application/json', requesttoken: OC.requestToken },
			body: body ? JSON.stringify(body) : undefined,
		})
		const json = await res.json().catch(() => null)
		const data = json && json.ocs ? json.ocs.data : null
		return { ok: res.ok, status: res.status, data }
	}

	/**
	 * Get a photo or scan ready to send: pictures the browser can draw are shrunk to at most 2200 px
	 * (a phone photo goes from ~4 MB to ~0.5 MB); PDFs and other pictures go as they are.
	 */
	async function prepareFile(file) {
		if (!/^image\/(jpeg|png|webp)$/.test(file.type)) return file
		try {
			const bmp = await createImageBitmap(file)
			const scale = Math.min(1, 2200 / Math.max(bmp.width, bmp.height))
			const c = document.createElement('canvas')
			c.width = Math.round(bmp.width * scale)
			c.height = Math.round(bmp.height * scale)
			c.getContext('2d').drawImage(bmp, 0, 0, c.width, c.height)
			const blob = await new Promise((resolve) => c.toBlob(resolve, 'image/jpeg', 0.85))
			return blob && blob.size < file.size ? blob : file
		} catch (e) {
			return file
		}
	}

	/** Send a file in pieces of up to 768 KB; resolves to the upload's token, or null. */
	async function uploadFile(blob, onProgress) {
		const token = Array.from(crypto.getRandomValues(new Uint8Array(12)), (b) => b.toString(16).padStart(2, '0')).join('')
		const size = 786432
		const pieces = Math.max(1, Math.ceil(blob.size / size))
		for (let i = 0; i < pieces; i++) {
			const buf = new Uint8Array(await blob.slice(i * size, (i + 1) * size).arrayBuffer())
			let bin = ''
			for (let j = 0; j < buf.length; j += 8192) bin += String.fromCharCode.apply(null, buf.subarray(j, j + 8192))
			const r = await api('POST', '/receipt-part', { token, index: i, data: btoa(bin) })
			if (!r.ok) return null
			if (onProgress) onProgress((i + 1) / pieces)
		}
		return token
	}

	// US states for job sites and shops (0.7.2), nearby ones first; the same list as lib/Service/UsStates.php.
	const STATES = [['VA', 'Virginia'], ['MD', 'Maryland'], ['WV', 'West Virginia'], ['PA', 'Pennsylvania'], ['DC', 'District of Columbia'], ['AL', 'Alabama'], ['AK', 'Alaska'], ['AZ', 'Arizona'], ['AR', 'Arkansas'], ['CA', 'California'], ['CO', 'Colorado'], ['CT', 'Connecticut'], ['DE', 'Delaware'], ['FL', 'Florida'], ['GA', 'Georgia'], ['HI', 'Hawaii'], ['ID', 'Idaho'], ['IL', 'Illinois'], ['IN', 'Indiana'], ['IA', 'Iowa'], ['KS', 'Kansas'], ['KY', 'Kentucky'], ['LA', 'Louisiana'], ['ME', 'Maine'], ['MA', 'Massachusetts'], ['MI', 'Michigan'], ['MN', 'Minnesota'], ['MS', 'Mississippi'], ['MO', 'Missouri'], ['MT', 'Montana'], ['NE', 'Nebraska'], ['NV', 'Nevada'], ['NH', 'New Hampshire'], ['NJ', 'New Jersey'], ['NM', 'New Mexico'], ['NY', 'New York'], ['NC', 'North Carolina'], ['ND', 'North Dakota'], ['OH', 'Ohio'], ['OK', 'Oklahoma'], ['OR', 'Oregon'], ['RI', 'Rhode Island'], ['SC', 'South Carolina'], ['SD', 'South Dakota'], ['TN', 'Tennessee'], ['TX', 'Texas'], ['UT', 'Utah'], ['VT', 'Vermont'], ['WA', 'Washington'], ['WI', 'Wisconsin'], ['WY', 'Wyoming']]
	// Options for a state picker; a saved value that isn't a state stays visible so it can be corrected.
	const stateOptions = (current, blank) => {
		const cur = String(current || '').toUpperCase()
		const list = [['', blank || 'Pick a state…']]
		if (cur && !STATES.some(([c]) => c === cur)) list.push([cur, cur + ' (not a US state: pick one)'])
		return list.concat(STATES.map(([c, n]) => [c, c + ' · ' + n]))
	}
	// 0.8.1: the code for time off without pay stays UNP; people see LWOP.
	const shownCode = (n) => (String(n || '').toUpperCase() === 'UNP' ? 'LWOP' : n)
	/**
	 * What a job or code is, in words, so two of them can be told apart in any list (0.8.4): "Customer ·
	 * description" (the part number without one), overhead with its company ("AB Shop"), time off as
	 * described. The same as lib/Service/JobName.php.
	 */
	const jobWhat = (j, code) => {
		if (!j) return ''
		const d = String(j.description || '').trim()
		const c = String(code || j.companyCode || '').trim()
		if (j.kind === 'overhead') return !c || (d + ' ').toLowerCase().startsWith(c.toLowerCase() + ' ') ? d : (c + ' ' + d).trim()
		if (j.kind === 'timeoff') return d
		return [String(j.customer || '').trim(), d || String(j.partNumber || '').trim()].filter(Boolean).join(' · ')
	}
	/** Time off without pay: may go in with 0 hours and no note (0.8.4). */
	const isLwop = (j) => !!j && j.kind === 'timeoff' && String(j.number || '').toUpperCase() === 'UNP'
	/**
	 * Names from a list that fit what's typed (0.8.11): those that start with it first, then those with a
	 * word that does, by the name or another name it's known by.
	 */
	const nameHits = (list, typed, max = 6) => {
		const clean = (s) => String(s || '').toLowerCase().replace(/[^\p{L}\p{N}]+/gu, ' ').trim()
		const q = clean(typed)
		if (!q) return []
		const rank = (x) => Math.min(...[x.name].concat(x.also || []).map(clean).map((n) => (n.startsWith(q) ? 0 : (' ' + n).includes(' ' + q) ? 1 : 9)))
		return list.map((x) => [rank(x), x]).filter(([r]) => r < 9).sort((a, b) => a[0] - b[0] || a[1].name.localeCompare(b[1].name)).slice(0, max).map(([, x]) => x)
	}
	window.CrewLedger = { nameHits, isLwop, jobWhat, h, api, prepareFile, uploadFile, STATES, stateOptions, shownCode }
})()
