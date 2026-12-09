#!/usr/bin/env python3
# SPDX-FileCopyrightText: 2026 Jordan Novgrod
# SPDX-License-Identifier: AGPL-3.0-or-later
"""
teams2talk: move Microsoft Teams channels into Nextcloud Talk.

Runs on your own computer with the Python that comes with macOS (no installs).
It works in three steps, and you can stop and pick up again at any point:

  1. export   Signs in to Microsoft 365 and saves every channel you can see:
              posts, replies, pasted pictures, attached files and the channel's Files tab.
              Writes teams-export/ and a plan file, mapping.csv.
  2. (you)    Open mapping.csv in Numbers or Excel and say what each channel becomes:
                job      the CrewLedger job's chat (give company and job number)
                room     a Talk chat (e.g. LT General, EPI Receipts); rows with the
                         same room_name share one chat, each as its own thread
                archive  no chat; history and files saved to a folder only
              nc_folder (optional): the Nextcloud folder for a room's or an
              archive's files, e.g. a team folder or the quote's own folder.
              Each channel's files go in a subfolder named after the channel.
                skip     leave it behind
  3. import   Signs in to Nextcloud with an app password and builds it all:
              chats, a "Teams history" thread in each, the files, and an
              HTML copy of the history next to the files.

  python3 teams2talk.py export
  python3 teams2talk.py import --server https://cloud.example.com --user jordan --dry-run
  python3 teams2talk.py import --server https://cloud.example.com --user jordan

Nothing in Teams is changed or deleted. Running a step again skips what's already done.
"""

import argparse
import base64
import csv
import datetime as dt
import getpass
import html
import json
import os
import re
import sys
import time
import urllib.error
import urllib.parse
import urllib.request
from html.parser import HTMLParser

# Microsoft's own "Graph Command Line Tools" app, so no app registration is needed.
CLIENT_ID = os.environ.get('T2T_CLIENT_ID', '14d82eec-204b-4c2f-b7e8-296a70dab67e')
LOGIN = os.environ.get('T2T_LOGIN_URL', 'https://login.microsoftonline.com/organizations/oauth2/v2.0')
GRAPH = os.environ.get('T2T_GRAPH_URL', 'https://graph.microsoft.com/v1.0')
SCOPES = ('Team.ReadBasic.All Channel.ReadBasic.All ChannelMessage.Read.All '
          'Files.Read.All Sites.Read.All User.Read offline_access')
EXPORT = 'teams-export'
MAPPING = 'mapping.csv'
STATE = 'import-state.json'
TOKEN_FILE = '.teams-token.json'
TZ_NAME = os.environ.get('T2T_TZ', 'America/New_York')
COLUMNS = ['team', 'channel', 'messages', 'files', 'first_post', 'last_post', 'action', 'company',
           'job_number', 'room_name', 'folder', 'nc_folder']


def say(*a):
    print(*a, flush=True)


def safe_name(s, limit=80):
    s = re.sub(r'[\\/:*?"<>|\x00-\x1f]+', ' ', s or '').strip(' .')
    s = re.sub(r'\s+', ' ', s)
    return (s or 'untitled')[:limit]


def local_time(iso):
    if not iso:
        return ''
    try:
        t = dt.datetime.fromisoformat(iso.replace('Z', '+00:00'))
        try:
            from zoneinfo import ZoneInfo
            t = t.astimezone(ZoneInfo(TZ_NAME))
        except Exception:
            pass
        return t.strftime('%b %-d, %Y %-I:%M %p')
    except ValueError:
        return iso


# --------------------------------------------------------------------------- HTTP

class HttpError(Exception):
    def __init__(self, status, body, url):
        super().__init__(f'HTTP {status} for {url}: {body[:300]}')
        self.status = status
        self.body = body


def http(method, url, headers=None, data=None, retries=5, raw=False):
    """One request with retries for throttling (429) and brief server errors."""
    for attempt in range(retries):
        req = urllib.request.Request(url, data=data, method=method, headers=headers or {})
        try:
            with urllib.request.urlopen(req, timeout=120) as r:
                body = r.read()
                return (body, dict(r.headers)) if raw else body
        except urllib.error.HTTPError as e:
            body = e.read().decode('utf-8', 'replace')
            if e.code in (429, 502, 503, 504) and attempt < retries - 1:
                wait = int(e.headers.get('Retry-After') or 2 ** attempt * 2)
                say(f'    (server busy, waiting {wait}s)')
                time.sleep(min(wait, 120))
                continue
            raise HttpError(e.code, body, url) from None
        except urllib.error.URLError as e:
            if attempt < retries - 1:
                time.sleep(2 ** attempt * 2)
                continue
            raise HttpError(0, str(e.reason), url) from None


# --------------------------------------------------------------------------- Microsoft sign-in

def form(d):
    return urllib.parse.urlencode(d).encode()


def ms_token():
    """Device-code sign-in; the refresh token is kept so long exports don't expire."""
    if os.path.exists(TOKEN_FILE):
        with open(TOKEN_FILE) as f:
            tok = json.load(f)
        if tok.get('expires_at', 0) > time.time() + 120:
            return tok['access_token']
        if tok.get('refresh_token'):
            try:
                new = json.loads(http('POST', LOGIN + '/token', {'Content-Type': 'application/x-www-form-urlencoded'},
                                      form({'client_id': CLIENT_ID, 'grant_type': 'refresh_token',
                                            'refresh_token': tok['refresh_token'], 'scope': SCOPES})))
                return save_token(new)
            except HttpError:
                pass
    code = json.loads(http('POST', LOGIN + '/devicecode', {'Content-Type': 'application/x-www-form-urlencoded'},
                           form({'client_id': CLIENT_ID, 'scope': SCOPES})))
    say('\n' + code.get('message', f"Go to {code['verification_uri']} and enter {code['user_code']}"))
    say('Sign in with your Microsoft 365 admin account. If asked, tick "Consent on behalf of your organization".\n')
    interval = int(code.get('interval', 5))
    deadline = time.time() + int(code.get('expires_in', 900))
    while time.time() < deadline:
        time.sleep(interval)
        try:
            tok = json.loads(http('POST', LOGIN + '/token', {'Content-Type': 'application/x-www-form-urlencoded'},
                                  form({'client_id': CLIENT_ID, 'device_code': code['device_code'],
                                        'grant_type': 'urn:ietf:params:oauth:grant-type:device_code'}), retries=1))
            say('Signed in to Microsoft.')
            return save_token(tok)
        except HttpError as e:
            err = ''
            try:
                err = json.loads(e.body).get('error', '')
            except ValueError:
                pass
            if err == 'authorization_pending':
                continue
            if err == 'slow_down':
                interval += 5
                continue
            sys.exit(f'Microsoft sign-in failed: {err or e}')
    sys.exit('Microsoft sign-in timed out. Run export again.')


def save_token(tok):
    tok['expires_at'] = time.time() + int(tok.get('expires_in', 3600))
    with open(TOKEN_FILE, 'w') as f:
        json.dump(tok, f)
    os.chmod(TOKEN_FILE, 0o600)
    return tok['access_token']


class Graph:
    def __init__(self):
        self.token = ms_token()

    def _h(self):
        return {'Authorization': 'Bearer ' + self.token, 'Accept': 'application/json'}

    def get(self, path_or_url, raw=False):
        url = path_or_url if path_or_url.startswith('http') else GRAPH + path_or_url
        try:
            return http('GET', url, self._h(), raw=raw) if raw else json.loads(http('GET', url, self._h()))
        except HttpError as e:
            if e.status == 401:
                self.token = ms_token()
                return http('GET', url, self._h(), raw=raw) if raw else json.loads(http('GET', url, self._h()))
            raise

    def pages(self, path):
        url = path
        while url:
            data = self.get(url)
            yield from data.get('value', [])
            url = data.get('@odata.nextLink')

    def download(self, url, dest):
        if os.path.exists(dest) and os.path.getsize(dest) > 0:
            return True
        os.makedirs(os.path.dirname(dest), exist_ok=True)
        body, _ = self.get(url, raw=True)
        with open(dest + '.part', 'wb') as f:
            f.write(body)
        os.replace(dest + '.part', dest)
        return True


# --------------------------------------------------------------------------- export

IMG_RE = re.compile(r'<img[^>]+src="([^"]+/hostedContents/[^"]+/\$value)"', re.I)


def guess(team, channel):
    """First guess at what a channel becomes. You fix it in mapping.csv."""
    company = 'EPI' if re.search(r'erector|\bepi\b', team, re.I) else 'LT'
    name = channel.strip()
    m = re.search(r'\b(\d{2}-\d{3}|SP\d{2}-\d{3}|\d{4})\b', name)
    low = name.lower()
    if low in ('general',):
        return 'room', company, '', f'{company} General'
    if any(k in low for k in ('timecard', 'time card', 'timesheet')):
        return 'archive', company, '', ''
    if any(k in low for k in ('receipt', 'time off', 'vacation', 'safety', 'shop', 'office')):
        return 'room', company, '', f'{company} {name}'
    if m and not re.fullmatch(r'20\d\d', m.group(1)):
        return 'job', company, m.group(1), ''
    return 'room', company, '', f'{company} {name}'


def export(args):
    g = Graph()
    rows = load_mapping()
    known = {(r['team'], r['channel']) for r in rows}
    teams = list(g.pages('/me/joinedTeams'))
    if args.team:
        teams = [t for t in teams if t['displayName'] in args.team]
    say(f'Found {len(teams)} team(s).')
    for t in teams:
        tname = t['displayName']
        for c in g.pages(f"/teams/{t['id']}/channels"):
            cname = c['displayName']
            folder = os.path.join(EXPORT, safe_name(tname), safe_name(cname))
            say(f'\n{tname} › {cname}')
            os.makedirs(folder, exist_ok=True)
            with open(os.path.join(folder, 'channel.json'), 'w') as f:
                json.dump({'team': t, 'channel': c}, f, indent=1)
            msgs = export_messages(g, t['id'], c['id'], folder)
            nfiles = export_files(g, t['id'], c['id'], folder)
            posts = [m for m in msgs if m.get('messageType') == 'message' and not m.get('deletedDateTime')]
            dates = sorted(m['createdDateTime'] for m in posts if m.get('createdDateTime'))
            say(f'  {len(posts)} posts, {nfiles} files')
            if (tname, cname) not in known:
                action, company, job, room = guess(tname, cname)
                rows.append({'team': tname, 'channel': cname, 'messages': len(posts), 'files': nfiles,
                             'first_post': dates[0][:10] if dates else '', 'last_post': dates[-1][:10] if dates else '',
                             'action': action, 'company': company, 'job_number': job, 'room_name': room,
                             'folder': folder})
            else:
                for r in rows:
                    if (r['team'], r['channel']) == (tname, cname):
                        r.update({'messages': len(posts), 'files': nfiles, 'folder': folder})
            save_mapping(rows)  # after every channel, so a stopped export keeps its plan
    say(f'\nDone. Open {MAPPING}, check the action/company/job_number/room_name columns, then run import.')


def export_messages(g, team_id, chan_id, folder):
    out = []
    path = f'/teams/{team_id}/channels/{chan_id}/messages?$top=50'
    for m in g.pages(path):
        m['replies'] = []
        try:
            m['replies'] = list(g.pages(f"/teams/{team_id}/channels/{chan_id}/messages/{m['id']}/replies?$top=50"))
        except HttpError as e:
            say(f'  ! replies for one post: {e}')
        for item in [m] + m['replies']:
            save_media(g, item, folder)
        out.append(m)
    out.sort(key=lambda x: x.get('createdDateTime') or '')
    for m in out:
        m['replies'].sort(key=lambda x: x.get('createdDateTime') or '')
    with open(os.path.join(folder, 'messages.json'), 'w') as f:
        json.dump(out, f, indent=1)
    return [x for m in out for x in [m] + m['replies']]


def save_media(g, m, folder):
    """Pasted pictures and attached files, saved next to the messages."""
    body = (m.get('body') or {}).get('content') or ''
    m['_images'] = []
    for i, url in enumerate(IMG_RE.findall(body)):
        url = html.unescape(url)
        name = f"{m['id']}-{i + 1}.png"
        try:
            g.download(url, os.path.join(folder, 'images', name))
            m['_images'].append('images/' + name)
        except HttpError as e:
            say(f'  ! picture: {e}')
    m['_files'] = []
    for a in m.get('attachments') or []:
        if a.get('contentType') != 'reference' or not a.get('contentUrl'):
            continue
        name = safe_name(a.get('name') or 'attachment', 120)
        enc = base64.urlsafe_b64encode(a['contentUrl'].encode()).decode().rstrip('=')
        dest = os.path.join(folder, 'attachments', name)
        try:
            g.download(f'/shares/u!{enc}/driveItem/content', dest)
            m['_files'].append('attachments/' + name)
        except HttpError as e:
            say(f"  ! attachment {name}: {e.status}")


def export_files(g, team_id, chan_id, folder):
    try:
        root = g.get(f'/teams/{team_id}/channels/{chan_id}/filesFolder')
    except HttpError as e:
        say(f'  ! files tab: {e.status}')
        return 0
    drive = root.get('parentReference', {}).get('driveId')
    count = 0

    def walk(item_id, rel, depth=0):
        nonlocal count
        if depth > 25:
            say(f'  ! folders nested too deep at {rel}; skipped below this')
            return
        for it in g.pages(f'/drives/{drive}/items/{item_id}/children'):
            name = safe_name(it['name'], 120)
            if 'folder' in it:
                walk(it['id'], os.path.join(rel, name), depth + 1)
            elif 'file' in it:
                try:
                    g.download(f"/drives/{drive}/items/{it['id']}/content", os.path.join(folder, 'files', rel, name))
                    count += 1
                except HttpError as e:
                    say(f'  ! file {name}: {e.status}')

    if drive:
        walk(root['id'], '')
    return count


# --------------------------------------------------------------------------- mapping file

def load_mapping():
    if not os.path.exists(MAPPING):
        return []
    with open(MAPPING, newline='', encoding='utf-8-sig') as f:
        return [dict(r) for r in csv.DictReader(f)]


def save_mapping(rows):
    with open(MAPPING, 'w', newline='', encoding='utf-8') as f:
        w = csv.DictWriter(f, fieldnames=COLUMNS, extrasaction='ignore')
        w.writeheader()
        w.writerows(rows)


# --------------------------------------------------------------------------- Teams HTML to text

class _Text(HTMLParser):
    def __init__(self):
        super().__init__()
        self.out = []
        self.href = None

    def handle_starttag(self, tag, attrs):
        a = dict(attrs)
        if tag in ('br',):
            self.out.append('\n')
        elif tag in ('p', 'div') and self.out and not self.out[-1].endswith('\n'):
            self.out.append('\n')
        elif tag == 'li':
            self.out.append('\n• ')
        elif tag == 'a':
            self.href = a.get('href')
        # Teams @mentions keep just the name: an "@" would ping people again in Talk.

    def handle_endtag(self, tag):
        if tag == 'a' and self.href:
            self.out.append(f' ({self.href})')
            self.href = None
        elif tag in ('p', 'div'):
            self.out.append('\n')

    def handle_data(self, data):
        self.out.append(data)


def to_text(m):
    body = m.get('body') or {}
    content = body.get('content') or ''
    if body.get('contentType') == 'html':
        p = _Text()
        p.feed(content)
        content = ''.join(p.out)
    content = html.unescape(content)
    content = re.sub(r'\n{3,}', '\n\n', content).strip()
    subject = (m.get('subject') or '').strip()
    return (f'**{subject}**\n' if subject else '') + content


def author(m):
    frm = m.get('from') or {}
    for k in ('user', 'application', 'device'):
        if frm.get(k):
            return frm[k].get('displayName') or k
    return 'Someone'


# --------------------------------------------------------------------------- Nextcloud

class Cloud:
    def __init__(self, server, user, password, dry):
        self.base = server.rstrip('/')
        self.user = user
        self.dry = dry
        tok = base64.b64encode(f'{user}:{password}'.encode()).decode()
        self.h = {'Authorization': 'Basic ' + tok, 'OCS-APIRequest': 'true', 'Accept': 'application/json'}

    def ocs(self, method, path, data=None, ok=(200, 201)):
        body = json.dumps(data).encode() if data is not None else None
        h = dict(self.h, **({'Content-Type': 'application/json'} if body else {}))
        try:
            r = json.loads(http(method, self.base + '/ocs/v2.php' + path, h, body))
            return r['ocs']['data']
        except HttpError as e:
            try:
                d = json.loads(e.body)['ocs']['data']
            except (ValueError, KeyError, TypeError):
                d = None
            raise HttpError(e.status, json.dumps(d) if d else e.body, path) from None

    def dav(self, rel):
        parts = [urllib.parse.quote(p) for p in rel.strip('/').split('/') if p]
        return f"{self.base}/remote.php/dav/files/{urllib.parse.quote(self.user)}/" + '/'.join(parts)

    def mkdirs(self, rel):
        path = ''
        for part in rel.strip('/').split('/'):
            path += '/' + part
            try:
                http('MKCOL', self.dav(path), self.h, retries=2)
            except HttpError as e:
                if e.status not in (405,):  # 405 = already there
                    raise

    def exists(self, rel):
        try:
            http('PROPFIND', self.dav(rel), dict(self.h, Depth='0'), retries=2)
            return True
        except HttpError as e:
            if e.status == 404:
                return False
            raise

    def upload(self, local, rel):
        if self.exists(rel):
            return
        with open(local, 'rb') as f:
            http('PUT', self.dav(rel), self.h, f.read())

    def file_id(self, rel):
        body = b'<?xml version="1.0"?><d:propfind xmlns:d="DAV:" xmlns:oc="http://owncloud.org/ns"><d:prop><oc:fileid/></d:prop></d:propfind>'
        r = http('PROPFIND', self.dav(rel), dict(self.h, Depth='0', **{'Content-Type': 'application/xml'}), body).decode()
        m = re.search(r'<oc:fileid>(\d+)</oc:fileid>', r)
        return m.group(1) if m else None

    def link(self, rel):
        fid = self.file_id(rel)
        return f'{self.base}/f/{fid}' if fid else None


# --------------------------------------------------------------------------- import

def load_state():
    if os.path.exists(STATE):
        with open(STATE) as f:
            return json.load(f)
    return {}


def save_state(st):
    with open(STATE + '.tmp', 'w') as f:
        json.dump(st, f, indent=1)
    os.replace(STATE + '.tmp', STATE)


def import_(args):
    rows = [r for r in load_mapping() if (r.get('action') or '').strip().lower() in ('job', 'room', 'archive')]
    if not rows:
        sys.exit(f'Nothing to import: no rows in {MAPPING} with action job, room or archive.')
    password = os.environ.get('T2T_NC_PASSWORD') or getpass.getpass(f'Nextcloud app password for {args.user}: ')
    nc = Cloud(args.server, args.user, password, args.dry_run)
    try:
        nc.ocs('GET', '/cloud/user')
    except HttpError as e:
        sys.exit(f'Could not sign in to Nextcloud ({e.status}). Check the server address, user and app password.')
    try:
        jobs = {(j['companyId'], j['number'].upper()) for j in nc.ocs('GET', '/apps/crewledger/api/v1/office/setup')['jobs']}
        codes = {c['code']: c['id'] for c in nc.ocs('GET', '/apps/crewledger/api/v1/office/setup')['companies']}
    except HttpError as e:
        sys.exit(f'CrewLedger said no ({e.status}). Use an approver account, and make sure CrewLedger is installed.')
    missing = [r for r in rows if r['action'].strip().lower() == 'job'
               and (codes.get((r.get('company') or '').strip().upper()), (r.get('job_number') or '').strip().upper()) not in jobs]
    for r in missing:
        say(f"! {r['team']} › {r['channel']}: job {r.get('company')} {r.get('job_number')} isn't in CrewLedger; it will be skipped. "
            'Add the job in CrewLedger (it can be closed), or change the row to room or archive.')
    groups = {}
    if not args.dry_run:
        try:
            groups = nc.ocs('POST', '/apps/crewledger/api/v1/office-crew-groups') or {}
        except HttpError as e:
            say(f'! could not set up crew groups ({e.status}); non-job chats will need people added by hand')
    args.groups = groups
    st = load_state()
    args.rooms = st.setdefault('_rooms', {})
    for r in rows:
        if r in missing:
            continue
        key = f"{r['team']} › {r['channel']}"
        say(f"\n{key}  →  {r['action']}")
        try:
            import_row(nc, r, st.setdefault(key, {}), args, lambda: save_state(st))
        except HttpError as e:
            say(f'  ! stopped this channel: {e}')
        finally:
            if not args.dry_run:
                save_state(st)
    say('\nDone.' + (' (dry run: nothing was changed)' if args.dry_run else ''))


def import_row(nc, r, st, args, checkpoint):
    action = r['action'].strip().lower()
    company = (r.get('company') or 'LT').strip().upper()
    folder = r['folder']
    with open(os.path.join(folder, 'messages.json')) as f:
        msgs = json.load(f)

    # 1. Where it goes: a chat and a folder in Nextcloud.
    token = st.get('token')
    target = st.get('target')
    if not target:
        if action == 'job':
            num = (r.get('job_number') or '').strip()
            if not num:
                say('  ! job_number is empty; skipping')
                return
            if args.dry_run:
                say(f'  would link to CrewLedger job {company} {num}, files in its crew folder under Teams/{safe_name(r["channel"])}')
                return dry_summary(r, msgs)
            try:
                job = nc.ocs('POST', '/apps/crewledger/api/v1/office-job-chat-by-number', {'company': company, 'number': num})
            except HttpError as e:
                if e.status == 404:
                    say(f'  ! job {company} {num} is not in CrewLedger. Add it there, or change this row to "room".')
                    return
                raise
            # Into the folder shared with the chat, so everyone in it can open the old files.
            token = job['talkToken']
            # A closed job's chat is read-only; it's opened just while the history goes in.
            st['locked'] = job.get('status') != 'open'
            crew = (job.get('crewFolder') or '').strip('/')
            if not crew:
                crew = f"{args.archive_folder.strip('/')}/{company} {num}"
                say(f'  ! job {company} {num} has no crew folder; files go to {crew}')
            target = f"{crew}/Teams/{safe_name(r['channel'])}"
        else:
            name = (r.get('room_name') or '').strip() or f"{company} {r['channel']}"
            given = (r.get('nc_folder') or '').strip().strip('/')
            base = given or f"{(args.archive_folder if action == 'archive' else args.rooms_folder).strip('/')}/{safe_name(name)}"
            target = f"{base}/{safe_name(r['channel'])}"
            shared = action == 'room' and name in args.rooms
            if args.dry_run:
                if action == 'room':
                    args.rooms[name] = 'dry-run'
                what = (('join chat ' if shared else 'make chat ') + repr(name) + ' and ') if action == 'room' else ''
                say(f'  would {what}save files to {target}')
                return dry_summary(r, msgs)
            nc.mkdirs(target)
            if action == 'room':
                if shared:
                    token = args.rooms[name]
                else:
                    room = nc.ocs('POST', '/apps/spreed/api/v4/room', {'roomType': 2, 'roomName': name[:250]})
                    token = room['token']
                    args.rooms[name] = token
                    checkpoint()
                    group = args.group.replace('{company}', company.lower()) if args.group else args.groups.get(company, f'crewledger-{company.lower()}')
                    try:
                        nc.ocs('POST', f'/apps/spreed/api/v4/room/{token}/participants', {'newParticipant': group, 'source': 'groups'})
                    except HttpError as e:
                        say(f'  ! could not add group {group} ({e.status}); add people in Talk')
                    try:
                        nc.ocs('POST', '/apps/files_sharing/api/v1/shares', {'shareType': 10, 'shareWith': token, 'path': '/' + base})
                    except HttpError as e:
                        say(f'  ! could not share {base} into the chat ({e.status}); share it by hand')
        st.update({'token': token, 'target': target})
        say(f'  chat: {nc.base}/call/{token}' if token else f'  folder: {target}')

    if args.dry_run:
        return

    # 2. Files: the channel's Files tab, attachments and pictures.
    if not st.get('files_done'):
        n = 0
        for sub in ('files', 'attachments', 'images'):
            src = os.path.join(folder, sub)
            for dirpath, _, names in os.walk(src):
                for name in names:
                    if name.endswith('.part'):
                        continue
                    local = os.path.join(dirpath, name)
                    rel = os.path.relpath(local, folder).replace(os.sep, '/')
                    # The channel's Files tab goes under "Teams files/" as it was laid out there.
                    dest = f"{target}/Teams files/{os.path.relpath(local, src).replace(os.sep, '/')}" if sub == 'files' else f'{target}/{rel}'
                    nc.mkdirs(dest.rsplit('/', 1)[0])
                    nc.upload(local, dest)
                    n += 1
        st['files_done'] = True
        say(f'  uploaded {n} files')

    # 3. A readable copy of the whole history, saved with the files.
    if not st.get('html_done'):
        page = history_html(r, msgs)
        tmp = os.path.join(folder, 'Teams history.html')
        with open(tmp, 'w', encoding='utf-8') as f:
            f.write(page)
        nc.mkdirs(target)
        nc.upload(tmp, f'{target}/Teams history.html')
        st['html_done'] = True
        say('  saved Teams history.html')

    if not token or (st.get('note_done') and (args.no_replay or st.get('replay_done'))):
        return
    if st.get('locked'):
        read_only(nc, token, 0)
    try:
        # 4. The history inside the chat, as one thread so the main chat stays clean.
        if not args.no_replay and not st.get('replay_done'):
            replay(nc, token, r, msgs, target, st, checkpoint)
            st['replay_done'] = True
        if not st.get('note_done'):
            link = nc.link(f'{target}/Teams history.html')
            nc.ocs('POST', f'/apps/spreed/api/v1/chat/{token}', {
                'message': f"This chat used to be the Teams channel “{r['channel']}”. The old posts are in the "
                           f"“Teams history” thread, and everything is also saved here: {link or target}",
                'silent': True})
            st['note_done'] = True
    finally:
        if st.get('locked'):
            read_only(nc, token, 1)


def read_only(nc, token, state):
    """Lock (1) or open (0) a chat. Needs the importer to moderate it, as the one who made it does."""
    try:
        nc.ocs('PUT', f'/apps/spreed/api/v4/room/{token}/read-only', {'state': state})
    except HttpError as e:
        say(f"  ! could not {'lock' if state else 'open'} the closed job's chat ({e.status})")


def real_posts(msgs):
    return [(x, i > 0) for m in msgs for i, x in enumerate([m] + (m.get('replies') or []))
            if x.get('messageType') == 'message' and not x.get('deletedDateTime')]


def dry_summary(r, msgs):
    say(f"  {len(real_posts(msgs))} posts, {r.get('files') or 0} files in the Files tab")


def replay(nc, token, r, msgs, target, st, checkpoint):
    items = real_posts(msgs)
    if not items:
        return
    done = st.get('replayed', 0)
    if done >= len(items):
        return
    thread = st.get('thread')
    links = st.setdefault('links', {})
    if thread is None:
        first, last = items[0][0].get('createdDateTime', ''), items[-1][0].get('createdDateTime', '')
        res = nc.ocs('POST', f'/apps/spreed/api/v1/chat/{token}', {
            'message': f"Teams history: “{r['channel']}”, {len(items)} posts from {local_time(first)} to {local_time(last)}. "
                       'Posted by the import on behalf of the people named.',
            'threadTitle': 'Teams history', 'silent': True})
        thread = res.get('threadId') or res['id']
        st['thread'] = thread
        checkpoint()
    if done:
        say(f'  resuming history at post {done + 1}')
    for idx in range(done, len(items)):
        x, is_reply = items[idx]
        text = to_text(x)
        extras = []
        for rel in (x.get('_images') or []) + (x.get('_files') or []):
            if rel not in links:
                links[rel] = nc.link(f'{target}/{rel}') or rel
            extras.append(f"📎 {rel.split('/', 1)[-1]}: {links[rel]}")
        head = f"{'↳ ' if is_reply else ''}**{author(x)}** · {local_time(x.get('createdDateTime'))}"
        msg = '\n'.join([head, text] + extras).strip()
        for part in [msg[i:i + 30000] for i in range(0, len(msg), 30000)] or [head]:
            nc.ocs('POST', f'/apps/spreed/api/v1/chat/{token}', {'message': part, 'threadId': thread, 'silent': True})
        st['replayed'] = idx + 1
        if (idx + 1) % 25 == 0:
            checkpoint()
            say(f'  {idx + 1}/{len(items)} posts')
    say(f'  history thread: {len(items)} posts')


def history_html(r, msgs):
    out = [f"<!doctype html><meta charset='utf-8'><title>{html.escape(r['channel'])} – Teams history</title>",
           "<style>body{font:15px/1.45 -apple-system,Segoe UI,Arial,sans-serif;max-width:820px;margin:24px auto;padding:0 14px;color:#222}"
           ".m{border-bottom:1px solid #ddd;padding:10px 0}.r{margin-left:28px;border-left:3px solid #ccc;padding-left:10px}"
           ".who{font-weight:600}.when{color:#777;font-size:13px;margin-left:6px}img{max-width:100%}pre{white-space:pre-wrap;font:inherit;margin:4px 0}</style>",
           f"<h1>{html.escape(r['team'])} › {html.escape(r['channel'])}</h1><p>Copied from Microsoft Teams.</p>"]
    for m in msgs:
        for i, x in enumerate([m] + (m.get('replies') or [])):
            if x.get('messageType') != 'message' or x.get('deletedDateTime'):
                continue
            body = html.escape(to_text(x))
            files = ''.join(
                f"<div><img src='{html.escape(p)}'></div>" if p.startswith('images/') else f"<div>📎 <a href='{html.escape(p)}'>{html.escape(p.split('/', 1)[-1])}</a></div>"
                for p in (x.get('_images') or []) + (x.get('_files') or []))
            out.append(f"<div class='m{' r' if i else ''}'><span class='who'>{html.escape(author(x))}</span>"
                       f"<span class='when'>{html.escape(local_time(x.get('createdDateTime')))}</span><pre>{body}</pre>{files}</div>")
    return '\n'.join(out)


# --------------------------------------------------------------------------- main

def main():
    p = argparse.ArgumentParser(description='Move Microsoft Teams channels into Nextcloud Talk.',
                                formatter_class=argparse.RawDescriptionHelpFormatter, epilog=__doc__)
    sub = p.add_subparsers(dest='cmd', required=True)
    e = sub.add_parser('export', help='save Teams channels to this computer')
    e.add_argument('--team', action='append', help='only this team (repeat for more)')
    i = sub.add_parser('import', help='build the chats and folders in Nextcloud')
    i.add_argument('--server', required=True, help='e.g. https://nextcloud.example.com')
    i.add_argument('--user', required=True, help='your Nextcloud user name')
    i.add_argument('--dry-run', action='store_true', help='show what would happen; change nothing')
    i.add_argument('--no-replay', action='store_true', help="don't post old messages into the chat (files and HTML copy only)")
    i.add_argument('--rooms-folder', default='Teams rooms', help='where folders for non-job chats go')
    i.add_argument('--archive-folder', default='Teams archive', help='where archive-only channels go')
    i.add_argument('--group', default='', help="Nextcloud group added to non-job chats (default: the company's CrewLedger crew group)")
    a = p.parse_args()
    if a.cmd == 'export':
        export(a)
    else:
        import_(a)


if __name__ == '__main__':
    main()
