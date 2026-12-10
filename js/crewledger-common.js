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

	window.CrewLedger = { h, api, prepareFile, uploadFile }
})()
