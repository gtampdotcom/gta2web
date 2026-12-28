// The site's own message board (board.php), for when the site runs PHP: the public games list and
// setting up connections between players (WebRTC signalling) go through it instead of public
// trackers or brokers. Browsers poll it; nothing stays on it for more than a minute.

import { createTopicStrategy, selfId } from './vendor/trystero/core/index.mjs?v=edbd303034';

const URL_ = 'board.php';
const POLL_MS = 1000;
// How often a page in a room says it is there. trystero's default with a board like this is once a
// minute after the first two seconds, so when that first exchange with the host fails (it sometimes
// does), nothing tries again for a minute. Every few seconds, a failed attempt is retried at once.
const ANNOUNCE_MS = 4000;

/**
 * What this page has heard on the board in its rooms: when another player was last heard from
 * (0: nobody yet), for the lobby to tell "looking for the room" from "found it, connecting".
 */
export const boardActivity = { lastOther: 0 };

let available = null;

/** Whether this site has a working board.php (a static host sends the PHP file as text, or nothing). */
export function boardAvailable() {
  available ||= fetch(`${URL_}?since=-1`, { cache: 'no-store' })
    .then((res) => (res.ok ? res.json() : null))
    .then((data) => !!data && Number.isInteger(data.last))
    .catch(() => false);
  return available;
}

async function post(body) {
  const res = await fetch(URL_, { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify(body) });
  if (!res.ok) throw new Error(`board: error ${res.status}`);
}

/**
 * Tells the board every 30 s that this page is open, and whether a game runs in it, for the lobby's
 * "online" count. A random number kept in this browser stands for the visitor, so several tabs
 * count once; nothing else is sent.
 */
export const presence = {
  playing: false,
  id: '', // (also what the chatroom's anonymous names go by)
  async start() {
    if (!await boardAvailable()) return;
    const KEY = 'gta2-port-visitor';
    let id = Array.from(crypto.getRandomValues(new Uint8Array(8)), (b) => b.toString(16).padStart(2, '0')).join('');
    try {
      const saved = localStorage.getItem(KEY);
      if (/^[a-z0-9]{8,32}$/.test(saved || '')) id = saved;
      else localStorage.setItem(KEY, id);
    } catch { /* storage unavailable: this visit only */ }
    this.id = id;
    this.beat = () => post({ here: id, playing: this.playing }).catch(() => {});
    this.beat();
    setInterval(() => this.beat(), 30000);
  },
  beat() {},
  /** A game runs in this page from now on. */
  play() { this.playing = true; this.beat(); },
};

/** Polls the board for messages on the topics someone here listens to. */
class BoardClient {
  constructor() {
    this.handlers = new Map(); // topic -> Set of (topic, text) => void
    this.since = null;
    this.timer = 0;
    this.started = null;
  }

  /** Starts after the messages already on the board: only new ones are delivered. */
  start() {
    this.started ||= fetch(`${URL_}?since=-1`, { cache: 'no-store' }).then((res) => res.json()).then((data) => {
      this.since = data.last;
    });
    return this.started;
  }

  subscribe(topic, handler) {
    if (!this.handlers.has(topic)) this.handlers.set(topic, new Set());
    this.handlers.get(topic).add(handler);
    this.schedule();
    return () => {
      const set = this.handlers.get(topic);
      if (!set) return;
      set.delete(handler);
      if (!set.size) this.handlers.delete(topic);
    };
  }

  publish(topic, text) {
    return post({ t: topic, m: text }).catch((err) => console.warn(err.message));
  }

  schedule() {
    if (!this.timer) this.timer = setTimeout(() => this.poll(), POLL_MS);
  }

  async poll() {
    this.timer = 0;
    if (!this.handlers.size) return;
    try {
      await this.start();
      const topics = [...this.handlers.keys()].map(encodeURIComponent).join(',');
      const res = await fetch(`${URL_}?t=${topics}&since=${this.since}`, { cache: 'no-store' });
      const data = await res.json();
      this.since = Math.max(this.since, data.last);
      for (const m of data.msgs || []) {
        if (fromOther(m.m)) boardActivity.lastOther = Date.now();
        for (const handler of [...(this.handlers.get(m.t) || [])]) handler(m.t, m.m);
      }
    } catch { /* the next poll tries again */ }
    this.schedule();
  }
}

const client = new BoardClient();

/** Whether a board message (trystero's JSON, with the sender's peerId) is from another page. */
function fromOther(text) {
  try {
    const { peerId } = JSON.parse(text);
    return typeof peerId === 'string' && peerId !== selfId;
  } catch {
    return false;
  }
}

/** trystero's joinRoom, finding players through this board (the same rooms as the other strategies). */
export const joinRoom = createTopicStrategy({
  steadyAnnounceIntervalMs: ANNOUNCE_MS,
  init: () => client.start().then(() => client),
  subscribeTopic: (c, topic, onMessage) => c.subscribe(topic, onMessage),
  publishTopic: (c, topic, msg) => void c.publish(topic, typeof msg === 'string' ? msg : JSON.stringify(msg)),
});
export { selfId };

/**
 * The public games list on this board: each public room is a kept message on rooms/<code>, which
 * the host refreshes every 10 s; the board drops it 30 s after the last refresh. Same interface as
 * MqttDirectory (web/net.js).
 */
export class BoardDirectory {
  constructor(cleanRoom) {
    this.cleanRoom = cleanRoom;
    this.rooms = new Map();
    this.mine = null;
    this.sent = '';
    this.onChange = () => {};
    this.online = null;   // {online, playing}: visitors with a page open, and in a game
    this.chat = [];       // the chatroom: {id, at (ms), name, text}, oldest first (member: a forum member)
    this.chatLast = 0;
    this.chatChanges = 0; // counts up as the chat changes
    this.onLobby = () => {}; // the count or the chat changed
    this.timer = setInterval(() => this.refresh(), 3000);
    this.republish = 0;
    this.refresh();
    window.addEventListener('pagehide', () => this.leave());
  }

  async refresh() {
    let data;
    try {
      data = await (await fetch(`${URL_}?kept=rooms/&chat=${this.chatLast}`, { cache: 'no-store' })).json();
    } catch { return; }
    const rooms = new Map();
    for (const { t, m, cc } of data.kept || []) {
      let room;
      try { room = this.cleanRoom(JSON.parse(m)); } catch { continue; }
      const code = t.slice('rooms/'.length);
      if (room && room.code === code && !(this.mine && this.mine.code === code)) rooms.set(code, { ...room, country: /^[A-Z]{2}$/.test(cc) ? cc : '' });
    }
    const before = JSON.stringify([...this.rooms]);
    this.rooms = rooms;
    if (JSON.stringify([...rooms]) !== before) this.onChange();
    this.takeLobby(data);
  }

  takeLobby({ online, playing, chat, chatLast, gone }) {
    if (!Number.isInteger(online) || !Array.isArray(chat)) return; // (an older board.php)
    let changed = !this.online || this.online.online !== online || this.online.playing !== playing;
    this.online = { online, playing };
    if (chatLast < this.chatLast) { this.chat = []; this.chatLast = 0; this.chatChanges++; changed = true; } // (the board started over: all of it next time)
    else {
      for (const c of chat) {
        if (c.id <= this.chatLast) continue; // (two answers under way at once)
        this.chat.push({ id: c.id, at: c.at * 1000, name: String(c.name), member: c.member === true, text: String(c.text) });
        this.chatLast = c.id;
        this.chatChanges++;
        changed = true;
      }
      const left = Array.isArray(gone) ? this.chat.filter((c) => !gone.includes(c.id)) : this.chat;
      if (left.length !== this.chat.length) { this.chatChanges++; changed = true; } // (an admin deleted some)
      this.chat = left.slice(-100);
    }
    if (changed) this.onLobby();
  }

  /** The name this visitor chats under, which the site picks: {name, member, login (page to log in on)}, or null. */
  async whoami() {
    try {
      const res = await fetch(URL_, { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify({ whoami: presence.id }) });
      const me = res.ok ? await res.json() : null;
      return me && typeof me.name === 'string' ? me : null;
    } catch { return null; }
  }

  /** Says something in the chatroom; an error message, or '' when it was sent. */
  async say(text) {
    try {
      const res = await fetch(URL_, { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify({ say: text, visitor: presence.id }) });
      if (!res.ok) return ((await res.json().catch(() => null)) || {}).error || 'The message could not be sent.';
    } catch { return 'The message could not be sent.'; }
    await this.refresh();
    return '';
  }

  publish() {
    if (this.mine) post({ t: `rooms/${this.mine.code}`, m: JSON.stringify(this.mine), keep: true }).catch(() => {});
  }

  /** Lists this page's room (or takes it off the list with null). */
  announce(room) {
    const text = JSON.stringify(room);
    if (text === this.sent) return;
    const was = this.mine;
    this.mine = room;
    this.sent = text;
    if (was && (!room || room.code !== was.code)) post({ t: `rooms/${was.code}`, m: '', keep: true }).catch(() => {});
    this.publish();
    clearInterval(this.republish);
    if (room) this.republish = setInterval(() => this.publish(), 10000);
  }

  list() { return [...this.rooms.values()].sort((a, b) => a.code.localeCompare(b.code)); }

  /** Off the list for good; why 'started' when its match began (its Discord post then says so, not "closed"). */
  leave(why = '') {
    clearInterval(this.timer);
    if (this.mine) {
      // as the page goes away: a beacon still gets out
      navigator.sendBeacon(URL_, new Blob([JSON.stringify({ t: `rooms/${this.mine.code}`, m: '', keep: true, ...(why ? { why } : {}) })], { type: 'application/json' }));
    }
    this.mine = null;
    this.sent = 'null';
    clearInterval(this.republish);
  }
}
