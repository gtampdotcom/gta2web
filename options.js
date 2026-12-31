// The Options screen, opened from the lobby and from the toolbar (or the touch menu) while playing.
// Kept in this browser; the shell applies a change at once when it can (onChange). `before`: only shown
// before a game, because a toolbar button or a key changes it while playing (web/shell.js).
import { LANG_KEY, LANGS } from './gamelang.js?v=a7cd8196ba';
import { DEFAULT_EFFECTS_VOLUME, DEFAULT_MUSIC_VOLUME, EFFECTS_VOLUME_KEY, MUSIC_VOLUME_KEY } from './audio.js?v=a7cd8196ba';

export const OPTIONS = [
  { key: EFFECTS_VOLUME_KEY, label: 'Effects volume', hint: 'Sound effects, speech and city sounds.', range: [0, 10, 0.1], text: (v) => `${Math.round(v * 10)}%`, fallback: String(DEFAULT_EFFECTS_VOLUME) },
  { key: MUSIC_VOLUME_KEY, label: 'Music volume', hint: 'The car radio.', range: [0, 10, 0.1], text: (v) => `${Math.round(v * 10)}%`, fallback: String(DEFAULT_MUSIC_VOLUME) },
  { key: 'gta2-port-muted', before: true, label: 'Sound', hint: 'The Mute button changes it while you play.',
    choices: [['0', 'On'], ['1', 'Muted']], fallback: '0' },
  { key: 'gta2-port-radio', before: true, label: 'Car radio', hint: 'R changes it while you play.',
    choices: [['1', 'On'], ['0', 'Off']], fallback: '1' },
  { key: LANG_KEY, label: 'Game language',
    hint: 'Español is the original translation. Français covers menus and messages; missions stay in English. Used from the next game.',
    choices: Object.entries(LANGS), fallback: 'en' },
  { key: 'gta2-port-camera', before: true, label: 'Camera', hint: 'Modern stops the zoom pumping on every bump; Classic is the original.',
    choices: [['modern', 'Modern'], ['classic', 'Classic']], fallback: 'modern' },
  { key: 'gta2-port-view-distance', before: true, label: 'View distance', hint: 'How much of the city you see (Modern camera only).',
    choices: [['0', 'Normal'], ['1', 'Far'], ['2', 'Farther'], ['3', 'Farthest']], fallback: '0', needs: ['gta2-port-camera', 'modern'] },
  { key: 'gta2-port-aspect', label: 'Screen shape', hint: 'Widescreen shows more of the city to the sides.',
    choices: [['16:9', '16:9'], ['auto', 'Fill window'], ['4:3', '4:3 original']], fallback: '16:9' },
  { key: 'gta2-port-hud', label: 'HUD', hint: 'Where score, wanted level and messages sit on a wide screen.',
    choices: [['edges', 'Screen edges'], ['centre', 'Centred']], fallback: 'edges' },
  { key: 'gta2-port-minimap', before: true, label: 'Minimap', hint: 'The round map in the corner. Online, the host can turn it off for everyone.',
    choices: [['true', 'On'], ['false', 'Off']], fallback: 'true' },
  { key: 'gta2-port-arrows', label: 'Original arrows', hint: 'The game\'s own arrows around you, pointing to phones and targets. The minimap shows these too.',
    choices: [['auto', 'Without minimap'], ['always', 'Always']], fallback: 'auto' },
  { key: 'gta2-port-names', label: 'Player names', hint: 'Over the other players online. Original is the game\'s own; Ghost and Contact sync games only have Modern.',
    choices: [['modern', 'Modern'], ['original', 'Original'], ['both', 'Both'], ['off', 'Off']], fallback: 'modern' },
  { key: 'gta2-port-smooth', label: 'Motion', hint: 'Smooth draws extra frames to match your screen (60–165 Hz).',
    choices: [['1', 'Smooth'], ['0', 'Original 30 fps']], fallback: '1' },
  { key: 'gta2-port-show-fps', before: true, label: 'FPS counter', hint: 'Frames per second, bottom left.',
    choices: [['1', 'On'], ['0', 'Off']], fallback: '0' },
];

const read = (key) => { try { return localStorage.getItem(key); } catch { return null; } };
const write = (key, v) => { try { localStorage.setItem(key, v); } catch { /* storage unavailable: this visit only */ } };

const el = (tag, attrs = {}, ...children) => {
  const e = document.createElement(tag);
  for (const [k, v] of Object.entries(attrs)) {
    if (k === 'class') e.className = v;
    else if (k.startsWith('on')) e.addEventListener(k.slice(2), v);
    else e.setAttribute(k, v);
  }
  for (const c of children) if (c !== null && c !== undefined && c !== false) e.append(c);
  return e;
};

export class OptionsScreen {
  /**
   * @param {object} [opts]
   * @param {boolean} [opts.before] opened before a game: also the settings the toolbar has while playing
   * @param {(key: string, value: string) => void} [opts.onChange] applies a change
   * @param {(paused: boolean) => void} [opts.pause] pauses the game while the screen is open
   * @param {() => void} [opts.onClose] gives the keyboard back to the game
   */
  constructor({ before = false, onChange = () => {}, pause = () => {}, onClose = () => {} } = {}) {
    this.options = OPTIONS.filter((o) => before || !o.before);
    this.onChange = onChange;
    this.pause = pause;
    this.onClose = onClose;
    this.open = false;
    this.root = el('div', { class: 'options-screen', role: 'dialog', 'aria-modal': 'true', 'aria-label': 'Options', hidden: '' });
    this.root.addEventListener('click', (e) => { if (e.target === this.root) this.close(); });
    // Keys pressed on its own controls stay here (arrows move a slider by one step), except Esc:
    // the game's key handler would cancel them.
    for (const type of ['keydown', 'keyup']) this.root.addEventListener(type, (e) => { if (e.code !== 'Escape') e.stopPropagation(); });
    document.body.append(this.root);
  }

  show() {
    if (this.open) return;
    this.open = true;
    this.pause(true);
    this.root.hidden = false;
    this.render();
  }

  close() {
    if (!this.open) return;
    this.open = false;
    this.root.hidden = true;
    this.root.replaceChildren();
    this.pause(false);
    this.onClose();
  }

  /** While open, Esc closes it and the game sees no keys. */
  handleKey(e, down) {
    if (!this.open) return false;
    if (down && e.code === 'Escape') this.close();
    return true;
  }

  render() {
    const list = el('div', { class: 'options-list' });
    const needing = []; // [a setting's buttons, the setting it needs, the value it needs]
    const update = () => {
      for (const [group, key, value] of needing) {
        const now = read(key) ?? OPTIONS.find((o) => o.key === key).fallback;
        for (const b of group.children) b.disabled = now !== value;
      }
    };
    for (const o of this.options) {
      const current = read(o.key) ?? o.fallback;
      if (o.range) {
        const value = el('output', {}, o.text(current));
        const slider = el('input', {
          type: 'range', min: o.range[0], max: o.range[1], step: o.range[2], value: current, 'aria-label': o.label, 'aria-valuetext': o.text(current),
          oninput: () => {
            value.textContent = o.text(slider.value);
            slider.setAttribute('aria-valuetext', value.textContent);
            write(o.key, slider.value);
            this.onChange(o.key, slider.value);
          },
        });
        list.append(el('div', { class: 'opt' }, el('div', { class: 'opt-label' }, el('strong', {}, o.label), el('small', {}, o.hint)),
          el('div', { class: 'opt-range' }, slider, value)));
        continue;
      }
      const group = el('div', { class: 'seg', role: 'radiogroup', 'aria-label': o.label });
      for (const [value, text] of o.choices) {
        group.append(el('button', {
          type: 'button', role: 'radio', 'aria-checked': String(value === current), 'data-value': value,
          onclick: () => {
            write(o.key, value);
            for (const b of group.children) b.setAttribute('aria-checked', String(b.dataset.value === value));
            this.onChange(o.key, value);
            update();
          },
        }, text));
      }
      if (o.needs) needing.push([group, ...o.needs]);
      list.append(el('div', { class: 'opt' }, el('div', { class: 'opt-label' }, el('strong', {}, o.label), el('small', {}, o.hint)), group));
    }
    update();
    this.root.replaceChildren(el('div', { class: 'saves-panel options-panel' },
      el('div', { class: 'saves-head' },
        el('h2', {}, 'Options'),
        el('span', { class: 'saves-keys' }, 'Saved in this browser.'),
        el('button', { type: 'button', class: 'saves-close', 'aria-label': 'Close', onclick: () => this.close() }, '✕')),
      list,
      el('div', { class: 'controls-actions' },
        el('button', { type: 'button', class: 'primary', onclick: () => this.close() }, 'Done'))));
  }
}
