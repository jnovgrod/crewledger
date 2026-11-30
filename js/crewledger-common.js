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

	window.CrewLedger = { h, api }
})()
