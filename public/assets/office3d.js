/* Pilot Business Suite – the 3D office.
 *
 * The floor builds itself from your offices and employees (Team page) and the shared areas chosen in Settings:
 *   - one glass room per office, sized for its desks; the Director's office and manager cabins have one desk
 *   - shared areas: reception with a client waiting area, pantry, lounge, meeting room with a TV, play area
 *   - live displays: a "today" board and a notice board on the wall, a clock, the meeting-room TV, the company sign
 * What each character does follows the real engine:
 *   working now -> at the desk, typing, with a bubble saying what they are doing
 *   free        -> at the desk, or on a short break somewhere in the shared areas
 *   off duty    -> AI employee: on the lounge sofa. Person who is not signed in: not in the office.
 *   clients     -> one visitor sits in the waiting area for every chat that is waiting for a person
 * Data arrives through the page heartbeat (the "pilot:pulse" event). three.js is bundled locally: no internet needed.
 */
import * as THREE from 'three';
import { OrbitControls } from './vendor/OrbitControls.js';

const stage = document.getElementById('stage');
const canvas = document.getElementById('office-canvas');
const labels = document.getElementById('office-labels');
const DATA = window.PILOT_OFFICE || { offices: [], team: [], columns: 3, zones: [], company: '', board: {}, notices: [] };
const team = DATA.team;
const has = (zone) => (DATA.zones || []).includes(zone);
const prefs = () => (window.pilot && window.pilot.prefs) || {};
const reduced = window.matchMedia && matchMedia('(prefers-reduced-motion: reduce)').matches;
const still = () => reduced || prefs().office_motion === false;
const $ = (id) => document.getElementById(id);

const THEMES = {
  dark: { floor: 0x0d1730, slab: 0x070d1c, grid: 0x22376a, tint: 0x16306e, wall: 0x101c3a, deskTop: 0x2a3f7a, deskLeg: 0x14224a, chair: 0x3b82f6, sofa: 0x2a3e6c, wood: 0x1d2d58, plant: 0x2fa36b, pot: 0x8a6a4f, white: 0xcfd9ee, dark: 0x0b1226, play: 0x1d5bd8, rug: 0x13224a, paper: 0xdfe7f7, screenOff: 0x0c1a3a, trousers: 0x1a2440, shoe: 0x0b1020, boardBg: '#071229', boardInk: '#eaf1ff', boardDim: '#7f97c6', cork: '#1a2647', hemiSky: 0x9fc4ff, hemiGround: 0x0a1020, hemi: 1.05, sun: 1.5, off: 0x55607a, visitor: 0x7c8bb0 },
  light: { floor: 0xf5f7fc, slab: 0xcfd8ea, grid: 0xd3dbec, tint: 0xdfe8fb, wall: 0xe6ecf7, deskTop: 0xffffff, deskLeg: 0xc3cee4, chair: 0x2563eb, sofa: 0xb9c7e3, wood: 0xdfe6f3, plant: 0x2f9e66, pot: 0xb98b66, white: 0xffffff, dark: 0x3b4660, play: 0x2f6fe0, rug: 0xe3eaf8, paper: 0xffffff, screenOff: 0xdfe6f3, trousers: 0x334155, shoe: 0x1e293b, boardBg: '#ffffff', boardInk: '#0e1a30', boardDim: '#64728c', cork: '#f1e6d2', hemiSky: 0xffffff, hemiGround: 0xc9d4ea, hemi: 1.35, sun: 1.7, off: 0x9aa5ba, visitor: 0x8b97b0 },
};
const themeName = () => (document.documentElement.dataset.theme === 'light' ? 'light' : 'dark');
const accent = () => (getComputedStyle(document.documentElement).getPropertyValue('--mint').trim() || '#54c8ff');

const STREET = 1.0; // the open walkway between the offices and the shared areas
let renderer, scene, camera, controls, hemi, sun;
const M = {}; // shared, theme-aware materials
const rooms = []; // built from DATA.offices
const panels = {}; // live canvas displays: boards, TV, sign, clock
const roomBoards = [];
const zoneTags = [];
const people = new Map(); // employee id -> person
const visitors = []; // clients in the waiting area
const SPOTS = {}; // break activities
let curParent = null; // while a room or area is being built, everything goes into its own group so it can be dragged
const FH = 3.6; // storey height
const LEVELS = Math.max(1, Math.min(6, Number(DATA.floors) || 1));
const FLOORG = []; // one group per storey, lifted by FH each
let buildLevel = 0, viewLevel = 0; // viewLevel 'all' = the whole building from outside
const FLOOR_SPOTS = {}; // break spots on the upper floors: level -> { key: spot }
let CORE = null, LIFT = null, ROOF = null;
const root = () => curParent || FLOORG[buildLevel] || scene;
const LAYOUT = (DATA.layout && typeof DATA.layout === 'object') ? DATA.layout : {}; // where the owner dragged things: key -> [dx, dz]
const off = (key) => (Array.isArray(LAYOUT[key]) ? [Number(LAYOUT[key][0]) || 0, Number(LAYOUT[key][1]) || 0] : [0, 0]);
const draggables = []; // {g, kind, key, base, cur, pos0, label}
let editing = false, dragging = null, editBox = null, editHover = null, layoutDirty = false;
let sofaSeats = [], waitSeats = [], receptionSeat = null, printer = null, lastPrint = 0;
const WALLS = []; // [x0, z0, x1, z1] segments nobody walks through (glass and solid walls)
const DOORS = []; // sliding doors: { seg, panels, open, auto, locked, kind }
const MARKS = {}; // named points (coffee machine, notice board, data center door…) for walk mode
const SPIN = []; // things that turn or pulse every frame: holograms, floor rings
let queueSpots = [], staff = null, entrance = null, directorBay = null, directorCar = null;
let bounds = { halfW: 20, back: -13, front: 16.5, spineX: -18.5 };
let board = DATA.board || {}, notices = DATA.notices || [], tvData = DATA.tv || null;
let dayMode = 'auto', lastApprovals = null;
let call = DATA.call || null, callSpots = { meeting: [], visit: [] };
let selected = null, flyTo = null, openSide = () => {}, downAt = [0, 0], beats = 0, lastTv = '', lastClock = '';
const ray = new THREE.Raycaster(), mouse = new THREE.Vector2();
const clock = new THREE.Clock();
const v = new THREE.Vector3(), head = new THREE.Vector3();
const SKIN = [0xe8b48c, 0xc98f62, 0xf0c7a4, 0xa87147, 0xd9a273, 0xe3ad85, 0xb67c50, 0x7a4c2e];
const HAIR = [0x1c1410, 0x2b1b12, 0x0f0f14, 0x3a2416, 0x15110e, 0x231815, 0x4a4a52, 0x8a5a2b, 0xb8863b, 0x9aa0aa];
const TROUSERS = [0x232b47, 0x2b2f38, 0x4a3b2c, 0x3b4a5c, 0x1b1d22, 0xcfc7b4];

function mat(name, extra) {
  M[name] = new THREE.MeshStandardMaterial(Object.assign({ roughness: 0.75, metalness: 0.05 }, extra || {}));
  return M[name];
}

function init() {
  renderer = new THREE.WebGLRenderer({ canvas, antialias: true, alpha: true });
  renderer.setPixelRatio(Math.min(window.devicePixelRatio || 1, 1.5));
  renderer.shadowMap.enabled = true;
  renderer.shadowMap.type = THREE.PCFSoftShadowMap;
  // Shadows barely change in a mostly-still office, so recomputing them 60 times a second is wasted GPU (the main
  // cause of lag). Turn off automatic shadow updates and refresh them only a few times a second / when the camera
  // moves (see frame()). Full shadow quality, a fraction of the cost.
  renderer.shadowMap.autoUpdate = false;
  renderer.shadowMap.needsUpdate = true;
  renderer.localClippingEnabled = true;
  // Filmic light: softer highlights and deeper shade, closer to a real office photo.
  renderer.toneMapping = THREE.ACESFilmicToneMapping;
  renderer.toneMappingExposure = 1.22;

  scene = new THREE.Scene();
  camera = new THREE.PerspectiveCamera(34, 1, 0.5, 400);
  controls = new OrbitControls(camera, canvas);
  controls.enableDamping = true;
  controls.dampingFactor = 0.08;
  controls.minDistance = 7;
  controls.maxDistance = 150;
  controls.maxPolarAngle = 1.36;
  controls.minPolarAngle = 0.2;
  controls.screenSpacePanning = false;

  hemi = new THREE.HemisphereLight(0xffffff, 0x000000, 1);
  scene.add(hemi);
  sun = new THREE.DirectionalLight(0xffffff, 1.5);
  sun.castShadow = true;
  sun.shadow.mapSize.set(1024, 1024);
  sun.shadow.bias = -0.0004;
  scene.add(sun); scene.add(sun.target);

  ['floor', 'slab', 'tint', 'wall', 'deskTop', 'deskLeg', 'chair', 'sofa', 'wood', 'plant', 'pot', 'trousers', 'shoe', 'white', 'dark', 'play', 'rug', 'paper', 'visitor'].forEach((n) => mat(n));
  M.tint.transparent = true; M.tint.opacity = 0.55;
  M.glass = new THREE.MeshBasicMaterial({ transparent: true, opacity: 0.09, side: THREE.DoubleSide, depthWrite: false });
  M.edge = new THREE.LineBasicMaterial({ transparent: true, opacity: 0.7 });
  M.ring = new THREE.MeshBasicMaterial({ transparent: true, opacity: 0.9, side: THREE.DoubleSide, depthWrite: false });
  M.glow = new THREE.MeshStandardMaterial({ roughness: 0.4, emissiveIntensity: 0.9 }); // accent-coloured light strips and screens
  M.water = new THREE.MeshStandardMaterial({ color: 0x5ab6ff, transparent: true, opacity: 0.7, roughness: 0.2 });
  M.window = new THREE.MeshStandardMaterial({ color: 0x9fd4ff, emissive: 0x6fb8ff, emissiveIntensity: 0.35, roughness: 0.2 });
  M.red = new THREE.MeshStandardMaterial({ color: 0xd94a4a, roughness: 0.5 });
  M.metal = new THREE.MeshStandardMaterial({ color: 0x9aa7bd, roughness: 0.35, metalness: 0.6 });
  // v11.5: the client lounge, the building outside and the Director's office
  M.doorGlass = new THREE.MeshStandardMaterial({ color: 0xbfe6ff, transparent: true, opacity: 0.28, roughness: 0.1, metalness: 0.3, depthWrite: false });
  M.loungeFloor = new THREE.MeshStandardMaterial({ color: 0x1b2a52, roughness: 0.9 });
  M.loungeSofa = new THREE.MeshStandardMaterial({ color: 0x334a7d, roughness: 0.85 });
  M.jar = new THREE.MeshStandardMaterial({ color: 0xe9f4ff, transparent: true, opacity: 0.55, roughness: 0.1 });
  M.cookie = new THREE.MeshStandardMaterial({ color: 0xc58b4a, roughness: 0.8 });
  M.ringSoft = new THREE.MeshBasicMaterial({ transparent: true, opacity: 0.4, side: THREE.DoubleSide, depthWrite: false });
  M.holo = new THREE.MeshBasicMaterial({ transparent: true, opacity: 0.16, side: THREE.DoubleSide, depthWrite: false, blending: THREE.AdditiveBlending });
  M.ground = new THREE.MeshStandardMaterial({ color: 0x0b1428, roughness: 1 });
  M.grass = new THREE.MeshStandardMaterial({ color: 0x1d4a37, roughness: 1 });
  M.pave = new THREE.MeshStandardMaterial({ color: 0x24314f, roughness: 0.9 });
  M.asphalt = new THREE.MeshStandardMaterial({ color: 0x161d2e, roughness: 0.95 });
  M.line = new THREE.MeshBasicMaterial({ color: 0xe5e7eb });
  M.carGlass = new THREE.MeshStandardMaterial({ color: 0x0f172a, roughness: 0.1, metalness: 0.6 });
  M.tyre = new THREE.MeshStandardMaterial({ color: 0x0b0b0f, roughness: 0.9 });
  M.trunk = new THREE.MeshStandardMaterial({ color: 0x5b4030, roughness: 0.95 });
  M.leaf = new THREE.MeshStandardMaterial({ color: 0x2f8f5b, roughness: 0.9, flatShading: true });
  M.leather = new THREE.MeshStandardMaterial({ color: 0x5a3626, roughness: 0.55 });
  M.gold = new THREE.MeshStandardMaterial({ color: 0xd4af37, roughness: 0.3, metalness: 0.85 });
  M.cabinet = new THREE.MeshStandardMaterial({ color: 0xcfe8ff, transparent: true, opacity: 0.18, roughness: 0.05, depthWrite: false });
  M.warm = new THREE.MeshStandardMaterial({ color: 0xffe2a8, emissive: 0xffc56b, emissiveIntensity: 0.9 });
  // v11.6: floors, the core, Macs
  M.floorUp = new THREE.MeshStandardMaterial({ color: 0x1a2648, roughness: 0.85 });
  M.runner = new THREE.MeshStandardMaterial({ color: 0x24366a, roughness: 0.95 });
  M.exit = new THREE.MeshStandardMaterial({ color: 0x16a34a, emissive: 0x22c55e, emissiveIntensity: 1.1 });
  M.deck = new THREE.MeshStandardMaterial({ color: 0x8a6440, roughness: 0.8 });
  M.umbrella = new THREE.MeshStandardMaterial({ color: 0xf4f1ea, roughness: 0.7, side: THREE.DoubleSide });
  M.step = new THREE.MeshStandardMaterial({ color: 0xd6dbe4, roughness: 0.5 });
  M.liftDoor = new THREE.MeshStandardMaterial({ color: 0xb8c2d2, roughness: 0.25, metalness: 0.8 });
  M.solar = new THREE.MeshStandardMaterial({ color: 0x14254d, roughness: 0.25, metalness: 0.5 });
  M.alu = new THREE.MeshStandardMaterial({ color: 0xc9ced6, roughness: 0.3, metalness: 0.75 });
  M.tea = new THREE.MeshStandardMaterial({ color: 0xb07a3a, roughness: 0.6 });

  for (let L = 0; L < LEVELS; L++) { const g = new THREE.Group(); g.position.y = L * FH; g.userData.level = L; scene.add(g); FLOORG.push(g); }
  planFloor();
  const buildRooms = (L) => rooms.filter((r) => r.level === L).forEach((r) => { const g = group('room', 'room:' + r.o.id, r.o.name, () => buildRoom(r)); registerDrag(g, 'room', 'room:' + r.o.id, r.o.name); });
  buildLevel = 0;
  buildShell();
  buildRooms(0);
  buildSharedAreas();
  if (!rooms.some((r) => r.level === 0)) zone('cafeteria', 'Cafeteria', () => buildCafeteria());
  buildOutside();
  for (let L = 1; L < LEVELS; L++) { buildLevel = L; buildUpper(L); buildRooms(L); }
  buildLevel = 0;
  buildCore();
  buildRoof();
  team.forEach((a, i) => addPerson(a, i));
  buildLevel = 0;
  buildGuests();
  buildStaff();
  initWalk();
  buildFloorBar();
  initPlay();

  applyTheme();
  drawAll();
  applyCall();
  resize();
  setView(startLevel(), true);
  resetView(true);
  let lastW = stage.clientWidth, lastH = stage.clientHeight;
  new ResizeObserver(() => {
    resize();
    if (!selected && (Math.abs(stage.clientWidth - lastW) > 40 || Math.abs(stage.clientHeight - lastH) > 40)) { lastW = stage.clientWidth; lastH = stage.clientHeight; resetView(true); }
  }).observe(stage);

  // Side panel: live activity, or the selected employee. Floats over the office so the floor keeps its width.
  const side = $('sidecar');
  const setSide = (open) => { side.classList.toggle('closed', !open); $('side-toggle').setAttribute('aria-expanded', String(open)); };
  $('side-toggle').addEventListener('click', () => setSide(side.classList.contains('closed')));
  $('side-close').addEventListener('click', () => setSide(false));
  setSide(false);
  openSide = () => setSide(true);

  canvas.addEventListener('pointerdown', (e) => { downAt = [e.clientX, e.clientY]; });
  canvas.addEventListener('pointerup', onClick);
  $('cam-in').addEventListener('click', () => zoom(0.8));
  $('cam-out').addEventListener('click', () => zoom(1.25));
  $('cam-reset').addEventListener('click', () => { select(null); resetView(); });
  $('cam-top').addEventListener('click', () => { select(null); topView(); });
  $('stage-full').addEventListener('click', () => window.pilot.fullscreen(document.getElementById('floor')));
  document.addEventListener('fullscreenchange', () => setTimeout(() => { resize(); if (!selected) resetView(true); }, 150));
  $('peek-close').addEventListener('click', () => { select(null); resetView(); });
  $('peek-call')?.addEventListener('click', () => { if (selected && window.pilotCallOne) window.pilotCallOne(selected.a.id); });
  // Talk (or speak with the mic) to the selected employee without walking over in walk mode.
  { const pa = $('peek-assign'), tb = document.createElement('button');
    tb.type = 'button'; tb.className = 'btn'; tb.id = 'peek-talk'; tb.title = 'Talk to them: type or use the mic; AI employees answer and take tasks';
    tb.innerHTML = '<svg class="i" viewBox="0 0 24 24"><rect x="9" y="3" width="6" height="11" rx="3"/><path d="M5 11a7 7 0 0 0 14 0M12 18v3"/></svg> Talk';
    pa.after(tb);
    tb.addEventListener('click', () => { if (!selected) return; if (!walk.talkEl) buildTalkPanel(); openTalk(selected); }); }
  $('peek-assign').addEventListener('click', () => {
    const dlg = $('dlg-task');
    if (!dlg || !selected) return;
    dlg.querySelector('form').reset();
    dlg.querySelectorAll('input[name="agent_ids[]"]').forEach((c) => { c.checked = Number(c.value) === selected.a.id; });
    dlg.showModal();
  });
  document.querySelectorAll('[data-person]').forEach((b) => b.addEventListener('click', () => select(people.get(Number(b.dataset.person)))));
  document.addEventListener('pilot:theme', () => { applyTheme(); drawAll(); });
  document.addEventListener('pilot:prefs', () => people.forEach(refreshPerson));
  document.addEventListener('pilot:pulse', (e) => onPulse(e.detail));

  initLayoutEditor();
  initAvatarEditor();
  initSoundAndLite();
  if (/[?&]debug=1/.test(location.search)) window.__office = { stopFly: () => { flyTo = null; }, setView: (v) => setView(v), goTo: (d) => goTo(d), guests, rooms, FLOORG, get LIFT() { return LIFT; }, get viewLevel() { return viewLevel; }, findPath: (l, a, b) => findPath(l, a, b), panels, roomBoards, renderer, scene, walk, people, visitors, camera, controls, MARKS, openTalk: (q) => openTalk(q), findNear: () => findNear(), get staff() { return staff; } };
  try { const m = localStorage.getItem('pilot-daylight'); if (['auto', 'day', 'evening', 'night'].includes(m)) dayMode = m; } catch (e) { /* private window */ }
  const dm = $('day-mode');
  if (dm) dm.addEventListener('click', () => {
    dayMode = { auto: 'day', day: 'evening', evening: 'night', night: 'auto' }[dayMode];
    try { localStorage.setItem('pilot-daylight', dayMode); } catch (e) { /* not saved */ }
    applyDaylight();
  });
  setInterval(applyDaylight, 60000);
  applyDaylight();
  renderer.setAnimationLoop(frame);
  labelsButton();
}

// ---------------------------------------------------------------- floor plan

/** Lays the offices out in rows, nearest row first, and sizes the floor around them. */
function planFloor() {
  const perRow = Math.max(2, Math.min(5, Number(DATA.columns) || 3));
  const autoTeams = DATA.offices.filter((o) => o.kind === 'team' && !Number.isInteger(o.floor));
  const levelOf = (o) => {
    if (LEVELS === 1) return 0;
    if (Number.isInteger(o.floor)) return Math.min(o.floor, LEVELS - 1);
    if (o.kind !== 'team') return LEVELS - 1; // the Director and manager cabins: the top floor
    const span = Math.max(1, LEVELS - 2);
    return LEVELS === 2 ? 1 : 1 + (autoTeams.indexOf(o) % span);
  };
  const all = DATA.offices.map((o) => {
    const crew = team.filter((t) => t.dept === o.id);
    const solo = o.kind !== 'team';
    const desks = solo ? Math.max(1, crew.length) : Math.max(2, crew.length);
    const cols = solo && desks === 1 ? 1 : 2;
    const lines = Math.ceil(desks / cols);
    const w = o.kind === 'director' ? 10.4 : cols === 1 ? 8.2 : 10.6;
    const d = (o.kind === 'director' ? 5.6 : 4.8) + lines * 4.0 + (o.kind === 'director' ? 1.6 : 0);
    return { o, crew, desks, cols, lines, w, d, solo, level: levelOf(o) };
  });
  let widest = 0, back = -2;
  for (let L = 0; L < LEVELS; L++) {
  const list = all.filter((r) => r.level === L);
  let z1 = -2;
  for (let i = 0, row = 0; i < list.length; i += perRow, row++) {
    const line = list.slice(i, i + perRow);
    const depth = Math.max(...line.map((r) => r.d));
    const width = line.reduce((n, r) => n + r.w, 0) + (line.length - 1) * 1.0;
    widest = Math.max(widest, width);
    let x = -width / 2;
    line.forEach((r) => {
      Object.assign(r, { row, x0: x, x1: x + r.w, z1, z0: z1 - r.d, cx: x + r.w / 2 });
      const ro = off('room:' + r.o.id); // moved by hand
      if (ro[0] || ro[1]) { r.x0 += ro[0]; r.x1 += ro[0]; r.cx += ro[0]; r.z0 += ro[1]; r.z1 += ro[1]; }
      x += r.w + 1.0;
      rooms.push(r);
    });
    back = Math.min(back, z1 - depth);
    z1 = z1 - depth - 3.6; // a corridor between this row and the next
  }
  }
  back = Math.min(back, -12.5); // a real building has some depth even before the first office
  let halfW = Math.max(widest / 2 + 3.4, 20), frontMin = 0;
  rooms.forEach((r) => { halfW = Math.max(halfW, Math.abs(r.x0) + 3.4, Math.abs(r.x1) + 3.4); back = Math.min(back, r.z0 - 0.5); frontMin = Math.max(frontMin, r.z1 + 3.5); });
  const shared = (DATA.zones || []).length > 0;
  bounds = { halfW, back: back - 1.6, front: Math.max(frontMin, shared ? (has('dataroom') ? 19.4 : 17.2) : 3.5), spineX: -(halfW - 1.5) };
  bounds.lounge0 = bounds.front; // the client lounge and the entrance lobby sit in front of the shared areas
  bounds.front += has('reception') ? 8.8 : 5.0;
  bounds.cz = (bounds.back + bounds.front) / 2;
  bounds.depth = bounds.front - bounds.back;
}

// ---------------------------------------------------------------- building blocks


/** Makes a group draggable in layout-edit mode. */
function registerDrag(g, kind, key, label) {
  const base = off(key);
  g.userData.drag = { g, kind, key, base, cur: [...base], pos0: g.position.clone(), label, level: buildLevel };
  draggables.push(g.userData.drag);
}

/** Builds one room or area into its own group. */
function group(kind, key, label, fn) {
  const g = new THREE.Group(); (FLOORG[buildLevel] || scene).add(g);
  const prev = curParent; curParent = g;
  try { fn(); } finally { curParent = prev; }
  return g;
}

/** An area that was moved by hand: build it where it normally goes, then slide it and everything that walks to it. */
function zone(name, label, fn) {
  const before = { spots: new Set(Object.keys(SPOTS)), sofa: sofaSeats, wait: waitSeats, rec: receptionSeat, meet: callSpots.meeting, tags: zoneTags.length, walls: WALLS.length, doors: DOORS.length, marks: new Set(Object.keys(MARKS)) };
  const g = group('zone', 'zone:' + name, label, fn);
  const [dx, dz] = off('zone:' + name);
  if (dx || dz) {
    g.position.set(dx, 0, dz);
    const seen = new Set();
    const mv = (a) => { if (Array.isArray(a) && !seen.has(a)) { seen.add(a); a[0] += dx; a[1] += dz; } };
    const mvSpot = (sp) => { if (!sp) return; mv(sp.pos); (sp.via || []).forEach(mv); (sp.seats || []).forEach(mvSpot); };
    Object.keys(SPOTS).filter((k) => !before.spots.has(k)).forEach((k) => mvSpot(SPOTS[k]));
    if (sofaSeats !== before.sofa) sofaSeats.forEach(mvSpot);
    if (waitSeats !== before.wait) waitSeats.forEach(mvSpot);
    if (receptionSeat && receptionSeat !== before.rec) { mv(receptionSeat.seat); (receptionSeat.home || []).forEach(mv); }
    if (callSpots.meeting !== before.meet) callSpots.meeting.forEach(mv);
    zoneTags.slice(before.tags).forEach((t) => { t.pos.x += dx; t.pos.z += dz; });
    WALLS.slice(before.walls).forEach((w) => { w[0] += dx; w[1] += dz; w[2] += dx; w[3] += dz; });
    DOORS.slice(before.doors).forEach((d) => { d.seg[0] += dx; d.seg[1] += dz; d.seg[2] += dx; d.seg[3] += dz; });
    Object.keys(MARKS).filter((k) => !before.marks.has(k)).forEach((k) => mv(MARKS[k]));
  }
  registerDrag(g, 'zone', 'zone:' + name, label);
  return g;
}

function box(w, h, d, material, x, y, z, parent, shadow = true) {
  const m = new THREE.Mesh(new THREE.BoxGeometry(w, h, d), material);
  m.position.set(x, y, z);
  m.castShadow = shadow; m.receiveShadow = true;
  (parent || root()).add(m);
  return m;
}
function cyl(rt, rb, h, material, x, y, z, seg = 18, parent) {
  const m = new THREE.Mesh(new THREE.CylinderGeometry(rt, rb, h, seg), material);
  m.position.set(x, y, z); m.castShadow = true; m.receiveShadow = true; (parent || root()).add(m);
  return m;
}
function rug(w, d, x, z, material) {
  const m = new THREE.Mesh(new THREE.PlaneGeometry(w, d), material || M.rug);
  m.rotation.x = -Math.PI / 2; m.position.set(x, 0.05, z); m.receiveShadow = true; root().add(m);
  return m;
}
function zoneTag(text, x, y, z, cls) {
  const el = document.createElement('div'); el.className = 'tag ' + (cls || 'room'); el.textContent = text; labels.appendChild(el);
  zoneTags.push({ el, pos: new THREE.Vector3(x, y + buildLevel * FH, z), level: buildLevel });
  return el;
}
/** A flat display drawn with canvas: w x h metres. turn = rotation around the vertical axis. */
function panel(name, w, h, px, x, y, z, turn = 0) {
  const c = document.createElement('canvas'); c.width = px; c.height = Math.round(px * h / w);
  const texture = new THREE.CanvasTexture(c); texture.colorSpace = THREE.SRGBColorSpace; texture.anisotropy = 4;
  const mesh = new THREE.Mesh(new THREE.PlaneGeometry(w, h), new THREE.MeshBasicMaterial({ map: texture, transparent: true }));
  mesh.position.set(x, y, z); mesh.rotation.y = turn; root().add(mesh);
  const p = { canvas: c, ctx: c.getContext('2d'), texture, W: c.width, H: c.height };
  if (name) panels[name] = p;
  return p;
}

function buildShell() {
  const W = bounds.halfW * 2, D = bounds.depth, H = bounds.halfW;
  box(W + 0.6, 0.5, D + 0.6, M.slab, 0, -0.27, bounds.cz, undefined, false);
  box(W, 0.04, D, M.floor, 0, 0, bounds.cz, undefined, false);
  const size = Math.ceil(Math.max(W, D) / 2) * 2;
  const grid = new THREE.GridHelper(size, size, 0xffffff, 0xffffff);
  grid.position.set(0, 0.03, bounds.cz);
  grid.material.transparent = true; grid.material.opacity = 0.6;
  grid.material.clippingPlanes = [
    new THREE.Plane(new THREE.Vector3(1, 0, 0), H), new THREE.Plane(new THREE.Vector3(-1, 0, 0), H),
    new THREE.Plane(new THREE.Vector3(0, 0, 1), -bounds.back), new THREE.Plane(new THREE.Vector3(0, 0, -1), bounds.front),
  ];
  M.grid = grid.material;
  root().add(grid);

  // Outer walls on the two far sides (the near sides stay open so you can see in), with windows.
  const wallH = 3.3;
  box(W, wallH, 0.3, M.wall, 0, wallH / 2, bounds.back - 0.15, undefined, false);
  box(0.3, wallH, D, M.wall, -H - 0.15, wallH / 2, bounds.cz, undefined, false);
  WALLS.push([-H, bounds.back, H, bounds.back, 0], [-H, bounds.back, -H, bounds.front, 0]);
  for (let x = -H + 2.2; x < H - 1.5; x += 4.4) box(2.6, 1.3, 0.06, M.window, x, 2.05, bounds.back + 0.03, undefined, false);
  for (let z = bounds.back + 2.4; z < -2.5; z += 4.4) box(0.06, 1.3, 2.6, M.window, -H + 0.03, 2.05, z, undefined, false);
  box(W, 0.14, 0.06, M.deskLeg, 0, 0.09, bounds.back + 0.04, undefined, false); box(0.06, 0.14, D, M.deskLeg, -H + 0.04, 0.09, bounds.cz, undefined, false); // skirting

  // Framed pictures on the back wall, between the windows.
  [['#2563eb', '#f59e0b'], ['#16a34a', '#e0e7ff'], ['#e11d48', '#fde68a']].forEach(([c1, c2], i) => {
    for (let x = -H + 4.4 + i * 8.8; x < H - 3; x += 26.4) { box(1.1, 0.8, 0.05, M.wood, x, 1.9, bounds.back + 0.04, undefined, false); box(0.95, 0.65, 0.02, new THREE.MeshStandardMaterial({ color: c1, roughness: 0.7 }), x, 1.9, bounds.back + 0.07, undefined, false); box(0.5, 0.35, 0.02, new THREE.MeshStandardMaterial({ color: c2, roughness: 0.7 }), x + 0.12, 1.85, bounds.back + 0.09, undefined, false); }
  });

  // On the left wall by the walkway: today's live numbers, and a clock.
  panel('today', 5.2, 1.9, 1024, -H + 0.06, 1.95, 0.4, Math.PI / 2);
  box(0.08, 2.06, 5.36, M.dark, -H + 0.02, 1.95, 0.4, undefined, false);
  panel('clock', 0.9, 0.9, 256, -H + 0.06, 2.45, -3.4, Math.PI / 2);
  // The notice board: above the pantry counter when there are shared areas, otherwise beside the "today" board.
  const nz = (DATA.zones || []).length ? 7.6 : -7.2;
  MARKS.notices = [-H + 1.1, nz]; MARKS.today = [-H + 1.1, 0.4];
  panel('notices', 3.6, 1.5, 900, -H + 0.06, 2.3, nz, Math.PI / 2);
  box(0.08, 1.62, 3.72, M.wood, -H + 0.02, 2.3, nz, undefined, false);
  cyl(0.11, 0.11, 0.42, M.red, -H + 0.35, 0.21, -1.9, 12); box(0.05, 0.1, 0.05, M.dark, -H + 0.35, 0.47, -1.9); // fire extinguisher

  sun.position.set(-18, 34, bounds.cz + 22);
  sun.target.position.set(0, 0, bounds.cz);
  const reach = Math.max(W, D) * 0.75;
  Object.assign(sun.shadow.camera, { left: -reach, right: reach, top: reach, bottom: -reach, near: 1, far: 130 });
  sun.shadow.camera.updateProjectionMatrix();
}

function glassWall(x0, z0, x1, z1, h = 2.7) {
  const len = Math.hypot(x1 - x0, z1 - z0);
  if (len < 0.05) return;
  WALLS.push([x0, z0, x1, z1, buildLevel]);
  const geo = new THREE.BoxGeometry(len, h, 0.06);
  const g = new THREE.Mesh(geo, M.glass);
  g.position.set((x0 + x1) / 2, h / 2 + 0.02, (z0 + z1) / 2);
  g.rotation.y = -Math.atan2(z1 - z0, x1 - x0);
  root().add(g);
  const e = new THREE.LineSegments(new THREE.EdgesGeometry(geo), M.edge);
  e.position.copy(g.position); e.rotation.copy(g.rotation);
  root().add(e);
}

function buildRoom(r) {
  const { o, cx } = r;
  const tintMat = M.tint.clone(); r.tintMat = tintMat;
  const tint = new THREE.Mesh(new THREE.PlaneGeometry(r.w - 0.2, r.d - 0.2), tintMat);
  tint.rotation.x = -Math.PI / 2; tint.position.set(cx, 0.045, (r.z0 + r.z1) / 2); tint.receiveShadow = true;
  root().add(tint);
  // A light strip in the office's own colour along the back wall.
  box(r.w - 0.3, 0.08, 0.1, new THREE.MeshStandardMaterial({ color: o.color, emissive: o.color, emissiveIntensity: 0.6 }), cx, 2.72, r.z0 + 0.05, undefined, false);

  glassWall(r.x0, r.z0, r.x1, r.z0);
  glassWall(r.x0, r.z0, r.x0, r.z1);
  glassWall(r.x1, r.z0, r.x1, r.z1);
  const doorX = r.cols === 1 ? cx - 2.3 : cx; // front wall with a door gap
  glassWall(r.x0, r.z1, doorX - 1.2, r.z1);
  glassWall(doorX + 1.2, r.z1, r.x1, r.z1);
  box(0.08, 2.72, 0.1, M.metal, doorX - 1.2, 1.36, r.z1, undefined, false); box(0.08, 2.72, 0.1, M.metal, doorX + 1.2, 1.36, r.z1, undefined, false); // door frame
  r.door = [doorX, r.z1];

  r.seats = [];
  for (let i = 0; i < r.desks; i++) {
    const col = i % r.cols, line = Math.floor(i / r.cols);
    const dOff = off('desk:' + o.id + ':' + i); // a desk moved by hand
    const dx = (r.cols === 1 ? 0.9 : (col === 0 ? -2.75 : 2.75)) + dOff[0];
    const dz = r.z0 + (o.kind === 'director' ? 4.2 : 3.5) + line * 4.0 + dOff[1];
    const seat = { desk: [cx + dx, dz], seat: [cx + dx, dz - 1.12], aisle: doorX, taken: false };
    seat.screen = buildDesk(seat.desk[0], seat.desk[1], o.kind === 'director' && i === 0, i, 'desk:' + o.id + ':' + i, o.name + ', desk ' + (i + 1));
    seat.scr = seat.screen.userData.scr;
    r.seats.push(seat);
  }

  // Furniture every office has: filing cabinet, bin, plant, coat stand.
  box(0.9, 1.25, 0.5, M.deskLeg, r.x0 + 0.7, 0.625, r.z0 + 0.45); [0.3, 0.62, 0.94].forEach((y) => box(0.5, 0.03, 0.02, M.metal, r.x0 + 0.7, y, r.z0 + 0.71, undefined, false));
  cyl(0.16, 0.13, 0.34, M.dark, r.x1 - 0.5, 0.17, r.z1 - 0.5, 12);
  plant(r.x1 - 0.8, r.z0 + 0.8);
  cyl(0.03, 0.03, 1.7, M.metal, r.x0 + 0.5, 0.85, r.z1 - 0.5, 8); cyl(0.2, 0.2, 0.03, M.metal, r.x0 + 0.5, 0.02, r.z1 - 0.5, 14);

  if (o.kind === 'director') { // visitor chairs, a sofa, a rug, a bookshelf and awards: this is the boss's office
    const vz = r.seats[0].desk[1] + 1.5;
    [-0.2, 1.9].forEach((dx) => chair(cx + dx, vz, Math.PI));
    const into = r.row > 0 ? [[bounds.spineX, STREET], [bounds.spineX, r.z1 + 1.3], [r.door[0], r.z1 + 1.3], [r.door[0], r.z1 - 0.9]] : [[r.door[0], STREET], [r.door[0], r.z1 + 1.3], [r.door[0], r.z1 - 0.9]];
    callSpots.visit = [[cx - 0.2, vz, 'sit'], [cx + 1.9, vz, 'sit'], [cx - 1.6, vz + 0.9], [cx + 3.2, vz + 0.6], [cx + 0.8, vz + 1.5], [cx - 0.6, vz + 2.1], [cx + 2.2, vz + 2.0], [cx - 2.4, vz + 2.0]]
      .map(([x, z, ps]) => ({ pos: [x, z], via: [...into, [r.door[0], z]], face: Math.PI, pose: ps || 'stand', visit: true, level: r.level }));
    box(0.9, 0.42, 3.0, M.sofa, r.x0 + 0.9, 0.3, r.z1 - 3.0); box(0.26, 0.75, 3.0, M.sofa, r.x0 + 0.52, 0.62, r.z1 - 3.0);
    box(1.0, 0.36, 0.6, M.wood, r.x0 + 2.1, 0.18, r.z1 - 3.0);
    rug(5.4, 4.2, cx + 0.6, r.seats[0].desk[1] + 0.4);
    plant(r.x0 + 0.9, r.z1 - 0.9, 1.25);
    box(1.8, 2.0, 0.4, M.wood, r.x1 - 1.3, 1.0, r.z0 + 0.4);
    [[0.55, 0xc8a13a], [1.1, 0x54c8ff], [1.6, 0xe58bb5]].forEach(([y, c], i) => box(1.4, 0.26, 0.24, new THREE.MeshStandardMaterial({ color: c, roughness: 0.6 }), r.x1 - 1.3, y, r.z0 + 0.5, undefined, false));
    // More for the boss: credenza, leather armchairs, a globe, a floor lamp, a trophy cabinet, art, a wall screen, a laptop.
    const dz = r.seats[0].desk[1], dx0 = r.seats[0].desk[0];
    box(2.8, 0.55, 0.42, M.wood, dx0, 0.275, r.z0 + 0.42); box(2.9, 0.04, 0.46, M.deskTop, dx0, 0.57, r.z0 + 0.42, undefined, false);
    cyl(0.1, 0.08, 0.2, M.pot, dx0 - 1.1, 0.7, r.z0 + 0.42, 10); const lf = new THREE.Mesh(new THREE.IcosahedronGeometry(0.18, 0), M.plant); lf.position.set(dx0 - 1.1, 0.92, r.z0 + 0.42); root().add(lf);
    box(0.36, 0.26, 0.04, M.gold, dx0 + 1.0, 0.72, r.z0 + 0.4, undefined, false); // an award
    [[r.z1 - 4.15, 0], [r.z1 - 1.85, Math.PI]].forEach(([az, turn]) => { // armchairs facing the sofa corner
      const g = new THREE.Group(); g.position.set(r.x0 + 3.3, 0, az); g.rotation.y = -Math.PI / 2 + turn * 0; root().add(g);
      box(0.8, 0.36, 0.8, M.leather, 0, 0.3, 0, g); box(0.8, 0.6, 0.18, M.leather, 0, 0.7, -0.36, g); box(0.16, 0.42, 0.8, M.leather, -0.42, 0.52, 0, g); box(0.16, 0.42, 0.8, M.leather, 0.42, 0.52, 0, g);
    });
    box(0.9, 0.04, 0.9, M.cabinet, r.x0 + 2.1, 0.4, r.z1 - 3.0, undefined, false); // glass top on the coffee table
    cyl(0.04, 0.05, 0.85, M.metal, r.x1 - 0.75, 0.42, dz + 1.0, 8); const globe = new THREE.Mesh(new THREE.SphereGeometry(0.26, 24, 16), new THREE.MeshStandardMaterial({ color: 0x2f7fd8, roughness: 0.5 })); globe.position.set(r.x1 - 0.75, 1.05, dz + 1.0); root().add(globe); SPIN.push({ m: globe, kind: 'globe', ph: 0 });
    cyl(0.025, 0.025, 1.6, M.metal, r.x0 + 0.55, 0.8, r.z1 - 4.9, 8); cyl(0.22, 0.14, 0.26, M.warm, r.x0 + 0.55, 1.68, r.z1 - 4.9, 16); cyl(0.2, 0.2, 0.03, M.metal, r.x0 + 0.55, 0.02, r.z1 - 4.9, 14); // floor lamp
    box(0.5, 1.9, 1.3, M.cabinet, r.x1 - 0.35, 0.95, dz - 1.1, undefined, false); [0.5, 1.0, 1.5].forEach((y, i) => { box(0.46, 0.02, 1.26, M.metal, r.x1 - 0.35, y - 0.12, dz - 1.1, undefined, false); cyl(0.07, 0.05, 0.22, M.gold, r.x1 - 0.35, y, dz - 1.1 - 0.35 + i * 0.35, 12); }); // trophy cabinet
    box(0.05, 0.95, 1.5, M.wood, r.x0 + 0.06, 1.85, dz - 0.4, undefined, false); box(0.02, 0.8, 1.35, new THREE.MeshStandardMaterial({ color: 0x1e3a8a, roughness: 0.7 }), r.x0 + 0.09, 1.85, dz - 0.4, undefined, false); box(0.02, 0.4, 0.5, new THREE.MeshStandardMaterial({ color: 0xf59e0b, roughness: 0.7 }), r.x0 + 0.1, 1.95, dz - 0.6, undefined, false); // art
    box(0.06, 0.95, 1.7, M.dark, r.x1 - 0.06, 1.75, r.z1 - 2.6, undefined, false); box(0.02, 0.82, 1.56, M.glow, r.x1 - 0.1, 1.75, r.z1 - 2.6, undefined, false); // wall screen

  }
  const bw = Math.min(6.4, r.w - 3.4), bx = cx + (r.cols === 1 ? 0.9 : 0);
  const p = panel(null, bw, bw / 3, 768, bx, 1.8, r.z0 + 0.13);
  roomBoards.push(Object.assign(p, { key: o.id, label: o.name.toUpperCase() }));
  zoneTag(o.name.toUpperCase(), cx, 3.2, r.z0, 'room').style.setProperty('--tag', o.color);
}

function chair(x, z, turn = 0, parent) {
  const g = new THREE.Group(); g.position.set(x, 0, z); g.rotation.y = turn; (parent || root()).add(g);
  box(0.56, 0.08, 0.54, M.chair, 0, 0.5, 0, g); box(0.54, 0.62, 0.07, M.chair, 0, 0.86, -0.26, g);
  cyl(0.035, 0.035, 0.42, M.metal, 0, 0.25, 0, 8, g); cyl(0.28, 0.3, 0.04, M.metal, 0, 0.04, 0, 5, g);
  return g;
}

function buildDesk(x, z, grand, index, key, label) {
  const g = new THREE.Group(); g.position.set(x, 0, z); root().add(g);
  if (key) registerDrag(g, 'desk', key, label);
  const w = grand ? 3.1 : 2.3, d = grand ? 1.25 : 1.05;
  box(w, 0.07, d, M.deskTop, 0, 0.775, 0, g);
  box(0.07, 0.74, d - 0.1, M.deskLeg, -w / 2 + 0.08, 0.37, 0, g);
  box(0.5, 0.62, d - 0.14, M.deskLeg, w / 2 - 0.3, 0.43, 0, g); [0.3, 0.55].forEach((y) => box(0.3, 0.025, 0.02, M.metal, w / 2 - 0.3, y, -d / 2 + 0.07, g, false)); // drawers
  box(w - 0.2, 0.42, 0.04, M.deskLeg, 0, 0.5, d / 2 - 0.06, g); // modesty panel
  // A Mac on every desk: the person sits behind it, facing the room; walk round the desk (or talk to them) to see their screen.
  const scr = macDesk(g, w, d, grand, index);
  const screenMat = scr.mat;
  cyl(0.045, 0.04, 0.1, M.white, -0.62 + (grand ? 0 : (index % 3 === 1 ? -0.3 : 0)), 0.86, 0.3, 10, g); // mug
  box(0.26, 0.035, 0.34, M.paper, w / 2 - 0.6, 0.83, 0.12, g, false).rotation.y = -0.2; // papers
  if (index % 2 === 0) { cyl(0.08, 0.07, 0.1, M.pot, w / 2 - 0.25, 0.86, 0.3, 10, g); const leaf = new THREE.Mesh(new THREE.IcosahedronGeometry(0.13, 0), M.plant); leaf.position.set(w / 2 - 0.25, 1.0, 0.3); g.add(leaf); }
  else { cyl(0.02, 0.02, 0.34, M.metal, w / 2 - 0.25, 0.98, 0.3, 8, g); box(0.2, 0.05, 0.1, M.glow, w / 2 - 0.33, 1.15, 0.3, g, false); } // desk lamp
  if (grand) { box(0.52, 0.2, 0.04, M.glow, -1.05, 0.93, 0.36, g, false); }
  // Office chair
  const ch = chair(0, -1.16, 0, g);
  if (grand) box(0.6, 0.3, 0.07, M.chair, 0, 1.3, -0.26, ch);
  return screenMat;
}

function plant(x, z, s = 1) {
  const pot = new THREE.Mesh(new THREE.CylinderGeometry(0.26 * s, 0.2 * s, 0.42 * s, 14), M.pot);
  pot.position.set(x, 0.21 * s, z); pot.castShadow = true; root().add(pot);
  [[0, 0.85, 0, 0.42], [0.18, 0.62, 0.1, 0.3], [-0.16, 0.66, -0.08, 0.3]].forEach(([dx, y, dz, r]) => {
    const leaf = new THREE.Mesh(new THREE.IcosahedronGeometry(r * s, 1), M.plant);
    leaf.position.set(x + dx * s, y * s, z + dz * s); leaf.castShadow = true; root().add(leaf);
  });
}

/** Reception and waiting area, pantry, lounge, meeting room, play area: only the ones switched on in Settings. */
function buildSharedAreas() {
  const H = bounds.halfW;
  if (has('pantry')) zone('pantry', 'Pantry', () => buildPantry(H));
  const lx = -H + 9.8;
  if (has('lounge')) zone('lounge', 'Lounge', () => buildLounge(lx));
  if (has('meeting')) zone('meeting', 'Meeting room', () => buildMeeting());
  if (has('play')) zone('play', 'Play area', () => buildPlay(H));
  if (has('reception')) zone('reception', 'Reception', () => buildReception(H));
  if (has('reception')) zone('clients', 'Client lounge', () => buildClientLounge(H));
  if (has('dataroom')) zone('dataroom', 'Data room', () => buildDataRoom(H));
  if ((DATA.zones || []).length) zone('print', 'Print corner', () => { // small things any office needs
    buildPrintStation(9.6, 15.5);
    for (let i = 0; i < 5; i++) box(0.56, 1.9, 0.5, i % 2 ? M.deskLeg : M.wood, 4.4 + i * 0.6, 0.95, 16.5); // lockers
    plant(11.6, 16.4, 1.1);
    cyl(0.22, 0.22, 0.95, M.white, 3.4, 0.48, 15.8, 14); cyl(0.18, 0.18, 0.4, M.window, 3.4, 1.18, 15.8, 14); box(0.08, 0.06, 0.12, M.red, 3.4, 0.92, 15.55, undefined, false); // water cooler
    plant(2.2, 16.3, 0.9);
  });
}

function buildPantry(H) {
  const px = -H + 0.85;
  box(1.0, 0.95, 7.6, M.wood, px, 0.475, 7.6); box(1.1, 0.06, 7.7, M.deskTop, px, 0.98, 7.6);
  rug(4.6, 9.4, px + 1.9, 7.6);
  box(0.9, 1.95, 0.8, M.white, px, 0.975, 2.9); box(0.04, 0.7, 0.05, M.dark, px + 0.47, 1.25, 3.2); // fridge
  box(0.55, 0.62, 0.5, M.dark, px, 1.32, 4.5); box(0.3, 0.06, 0.3, M.glow, px + 0.12, 1.14, 4.5, undefined, false); cyl(0.07, 0.06, 0.13, M.white, px + 0.35, 1.08, 4.85); // coffee machine
  cyl(0.17, 0.2, 0.3, M.white, px, 1.16, 6.0); cyl(0.05, 0.05, 0.08, M.dark, px, 1.35, 6.0); cyl(0.1, 0.1, 0.22, M.pot, px, 1.12, 6.55); cyl(0.07, 0.06, 0.13, M.white, px + 0.32, 1.08, 6.3); // tea
  box(0.6, 0.36, 0.44, M.white, px, 1.19, 7.5); box(0.02, 0.24, 0.3, M.dark, px + 0.31, 1.19, 7.45, undefined, false); // microwave
  [[8.5, 0xe58bb5], [8.9, 0xffb95e], [9.3, 0x7be0a4]].forEach(([z, c]) => cyl(0.12, 0.12, 0.28, new THREE.MeshStandardMaterial({ color: c, roughness: 0.5 }), px, 1.15, z)); // snack jars
  cyl(0.24, 0.14, 0.12, M.white, px, 1.07, 10.1); // fruit bowl
  box(0.46, 1.05, 0.46, M.white, px + 0.05, 0.525, 12.1); cyl(0.19, 0.19, 0.5, M.water, px + 0.05, 1.32, 12.1); // water cooler
  box(1.0, 2.0, 0.85, M.dark, px + 0.05, 1.0, 13.6); box(0.06, 1.3, 0.6, M.glow, px + 0.57, 1.2, 13.6, undefined, false); // snack vending machine
  // A high table to eat at
  cyl(0.7, 0.7, 0.06, M.deskTop, px + 3.0, 1.05, 9.6, 26); cyl(0.06, 0.3, 1.02, M.metal, px + 3.0, 0.52, 9.6, 12);
  [[-0.95, 0], [0.95, 0], [0, 0.95]].forEach(([dx, dz]) => { cyl(0.2, 0.2, 0.06, M.chair, px + 3.0 + dx, 0.72, 9.6 + dz, 14); cyl(0.03, 0.14, 0.7, M.metal, px + 3.0 + dx, 0.35, 9.6 + dz, 8); });
  zoneTag('PANTRY', px + 0.6, 3.4, 7.6, 'room zone');
  SPOTS.coffee = { pos: [px + 1.2, 4.5], face: -Math.PI / 2, label: 'Getting coffee' };
  SPOTS.tea = { pos: [px + 1.2, 6.2], face: -Math.PI / 2, label: 'Making tea' };
  SPOTS.snacks = { pos: [px + 1.2, 8.9], face: -Math.PI / 2, label: 'Grabbing a snack' };
  SPOTS.water = { pos: [px + 1.3, 12.1], face: -Math.PI / 2, label: 'Drinking water' };
}

function buildLounge(lx) {
  rug(8.4, 6.6, lx, 6.4);
  box(6.2, 0.42, 1.0, M.sofa, lx, 0.3, 4.2); box(6.2, 0.75, 0.28, M.sofa, lx, 0.62, 3.62);
  box(0.3, 0.6, 1.0, M.sofa, lx - 3.25, 0.5, 4.2); box(0.3, 0.6, 1.0, M.sofa, lx + 3.25, 0.5, 4.2);
  [-2.4, -0.8, 0.8, 2.4].forEach((dx, i) => box(0.5, 0.34, 0.16, i % 2 ? M.glow : M.white, lx + dx, 0.7, 3.84, undefined, false)); // cushions
  box(2.4, 0.42, 0.9, M.sofa, lx - 0.6, 0.3, 9.2); box(2.4, 0.7, 0.26, M.sofa, lx - 0.6, 0.6, 9.72);
  box(2.2, 0.08, 1.1, M.wood, lx, 0.42, 6.6); box(1.9, 0.38, 0.8, M.deskLeg, lx, 0.2, 6.6);
  box(0.4, 0.03, 0.3, M.paper, lx - 0.5, 0.48, 6.6, undefined, false); cyl(0.045, 0.04, 0.1, M.white, lx + 0.6, 0.51, 6.5, 10);
  box(2.6, 1.9, 0.4, M.wood, lx + 3.3, 0.95, 9.7); // bookshelf
  [[0.7, 1.35], [-0.3, 1.35], [0.2, 0.85], [-0.7, 0.4]].forEach(([dx, y]) => box(0.7, 0.3, 0.3, M.glow, lx + 3.3 + dx * 0.9, y, 9.6, undefined, false));
  cyl(0.03, 0.03, 1.7, M.metal, lx - 3.9, 0.85, 3.6, 8); cyl(0.22, 0.3, 0.34, M.paper, lx - 3.9, 1.8, 3.6, 14); // floor lamp
  plant(lx - 4.5, 8.8, 1.2); plant(lx + 4.7, 3.4, 1.1);
  zoneTag('LOUNGE', lx, 2.5, 3.6, 'room zone');
  const around = [[lx + 4.3, STREET], [lx + 4.3, 5.6]];
  sofaSeats = [-2.4, -1.2, 0, 1.2, 2.4].map((dx) => ({ pos: [lx + dx, 4.35], via: [...around, [lx + dx, 5.6]], pose: 'sit', face: 0 }));
  SPOTS.lounge = { pos: [lx + 1.6, 8.0], via: around, face: Math.PI, label: 'Taking a short break' };
}


/** The print corner: a copier/printer with a scanner lid and an output tray, a paper shredder, a paper rack and a shelf. Lights up while something prints. */
function buildPrintStation(x, z) {
  box(2.4, 0.74, 0.8, M.wood, x, 0.37, z); box(2.4, 0.05, 0.86, M.deskTop, x, 0.77, z); // counter
  const pr = new THREE.Group(); pr.position.set(x - 0.35, 0.8, z); root().add(pr);
  box(0.95, 0.32, 0.62, M.white, 0, 0.16, 0, pr); // body
  box(0.95, 0.07, 0.62, M.dark, 0, 0.355, 0, pr); // scanner lid
  const glass = box(0.8, 0.012, 0.5, M.glass, 0, 0.4, 0, pr, false); glass.material = M.window || M.glass;
  box(0.34, 0.1, 0.05, M.dark, 0.25, 0.27, 0.33, pr, false).rotation.x = -0.5; // control panel
  const led = new THREE.MeshStandardMaterial({ color: 0x22c55e, emissive: 0x22c55e, emissiveIntensity: 0.15 });
  box(0.05, 0.03, 0.01, led, 0.37, 0.3, 0.355, pr, false);
  box(0.62, 0.02, 0.34, M.paper, -0.1, 0.2, 0.42, pr, false); // output tray
  const sheet = box(0.26, 0.006, 0.34, M.paper, -0.1, 0.215, 0.3, pr, false); sheet.visible = false; // the sheet that slides out
  const stack = box(0.24, 0.04, 0.33, M.paper, 0.05, 0.225, 0.42, pr, false);
  stack.scale.y = 0.2;
  box(0.9, 0.05, 0.5, M.dark, -0.2, 0.025, -0.05, pr, false); // paper cassette
  // paper shredder, with a bin
  box(0.5, 0.07, 0.3, M.dark, x + 0.65, 0.82, z, undefined, false); cyl(0.2, 0.17, 0.32, M.dark, x + 0.65, 0.97, z, 14); box(0.26, 0.012, 0.03, M.glow, x + 0.65, 1.14, z - 0.02, undefined, false);
  // reams of paper and a tray of documents on the counter
  for (let i = 0; i < 3; i++) box(0.34, 0.06, 0.24, M.paper, x + 0.98, 0.83 + i * 0.062, z + 0.1, undefined, false);
  // shelf on the wall with binders, and a sign
  box(2.3, 0.05, 0.3, M.wood, x, 1.65, z + 0.35, undefined, false);
  ['#2563eb', '#16a34a', '#e11d48', '#f59e0b', '#7c3aed'].forEach((c, i) => box(0.11, 0.34, 0.22, new THREE.MeshStandardMaterial({ color: c, roughness: 0.7 }), x - 0.9 + i * 0.16, 1.84, z + 0.35, undefined, false));
  zoneTag('PRINT & SCAN', x, 2.4, z, 'room zone');
  printer = { led, sheet, stack, until: 0, shown: 0 };
  SPOTS.printer = { pos: [x - 0.3, z - 1.05], face: 0, label: 'At the printer' };
}

function buildMeeting() {
  const m0 = -3.2, m1 = 7.4, mz0 = 3.4, mz1 = 11.2, mcx = (m0 + m1) / 2, mcz = 7.4;
  const tint = new THREE.Mesh(new THREE.PlaneGeometry(m1 - m0 - 0.2, mz1 - mz0 - 0.2), M.tint);
  tint.rotation.x = -Math.PI / 2; tint.position.set(mcx, 0.045, (mz0 + mz1) / 2); tint.receiveShadow = true; root().add(tint);
  const mdoor = m0 + 1.7;
  MARKS.meeting = [mdoor, mz0 - 0.8];
  glassWall(m0, mz0, mdoor - 1.1, mz0); glassWall(mdoor + 1.1, mz0, m1, mz0);
  glassWall(m0, mz0, m0, mz1); glassWall(m1, mz0, m1, mz1); glassWall(m0, mz1, m1, mz1);
  box(5.0, 0.08, 1.7, M.deskTop, mcx + 0.4, 0.78, mcz); box(4.2, 0.74, 0.5, M.deskLeg, mcx + 0.4, 0.37, mcz);
  cyl(0.16, 0.2, 0.08, M.dark, mcx + 0.4, 0.86, mcz, 14); // conference speaker
  const chairs = [];
  [-1.5, 0, 1.5].forEach((dx) => [[-1.45, 0], [1.45, Math.PI]].forEach(([dz, face]) => { chair(mcx + 0.4 + dx, mcz + dz, face); chairs.push({ x: mcx + 0.4 + dx, z: mcz + dz, face }); }));
  // The TV on the far wall: a video meeting when people are in the room, today's numbers otherwise. A camera sits on top.
  box(0.1, 1.75, 3.0, M.dark, m0 + 0.16, 1.65, mcz + 0.4);
  panel('tv', 2.84, 1.6, 1024, m0 + 0.23, 1.65, mcz + 0.4, Math.PI / 2);
  box(0.1, 0.08, 0.34, M.dark, m0 + 0.2, 2.58, mcz + 0.4, undefined, false); cyl(0.03, 0.03, 0.03, M.glow, m0 + 0.26, 2.58, mcz + 0.4, 10).rotation.z = Math.PI / 2;
  box(0.06, 1.2, 2.2, M.paper, m1 - 0.12, 1.5, mcz - 0.4, undefined, false); // whiteboard
  plant(m1 - 0.7, mz1 - 0.7, 1.0);
  zoneTag('MEETING ROOM', mcx, 3.2, mz0, 'room zone');
  const inVia = (z) => [[mdoor, STREET + 1.2], [mdoor, mz0 + 1.0], [mdoor, z]];
  callSpots.meeting = [[mcx + 3.6, mcz - 1.0], [mcx + 3.6, mcz + 1.0], [mcx - 2.6, mcz - 2.6], [mcx - 1.0, mcz + 2.9], [mcx + 1.2, mcz + 2.9], [mcx + 3.0, mcz + 2.9], [mcx + 1.2, mcz - 2.9], [mcx + 3.0, mcz - 2.9]]
    .map(([x, z]) => ({ pos: [x, z], via: [...inVia(z < mcz ? mcz - 2.2 : mcz + 2.2), [x, z < mcz ? mcz - 2.2 : mcz + 2.2]], face: Math.atan2(m0 - x, (mcz + 0.4) - z), meeting: true }));
  SPOTS.meeting = { seats: chairs.map((c) => ({ pos: [c.x, c.z], via: [[mdoor, STREET + 1.2], [mdoor, mz0 + 1.0], [mdoor, c.z < mcz ? mcz - 2.2 : mcz + 2.2], [c.x, c.z < mcz ? mcz - 2.2 : mcz + 2.2]], pose: 'sit', face: c.face, meeting: true })), label: 'In a video meeting' };
}

function buildPlay(H) {
  const gx = H - 5.4;
  rug(9.6, 10.8, gx, 8.2, M.rug);
  box(2.74, 0.07, 1.52, M.play, gx, 0.78, 5.6); box(2.74, 0.075, 0.03, M.white, gx, 0.785, 5.6, undefined, false); box(0.03, 0.17, 1.66, M.white, gx, 0.9, 5.6);
  [[-1.1, -0.55], [1.1, -0.55], [-1.1, 0.55], [1.1, 0.55]].forEach(([dx, dz]) => box(0.07, 0.76, 0.07, M.deskLeg, gx + dx, 0.38, 5.6 + dz));
  SPOTS.tabletennis = { seats: [{ pos: [gx - 2.2, 5.6], face: Math.PI / 2, pose: 'play' }, { pos: [gx + 2.2, 5.6], face: -Math.PI / 2, pose: 'play' }], label: 'Playing table tennis' };
  box(1.5, 0.34, 0.86, M.wood, gx - 1.6, 0.86, 10.0); box(1.4, 0.02, 0.76, new THREE.MeshStandardMaterial({ color: 0x2f9e66 }), gx - 1.6, 1.04, 10.0, undefined, false);
  [-0.45, -0.15, 0.15, 0.45].forEach((dx) => { const rod = cyl(0.018, 0.018, 1.2, M.metal, gx - 1.6 + dx, 1.12, 10.0, 8); rod.rotation.x = Math.PI / 2; });
  [[-0.65, -0.35], [0.65, -0.35], [-0.65, 0.35], [0.65, 0.35]].forEach(([dx, dz]) => box(0.08, 0.7, 0.08, M.deskLeg, gx - 1.6 + dx, 0.35, 10.0 + dz));
  SPOTS.foosball = { seats: [{ pos: [gx - 1.6, 8.95], face: 0, pose: 'play' }, { pos: [gx - 1.6, 11.05], face: Math.PI, pose: 'play' }], label: 'Playing foosball' };
  [[2.2, 9.2, 0xffb95e], [3.3, 10.6, 0xe58bb5], [1.9, 11.6, 0x7be0a4]].forEach(([dx, z, c]) => {
    const bag = new THREE.Mesh(new THREE.SphereGeometry(0.62, 18, 14), new THREE.MeshStandardMaterial({ color: c, roughness: 0.9 }));
    bag.scale.y = 0.6; bag.position.set(gx + dx, 0.36, z); bag.castShadow = true; root().add(bag);
  });
  plant(H - 1.0, 3.2, 1.2);
  zoneTag('PLAY AREA', gx, 2.5, 3.6, 'room zone');
}

/** The data room: server racks and shelves of files. Everything the team collects is kept here (open it from the menu). */
function buildDataRoom(H) {
  const x0 = H - 7.4, x1 = H - 0.5, z0 = 14.3, z1 = 18.6, cx = (x0 + x1) / 2;
  const tint = new THREE.Mesh(new THREE.PlaneGeometry(x1 - x0 - 0.2, z1 - z0 - 0.2), M.tint);
  tint.rotation.x = -Math.PI / 2; tint.position.set(cx, 0.045, (z0 + z1) / 2); tint.receiveShadow = true; root().add(tint);
  const door = x0 + 1.5;
  glassWall(x0, z0, door - 1.0, z0); glassWall(door + 1.0, z0, x1, z0);
  slidingDoor(door, z0, 2.0, 'x', { locked: !DATA.dcOpen, kind: 'datacenter', auto: true });
  MARKS.dcdoor = [door, z0 - 1.0]; MARKS.dcin = [door, z0 + 1.2]; glassWall(x0, z0, x0, z1); glassWall(x1, z0, x1, z1); glassWall(x0, z1, x1, z1);
  for (let i = 0; i < 4; i++) { // server racks with status lights
    const rx = x0 + 2.9 + i * 1.05;
    box(0.9, 2.1, 0.8, M.dark, rx, 1.05, z1 - 0.7);
    for (let k = 0; k < 6; k++) box(0.7, 0.05, 0.02, k % 3 === i % 3 ? M.glow : M.metal, rx, 0.4 + k * 0.3, z1 - 1.11, undefined, false);
  }
  box(0.5, 1.9, 2.6, M.wood, x1 - 0.45, 0.95, z0 + 1.7); // shelves of file boxes
  [0.45, 0.95, 1.45].forEach((y, r) => [-0.8, 0, 0.8].forEach((dz, c) => box(0.36, 0.34, 0.6, (r + c) % 2 ? M.paper : M.glow, x1 - 0.55, y + 0.1, z0 + 1.7 + dz, undefined, false)));
  box(1.5, 0.07, 0.7, M.deskTop, x0 + 0.9, 0.95, z1 - 1.3); box(0.07, 0.95, 0.6, M.deskLeg, x0 + 0.3, 0.47, z1 - 1.3); box(0.07, 0.95, 0.6, M.deskLeg, x0 + 1.5, 0.47, z1 - 1.3); // standing desk
  panel('data', 2.2, 1.24, 640, x0 + 0.08, 1.9, z0 + 2.1, Math.PI / 2);
  zoneTag('DATA ROOM', cx, 3.2, z0, 'room zone');
  SPOTS.dataroom = { pos: [x0 + 1.5, z1 - 2.0], via: [[H - 9.7, STREET + 1.2], [H - 9.7, 13.9], [door, 13.9], [door, z0 + 0.9]], face: 0, label: 'Filing in the data room' };
}

function buildReception(H) {
  const rx = -9.4, rz = 14.3;
  // Backdrop wall with the company name, the desk in front of it, the receptionist between them.
  box(6.4, 2.9, 0.24, M.wall, rx, 1.45, rz - 2.05);
  panel('sign', 6.0, 2.3, 1024, rx, 1.62, rz - 1.92);
  box(6.4, 0.08, 0.3, M.glow, rx, 2.92, rz - 2.05, undefined, false);
  box(4.0, 1.08, 0.7, M.wood, rx, 0.54, rz); box(4.2, 0.07, 0.95, M.deskTop, rx, 1.11, rz); box(3.6, 0.08, 0.04, M.glow, rx, 0.72, rz + 0.37, undefined, false);
  box(0.7, 1.08, 1.5, M.wood, rx - 1.75, 0.54, rz - 0.75); box(0.8, 0.07, 1.6, M.deskTop, rx - 1.75, 1.11, rz - 0.75); // side wing
  const screenMat = new THREE.MeshStandardMaterial({ roughness: 0.4, emissiveIntensity: 0.3 });
  box(0.6, 0.38, 0.03, M.dark, rx + 0.3, 1.42, rz + 0.1); box(0.44, 0.2, 0.01, screenMat, rx + 0.3, 1.42, rz + 0.12, undefined, false); cyl(0.025, 0.025, 0.14, M.metal, rx + 0.3, 1.2, rz + 0.1, 8);
  box(0.2, 0.06, 0.14, M.dark, rx - 0.7, 1.18, rz - 0.1, undefined, false); // desk phone
  cyl(0.09, 0.06, 0.22, M.white, rx + 1.5, 1.26, rz + 0.1, 10); const fl = new THREE.Mesh(new THREE.IcosahedronGeometry(0.16, 0), new THREE.MeshStandardMaterial({ color: 0xe58bb5 })); fl.position.set(rx + 1.5, 1.5, rz + 0.1); root().add(fl); // flowers
  chair(rx + 0.3, rz - 0.95, 0);
  receptionSeat = { seat: [rx + 0.3, rz - 0.95], screen: screenMat, home: [[rx + 4.6, STREET], [rx + 4.6, rz - 0.95]] };
  zoneTag('RECEPTION', rx, 3.3, rz - 2.0, 'room zone');
  SPOTS.reception = { pos: [rx + 0.9, rz + 1.25], via: [[rx + 4.6, STREET], [rx + 4.6, rz + 1.25]], face: Math.PI, label: 'At reception' };

  // Clients now wait in the big lounge at the front (buildClientLounge); a welcome plant stays here.
  plant(rx + 4.2, rz - 1.6, 1.15); plant(rx - 3.6, rz + 0.9, 1.2);
  MARKS.reception = [rx + 0.9, rz + 1.6];
}

// ---------------------------------------------------------------- characters

/** Twelve looks: gender cue, hair, beard (1 full, 2 moustache), glasses and what they wear. Looks 0-6 keep their old hair. */
const LOOKS = [
  { fem: 0, hair: 'short', beard: 0, glasses: 0, outfit: 'shirt' },
  { fem: 1, hair: 'bun', beard: 0, glasses: 0, outfit: 'shirt' },
  { fem: 0, hair: 'short', beard: 0, glasses: 1, outfit: 'shirt' },
  { fem: 1, hair: 'long', beard: 0, glasses: 0, outfit: 'shirt' },
  { fem: 0, hair: 'short', beard: 1, glasses: 0, outfit: 'kurta' },
  { fem: 1, hair: 'bun', beard: 0, glasses: 0, outfit: 'kurta' },
  { fem: 0, hair: 'side', beard: 0, glasses: 1, outfit: 'blazer' },
  { fem: 0, hair: 'bald', beard: 2, glasses: 0, outfit: 'polo' },
  { fem: 1, hair: 'bob', beard: 0, glasses: 0, outfit: 'blazer' },
  { fem: 1, hair: 'pony', beard: 0, glasses: 0, outfit: 'shirt' },
  { fem: 0, hair: 'turban', beard: 1, glasses: 0, outfit: 'shirt' },
  { fem: 1, hair: 'curly', beard: 0, glasses: 1, outfit: 'kurta' },
];
const lookOf = (look) => LOOKS[((look % LOOKS.length) + LOOKS.length) % LOOKS.length];
const SHOES = [0x14161c, 0x2a1d16, 0xe9edf5, 0x14161c];

/**
 * A jointed character: hips, knees, shoulders and elbows bend, so sitting, typing and walking look natural.
 * Everyone is a little different: height, build, skin, hair, clothes, shoes, a watch, an ID badge on a lanyard.
 * opts: color (clothes), look (0-11), index, you (Director: jacket and tie), headset (receptionist).
 */
function makeCharacter(opts) {
  const look = opts.look || 0, idx = opts.index || 0;
  const av = opts.av || {};
  const spec = Object.assign({}, lookOf(look));
  ['fem', 'hair', 'beard', 'glasses', 'outfit'].forEach((k) => { if (av[k] !== undefined && av[k] !== null) spec[k] = (k === 'hair' || k === 'outfit') ? av[k] : +av[k]; });
  const fem = !!spec.fem;
  const g = new THREE.Group();
  const base = new THREE.Color(opts.you ? 0x1b2440 : (av.color || opts.color));
  const shirt = new THREE.MeshStandardMaterial({ color: base, roughness: opts.you ? 0.55 : 0.7 }); // the Director: suit sleeves
  const skin = new THREE.MeshStandardMaterial({ color: SKIN[Number.isInteger(av.skin) ? av.skin % SKIN.length : (look + idx) % SKIN.length], roughness: 0.8 });
  const hairColor = HAIR[Number.isInteger(av.hair_color) ? av.hair_color % HAIR.length : (look * 3 + idx) % HAIR.length];
  const grey = !Number.isInteger(av.hair_color) && spec.beard && idx % 4 === 1; // some of the men have a touch of grey
  const hair = new THREE.MeshStandardMaterial({ color: grey ? 0x6b6e76 : hairColor, roughness: 0.9 });
  const lower0 = fem && spec.outfit !== 'kurta' ? new THREE.MeshStandardMaterial({ color: 0x232b47, roughness: 0.7 }) : (spec.outfit === 'kurta' ? new THREE.MeshStandardMaterial({ color: idx % 2 ? 0xe9e4d6 : 0x2b3350, roughness: 0.75 }) : M.trousers);
  const lower = opts.you ? new THREE.MeshStandardMaterial({ color: 0x1b2440, roughness: 0.55 }) : Number.isInteger(av.trousers) ? new THREE.MeshStandardMaterial({ color: TROUSERS[av.trousers % TROUSERS.length], roughness: 0.7 }) : lower0;
  const shoe = opts.you ? new THREE.MeshStandardMaterial({ color: 0x0a0a0d, roughness: 0.2, metalness: 0.3 }) : new THREE.MeshStandardMaterial({ color: SHOES[Number.isInteger(av.shoes) ? av.shoes % SHOES.length : (idx + look) % SHOES.length], roughness: 0.6 });
  const part = (geo, m, x, y, z, parent) => { const p = new THREE.Mesh(geo, m); p.position.set(x, y, z); p.castShadow = true; (parent || g).add(p); return p; };
  const sh = fem ? 0.2 : 0.235; // half shoulder width

  const body = new THREE.Group(); g.add(body); // everything above the hips
  const hips = part(new THREE.CylinderGeometry(0.17, 0.165, 0.2, 14), lower, 0, 0.98, 0, body); hips.scale.z = 0.72;
  if (fem && spec.outfit !== 'kurta') { const skirt = part(new THREE.CylinderGeometry(0.175, 0.25, 0.4, 16), lower, 0, 0.8, 0, body); skirt.scale.z = 0.8; g.userData.skirt = skirt; }
  if (spec.outfit === 'kurta') { const tunic = part(new THREE.CylinderGeometry(0.19, 0.27, 0.46, 18), shirt, 0, 0.8, 0, body); tunic.scale.z = 0.8; g.userData.skirt = tunic; }
  const chest = part(new THREE.CylinderGeometry(sh - 0.02, 0.165, 0.46, 16), opts.you ? M.paper : shirt, 0, 1.31, 0, body); chest.scale.z = 0.66; // the Director: white shirt under the jacket
  part(new THREE.SphereGeometry(0.075, 12, 10), shirt, -sh, 1.5, 0, body); part(new THREE.SphereGeometry(0.075, 12, 10), shirt, sh, 1.5, 0, body);
  if (spec.outfit === 'kurta') { part(new THREE.CylinderGeometry(0.07, 0.075, 0.05, 12), shirt, 0, 1.56, 0, body); part(new THREE.BoxGeometry(0.02, 0.3, 0.012), M.paper, 0, 1.38, 0.112, body).castShadow = false; } // mandarin collar and a button strip
  else if (spec.outfit === 'polo') { part(new THREE.BoxGeometry(0.2, 0.04, 0.15), shirt, 0, 1.555, 0.01, body).castShadow = false; part(new THREE.BoxGeometry(0.03, 0.14, 0.01), M.paper, 0, 1.48, 0.112, body).castShadow = false; }
  else part(new THREE.BoxGeometry(0.2, 0.05, 0.16), M.paper, 0, 1.555, 0.01, body).castShadow = false; // collar
  if (opts.you || spec.outfit === 'blazer') { // a jacket (the Director also wears a tie)
    const jc = opts.you ? 0x1b2440 : new THREE.Color(base).multiplyScalar(0.45).getHex();
    const jacketMat = new THREE.MeshStandardMaterial({ color: jc, roughness: 0.6, side: THREE.DoubleSide });
    const j = part(new THREE.CylinderGeometry(sh, 0.185, 0.5, 16, 1, true, Math.PI * 0.12, Math.PI * 1.76), jacketMat, 0, 1.3, 0, body); j.scale.z = 0.72;
    if (opts.you) { // tie, lapels, pocket square, buttons
      const tie = new THREE.MeshStandardMaterial({ color: 0x7a1f2b, roughness: 0.45 });
      if (!fem) { part(new THREE.BoxGeometry(0.05, 0.03, 0.03), tie, 0, 1.53, 0.12, body); const t2 = part(new THREE.CylinderGeometry(0.03, 0.012, 0.32, 4), tie, 0, 1.36, 0.128, body); t2.rotation.y = Math.PI / 4; t2.scale.z = 0.35; }
      else part(new THREE.SphereGeometry(0.018, 8, 8), M.gold, 0, 1.5, 0.125, body); // a brooch
      const jl = new THREE.MeshStandardMaterial({ color: 0x151c33, roughness: 0.5 });
      [-1, 1].forEach((s2) => { const lap = part(new THREE.BoxGeometry(0.05, 0.26, 0.012), jl, s2 * 0.06, 1.42, 0.13, body); lap.rotation.z = s2 * 0.32; lap.castShadow = false; });
      part(new THREE.BoxGeometry(0.05, 0.02, 0.01), M.paper, -0.11, 1.43, 0.128, body).castShadow = false;
      [1.24, 1.16].forEach((y) => part(new THREE.SphereGeometry(0.009, 6, 6), M.dark, 0.035, y, 0.13, body));
    }
    g.userData.jacket = jacketMat;
  }
  if (!opts.you && !opts.visitor && av.badge !== false && av.badge !== 0) { // ID badge on a lanyard
    const lan = new THREE.MeshStandardMaterial({ color: 0x2563eb, roughness: 0.6 });
    [-1, 1].forEach((s) => { const strap = part(new THREE.BoxGeometry(0.014, 0.3, 0.01), lan, s * 0.06, 1.42, 0.118, body); strap.rotation.z = -s * 0.2; strap.castShadow = false; });
    part(new THREE.BoxGeometry(0.075, 0.1, 0.008), M.paper, 0, 1.24, 0.125, body).castShadow = false;
  }
  part(new THREE.CylinderGeometry(0.055, 0.065, 0.1, 10), skin, 0, 1.6, 0, body);

  const headG = new THREE.Group(); headG.position.set(0, 1.78, 0); body.add(headG);
  const skull = part(new THREE.SphereGeometry(0.165, 24, 20), skin, 0, 0, 0, headG); skull.scale.set(0.95, 1.1, 1.0);
  part(new THREE.SphereGeometry(0.03, 8, 8), skin, -0.158, -0.01, 0, headG); part(new THREE.SphereGeometry(0.03, 8, 8), skin, 0.158, -0.01, 0, headG); // ears
  part(new THREE.ConeGeometry(0.022, 0.05, 8), skin, 0, -0.025, 0.165, headG).rotation.x = Math.PI / 2; // nose
  const white = new THREE.MeshBasicMaterial({ color: 0xf4f6fa }), pupil = new THREE.MeshBasicMaterial({ color: 0x14161c });
  const eyes = [];
  [-0.058, 0.058].forEach((x) => {
    const eg = new THREE.Group(); eg.position.set(x, 0.02, 0.147); headG.add(eg); eyes.push(eg);
    const w = part(new THREE.SphereGeometry(0.024, 10, 8), white, 0, 0, 0, eg); w.scale.set(1.15, 0.8, 0.6); w.castShadow = false;
    part(new THREE.SphereGeometry(0.014, 8, 8), pupil, 0, 0, 0.008, eg).castShadow = false;
    const brow = part(new THREE.BoxGeometry(0.05, fem ? 0.007 : 0.012, 0.01), hair, 0, 0.04, 0.008, eg); brow.castShadow = false; brow.rotation.z = x < 0 ? -0.08 : 0.08;
  });
  const mouthZ = spec.beard === 1 ? 0.172 : 0.148;
  const smile = part(new THREE.TorusGeometry(0.03, 0.006, 6, 14, Math.PI), new THREE.MeshBasicMaterial({ color: fem ? 0xa8434f : 0x8a4a3c }), 0, -0.06, mouthZ, headG);
  smile.rotation.z = Math.PI; smile.castShadow = false;
  if (!fem && !spec.beard && idx % 3 === 0) { const st = part(new THREE.BoxGeometry(0.16, 0.05, 0.02), hair, 0, -0.1, 0.12, headG); st.castShadow = false; st.material = new THREE.MeshStandardMaterial({ color: hairColor, roughness: 1, transparent: true, opacity: 0.35 }); } // evening stubble
  if (fem && look % 3 === 0) { const b = part(new THREE.CircleGeometry(0.012, 10), new THREE.MeshBasicMaterial({ color: 0xc23a4a }), 0, 0.085, 0.156, headG); b.castShadow = false; } // bindi
  if (spec.beard === 1) { const beard = part(new THREE.SphereGeometry(0.17, 22, 14, 0, Math.PI * 2, Math.PI * 0.52, Math.PI * 0.42), hair, 0, 0.0, 0.0, headG); beard.scale.set(0.97, 1.1, 1.03); }
  if (spec.beard === 2) part(new THREE.BoxGeometry(0.11, 0.022, 0.03), hair, 0, -0.045, 0.158, headG).castShadow = false;

  const cap = (r = 0.176) => { const c = part(new THREE.SphereGeometry(r, 24, 16, 0, Math.PI * 2, 0, Math.PI * 0.5), hair, 0, 0.022, -0.012, headG); c.scale.set(0.97, 1.1, 1.03); c.rotation.x = -0.24; return c; };
  switch (spec.hair) {
    case 'short': cap(); part(new THREE.BoxGeometry(0.2, 0.04, 0.05), hair, 0.03, 0.13, 0.13, headG).rotation.z = -0.15; break;
    case 'side': cap(); { const s = part(new THREE.BoxGeometry(0.22, 0.05, 0.1), hair, -0.03, 0.15, 0.09, headG); s.rotation.z = 0.2; } break;
    case 'bald': [-1, 1].forEach((s) => { const t = part(new THREE.SphereGeometry(0.06, 10, 8), hair, s * 0.15, 0.0, -0.05, headG); t.scale.set(0.6, 1, 1); }); break;
    case 'bun': cap(); part(new THREE.SphereGeometry(0.075, 12, 10), hair, 0, 0.19, -0.1, headG); part(new THREE.BoxGeometry(0.3, 0.12, 0.08), hair, 0, 0.04, -0.14, headG); break;
    case 'long': { cap(); const back = part(new THREE.BoxGeometry(0.3, 0.42, 0.1), hair, 0, -0.12, -0.13, headG); back.rotation.x = 0.08; [-0.15, 0.15].forEach((x) => part(new THREE.BoxGeometry(0.05, 0.3, 0.12), hair, x, -0.08, -0.03, headG)); break; }
    case 'bob': { cap(); part(new THREE.BoxGeometry(0.33, 0.24, 0.1), hair, 0, -0.04, -0.13, headG); [-0.16, 0.16].forEach((x) => part(new THREE.BoxGeometry(0.05, 0.22, 0.14), hair, x, -0.03, -0.02, headG)); part(new THREE.BoxGeometry(0.22, 0.04, 0.05), hair, 0.02, 0.13, 0.13, headG).rotation.z = 0.1; break; }
    case 'pony': { cap(); part(new THREE.BoxGeometry(0.3, 0.1, 0.08), hair, 0, 0.05, -0.14, headG); const tail = part(new THREE.CapsuleGeometry(0.035, 0.28, 4, 8), hair, 0, -0.08, -0.22, headG); tail.rotation.x = -0.3; part(new THREE.SphereGeometry(0.03, 8, 8), new THREE.MeshStandardMaterial({ color: 0xc23a4a }), 0, 0.06, -0.19, headG); break; }
    case 'curly': { cap(0.172); for (let i = 0; i < 14; i++) { const a = (i / 14) * Math.PI * 2, r = 0.15; part(new THREE.SphereGeometry(0.055, 8, 8), hair, Math.sin(a) * r, 0.1 + (i % 2) * 0.04, Math.cos(a) * r * 0.9 - 0.02, headG); } part(new THREE.SphereGeometry(0.07, 8, 8), hair, 0, 0.2, 0, headG); break; }
    case 'turban': { const tm = new THREE.MeshStandardMaterial({ color: idx % 2 ? 0x1f3a6e : 0xe9ecf3, roughness: 0.85 }); const t = part(new THREE.SphereGeometry(0.2, 22, 16, 0, Math.PI * 2, 0, Math.PI * 0.62), tm, 0, 0.03, -0.01, headG); t.scale.set(1.0, 1.05, 1.08); [0.02, 0.09, 0.15].forEach((y, i) => { const band = part(new THREE.TorusGeometry(0.19 - i * 0.025, 0.018, 6, 24), tm, 0, y, -0.01, headG); band.rotation.x = Math.PI / 2 - 0.2 + i * 0.1; band.scale.set(1, 1.08, 1); }); break; }
  }
  if (spec.glasses) {
    const rim = new THREE.MeshStandardMaterial({ color: 0x10131c, roughness: 0.4 });
    [-0.058, 0.058].forEach((x) => part(new THREE.TorusGeometry(0.036, 0.008, 6, 16), rim, x, 0.02, 0.158, headG));
    part(new THREE.BoxGeometry(0.04, 0.008, 0.008), rim, 0, 0.022, 0.16, headG);
  }
  if (opts.headset) { part(new THREE.TorusGeometry(0.17, 0.012, 6, 18, Math.PI), M.dark, 0, 0.03, 0, headG); part(new THREE.BoxGeometry(0.03, 0.07, 0.05), M.dark, 0.168, -0.01, 0, headG); const mic = part(new THREE.BoxGeometry(0.012, 0.012, 0.12), M.dark, 0.16, -0.07, 0.07, headG); mic.rotation.x = 0.4; }

  // Arms: shoulder -> elbow -> hand
  const arm = (x, left) => {
    const upper = new THREE.Group(); upper.position.set(x, 1.5, 0); body.add(upper);
    part(new THREE.CapsuleGeometry(0.052, 0.2, 5, 10), shirt, 0, -0.14, 0, upper);
    const fore = new THREE.Group(); fore.position.set(0, -0.29, 0); upper.add(fore);
    part(new THREE.CapsuleGeometry(0.045, 0.18, 5, 10), (fem || spec.outfit === 'polo') && !opts.you ? skin : shirt, 0, -0.12, 0, fore);
    part(new THREE.SphereGeometry(0.048, 10, 8), skin, 0, -0.27, 0, fore);
    if (left && (av.watch === undefined || av.watch === null ? idx % 2 === 0 : !!av.watch)) { const w = part(new THREE.CylinderGeometry(0.05, 0.05, 0.025, 12), M.metal, 0, -0.21, 0, fore); w.castShadow = false; } // wristwatch
    return { upper, fore };
  };
  const armL = arm(-sh - 0.035, true), armR = arm(sh + 0.035, false);
  // Legs: hip -> knee -> foot
  const leg = (x) => {
    const thigh = new THREE.Group(); thigh.position.set(x, 0.94, 0); g.add(thigh);
    part(new THREE.CapsuleGeometry(0.078, 0.3, 5, 10), lower, 0, -0.21, 0, thigh);
    const shin = new THREE.Group(); shin.position.set(0, -0.44, 0); thigh.add(shin);
    part(new THREE.CapsuleGeometry(0.06, 0.3, 5, 10), fem && spec.outfit !== 'kurta' ? skin : lower, 0, -0.2, 0, shin);
    part(new THREE.BoxGeometry(0.11, 0.07, 0.25), shoe, 0, -0.44, 0.05, shin);
    return { thigh, shin };
  };
  const legL = leg(-0.095), legR = leg(0.095);

  const ring = new THREE.Mesh(new THREE.RingGeometry(0.55, 0.66, 48), M.ring);
  ring.rotation.x = -Math.PI / 2; ring.position.y = 0.06; ring.visible = false; g.add(ring);
  // Nobody is exactly the same size or build.
  const hs = 1.2 * (0.95 + ((idx * 7 + look * 5) % 11) * 0.011) * (fem ? 0.97 : 1), ws = 1.2 * (0.95 + ((idx * 5 + look * 3) % 9) * 0.014);
  const hm = av.height ? +av.height : 1; g.scale.set(ws * hm, hs * hm, ws * hm);
  return { g, body, head: headG, armL, armR, legL, legR, ring, shirt, eyes, blink: Math.random() * 4 };
}

/** A little name card standing on the employee's desk, facing the walkway. */
function nameplate(x, z, name, title) {
  const cv = document.createElement('canvas'); cv.width = 512; cv.height = 150;
  const g = cv.getContext('2d');
  g.fillStyle = '#f4f7fd'; g.fillRect(0, 0, 512, 150); g.fillStyle = '#2563eb'; g.fillRect(0, 0, 512, 12);
  g.fillStyle = '#0e1a30'; g.font = '700 54px system-ui, sans-serif'; g.textBaseline = 'middle';
  let t = String(name); while (g.measureText(t).width > 470 && t.length > 4) t = t.slice(0, -1);
  g.fillText(t, 20, 66); g.fillStyle = '#64728c'; g.font = '500 32px system-ui, sans-serif';
  let u = String(title || ''); while (g.measureText(u).width > 470 && u.length > 4) u = u.slice(0, -1);
  g.fillText(u, 20, 115);
  const tex = new THREE.CanvasTexture(cv); tex.colorSpace = THREE.SRGBColorSpace;
  const m = new THREE.Mesh(new THREE.PlaneGeometry(0.4, 0.117), new THREE.MeshBasicMaterial({ map: tex }));
  m.position.set(x, 0.86, z); m.rotation.x = -0.35; root().add(m);
  box(0.4, 0.025, 0.1, M.metal, x, 0.8, z - 0.01, undefined, false);
}

function addPerson(a, index) {
  const atFront = a.reception && receptionSeat;
  if (a.reception && !receptionSeat) return; // the reception area is switched off: no front desk to sit at
  const room = atFront ? null : (rooms.find((r) => r.o.id === a.dept) || rooms[0]);
  buildLevel = room ? room.level : 0;
  const slot = atFront ? receptionSeat : (room.seats.find((s) => !s.taken) || room.seats[0]);
  slot.taken = true;
  if (slot.desk && !a.reception) nameplate(slot.desk[0] + 0.55, slot.desk[1] + 0.3, a.name, a.title);
  const look = Number.isInteger(a.look) ? a.look : index;
  const c = makeCharacter({ color: a.color, look, index: a.id || index, you: a.you, headset: !!a.reception, av: a.avatar || undefined });
  c.g.position.set(slot.seat[0], 0, slot.seat[1]);
  c.g.userData.agentId = a.id;
  root().add(c.g);

  const nameTag = document.createElement('div'); nameTag.className = 'tag name' + (a.you ? ' you' : '');
  const dot = document.createElement('i'); dot.className = 'state';
  const nm = document.createElement('span'); nm.textContent = a.name;
  const kind = document.createElement('em'); kind.textContent = a.you ? 'You' : a.type === 'ai' ? 'AI' : '';
  nameTag.append(dot, nm); if (kind.textContent) nameTag.append(kind);
  nameTag.dataset.i = (a.name || '?').trim().charAt(0).toUpperCase(); nameTag.title = a.name + (a.title ? ', ' + a.title : '');
  labels.appendChild(nameTag);
  const say = document.createElement('div'); say.className = 'tag say'; say.hidden = true; labels.appendChild(say);

  const p = Object.assign(c, { a, room, slot, nameTag, dot, say, mode: 'sit', path: [], wait: 8 + Math.random() * 22, t: Math.random() * 10, sofa: index, at: null, goal: null, doing: '', level: buildLevel, homeLevel: buildLevel });
  slot.person = p;
  people.set(a.id, p);
  pose(p, 'sit');
  refreshPerson(p);
}

/** Merges a posed character into one mesh per material (for people who only sit or stand still). */
function bake(c) {
  c.g.updateMatrixWorld(true);
  const inv = new THREE.Matrix4().copy(c.g.matrixWorld).invert(), rel = new THREE.Matrix4();
  const byMat = new Map();
  c.g.traverse((m) => {
    if (!m.isMesh || m === c.ring || !m.visible) return;
    const geo = m.geometry.index ? m.geometry.toNonIndexed() : m.geometry.clone();
    geo.applyMatrix4(rel.multiplyMatrices(inv, m.matrixWorld));
    if (!byMat.has(m.material)) byMat.set(m.material, []);
    byMat.get(m.material).push(geo);
  });
  const out = new THREE.Group(); out.position.copy(c.g.position); out.rotation.copy(c.g.rotation); out.scale.copy(c.g.scale);
  byMat.forEach((geos, mat) => {
    let n = 0; geos.forEach((g) => { n += g.attributes.position.count; });
    const pos = new Float32Array(n * 3), nor = new Float32Array(n * 3), uv = new Float32Array(n * 2);
    let o = 0;
    geos.forEach((g) => { pos.set(g.attributes.position.array, o * 3); if (g.attributes.normal) nor.set(g.attributes.normal.array, o * 3); if (g.attributes.uv) uv.set(g.attributes.uv.array, o * 2); o += g.attributes.position.count; g.dispose(); });
    const bg = new THREE.BufferGeometry(); bg.setAttribute('position', new THREE.BufferAttribute(pos, 3)); bg.setAttribute('normal', new THREE.BufferAttribute(nor, 3)); bg.setAttribute('uv', new THREE.BufferAttribute(uv, 2));
    const mesh = new THREE.Mesh(bg, mat); mesh.castShadow = true; mesh.receiveShadow = false; out.add(mesh);
  });
  return out;
}

// ---------------------------------------------------------------- guests: every live chat is a person in the office

const guests = new Map(); // conversation id -> guest
let SEATS = [], guestsReady = false;
const GUEST_COLORS = ['#8b97b0', '#b08b8b', '#8bb09a', '#a79bc4', '#b0a58b', '#7fa7c9', '#c9a27f', '#7fc9b5'];

function buildGuests() {
  SEATS = [...waitSeats.map((s) => ({ ...s, seated: true, by: null })), ...queueSpots.map((q) => ({ ...q, seated: false, by: null }))];
  syncGuests();
}
const gatePoint = () => (entrance ? [entrance.x + 8, bounds.front + 9.4] : [0, bounds.front + 6]);
const guestPos = (g) => (g.baked && g.baked.visible ? g.baked.position : g.c.g.position);

/** Compares the live chats with the people in the building: new chats walk in, finished chats walk out. */
function syncGuests() {
  if (!SEATS.length) return;
  const list = Array.isArray(board.guests) ? board.guests : [];
  const live = new Set(list.map((x) => x.id));
  list.forEach((who, i) => {
    let g = guests.get(who.id);
    const desk = deskSeatFor(who);
    if (g) {
      const prev = g.who; g.who = who; g.tag.classList.toggle('waiting', !!who.waiting); g.tag.textContent = who.name; g.tag.title = guestTitle(who);
      // The chat moved to another employee (or got one): the customer walks over to that desk.
      if (desk && g.seat !== desk && !desk.by && (g.state === 'seated' || g.state === 'queue')) toDesk(g, desk);
      guestTalk(g, prev, who);
      return;
    }
    const seat = (desk && !desk.by ? desk : null) || SEATS.find((x) => !x.by && x.seated) || SEATS.find((x) => !x.by);
    if (!seat) return; // the building is full
    g = makeGuest(who, seat, i);
    if (!guestsReady || still() || (seat.level || 0) > 0) settle(g); else { walkIn(g); if (MARKS.reception) play2('ring', near(MARKS.reception[0], MARKS.reception[1], 0) * 0.8); }
    guestTalk(g, null, who);
  });
  guests.forEach((g, id) => { if (!live.has(id) && g.state !== 'leaving') walkOut(g); });
  guestsReady = true;
  drawTalks(list);
  visitors.length = 0; guests.forEach((g) => visitors.push(g));
}
/**
 * A customer chatting with an employee sits in the visitor chair across that employee's desk.
 * The chair appears the first time someone needs it; the way in goes through the office door.
 */
function deskSeatFor(who) {
  if (!who || !who.agent) return null;
  const p = people.get(who.agent);
  if (!p || !p.slot || !p.slot.desk || !p.room || p.a.reception) return null;
  const sl = p.slot, r = p.room, lvl = r.level || 0;
  if (!sl.visitors) {
    const via0 = r.row > 0 ? [[bounds.spineX, STREET], [bounds.spineX, r.z1 + 1.3]] : [[r.door[0], STREET]];
    const mk = (x, z, newChair) => {
      let ch = null;
      if (newChair) { buildLevel = lvl; ch = chair(x, z + 0.05, Math.PI, FLOORG[lvl]); ch.visible = false; }
      return { pos: [x, z], face: Math.PI, seated: true, by: null, desk: true, level: lvl, chair: ch, agent: p,
        via: [...via0, [r.door[0], r.z1 + 1.3], [r.door[0], r.z1 - 0.9], [sl.aisle, z + 0.9], [x, z + 0.9]] };
    };
    // The Director's office already has two visitor chairs in front of the big desk.
    sl.visitors = r.o.kind === 'director' && sl === r.seats[0]
      ? [mk(r.cx - 0.2, sl.desk[1] + 1.5, false), mk(r.cx + 1.9, sl.desk[1] + 1.5, false)]
      : [mk(sl.desk[0], sl.desk[1] + 1.22, true)];
  }
  const mine = guests.get(who.id);
  if (mine && sl.visitors.includes(mine.seat)) return mine.seat;
  return sl.visitors.find((v) => !v.by) || null;
}
/** "In the office now": every customer and who they are talking to. Click one to go to that desk. */
let talksEl = null;
function drawTalks(list) {
  if (!talksEl) {
    talksEl = document.createElement('div'); talksEl.className = 'hud talks'; talksEl.setAttribute('aria-label', 'Customers in the office now');
    talksEl.innerHTML = '<button type="button" class="talks-h" aria-expanded="true"><span class="dot"></span><b></b><svg class="i" viewBox="0 0 24 24"><path d="M6 9l6 6 6-6"/></svg></button><div class="talks-list"></div>';
    stage.appendChild(talksEl);
    // Keep this panel below the top stats, however many rows they wrap to (the Notices button was hidden under it).
    const hudTop = stage.querySelector('.hud-top');
    if (hudTop && window.ResizeObserver) { const fit = () => { talksEl.style.top = (hudTop.offsetTop + hudTop.offsetHeight + 10) + 'px'; }; new ResizeObserver(fit).observe(hudTop); fit(); }
    const h = talksEl.querySelector('.talks-h');
    try { if (localStorage.getItem('pilot-talks') === '0') { talksEl.classList.add('shut'); h.setAttribute('aria-expanded', 'false'); } } catch (_) { /* default open */ }
    h.addEventListener('click', () => { const shut = talksEl.classList.toggle('shut'); h.setAttribute('aria-expanded', String(!shut)); try { localStorage.setItem('pilot-talks', shut ? '0' : '1'); } catch (_) { /* this page only */ } });
    talksEl.addEventListener('click', (e) => {
      const b = e.target.closest('[data-talk]'); if (!b) return;
      const g = guests.get(Number(b.dataset.talk)); if (!g) return;
      const p = (g.seat && g.seat.agent) || (g.who.agent && people.get(g.who.agent));
      if (p) select(p);
      else { const pos = guestPos(g); const t = new THREE.Vector3(pos.x, 1, pos.z); if (viewLevel !== 0) setView(0); flyTo = { target: t, pos: t.clone().add(new THREE.Vector3(4, 6, 9)) }; }
      g.sayText = g.who.last_in || g.who.why || ''; g.sayUntil = clock.elapsedTime + 6;
    });
  }
  const rows = list.filter((w) => guests.has(w.id));
  talksEl.hidden = !rows.length;
  talksEl.querySelector('.talks-h b').textContent = rows.length + (rows.length === 1 ? ' customer' : ' customers') + ' in the office';
  const esc = (t) => String(t ?? '').replace(/[&<>"]/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' }[c]));
  const html = rows.slice(0, 6).map((w) => {
    const g = guests.get(w.id), p = (g.seat && g.seat.agent) || (w.agent && people.get(w.agent));
    return `<button type="button" class="talk ${w.waiting && !p ? 'wait' : ''} ${w.turn === 'customer' ? 'theirs' : ''}" data-talk="${w.id}" title="${esc(w.last_in || w.why || '')}">
      <span class="talk-who"><b>${esc(w.name)}</b><i>⇄</i><span>${p ? esc(p.a.name) : w.waiting ? 'waiting for a person' : 'AI team'}</span></span>
      <span class="talk-msg">${esc(w.turn === 'customer' ? (w.last_in || '') : (w.last_out || w.last_in || ''))}</span></button>`;
  }).join('') + (rows.length > 6 ? `<div class="talk-more">+${rows.length - 6} more chatting</div>` : '');
  if (html !== talksEl.dataset.last) { talksEl.dataset.last = html; talksEl.querySelector('.talks-list').innerHTML = html; } // only when something changed
}
function deskPath(seat) { return [...seat.via, seat.pos]; }
function toDesk(g, seat) {
  g.seat.by = null; if (g.seat.chair) g.seat.chair.visible = false;
  g.seat = seat; seat.by = g; if (seat.chair) seat.chair.visible = true; g.standing = false;
  if (still() || (seat.level || 0) > 0) { settle(g); return; }
  if (g.baked) { g.baked.parent && g.baked.parent.remove(g.baked); g.baked = null; }
  g.c.g.visible = true; pose(g.c, 'stand');
  g.path = [[g.c.g.position.x, STREET], ...deskPath(seat)]; g.state = 'arriving'; g.greeted = true;
}
/** New messages become speech bubbles: the customer says theirs, the employee across the desk answers. */
function guestTalk(g, prev, who) {
  if (!who) return;
  const fresh = (k) => who[k + '_id'] && (!prev || prev[k + '_id'] !== who[k + '_id']);
  if (fresh('last_in') && who.last_in) { g.sayText = who.last_in; g.sayUntil = clock.elapsedTime + 9; }
  const p = g.seat && g.seat.agent;
  if (p && fresh('last_out') && who.last_out) setTimeout(() => say(p, who.last_out, 9), prev ? 2500 : 600);
}
function guestTitle(who) { const p = who.agent && people.get(who.agent); return (who.waiting && !p ? 'Waiting for a person' : p ? 'Talking with ' + p.a.name : who.with ? 'Chatting with ' + who.with : 'Chatting with the AI team') + (who.stage ? ' · ' + who.stage : '') + (who.since ? ' · ' + who.since : '') + (who.why ? '\n' + who.why : '') + '\nClick to open the chat'; }

function makeGuest(who, seat, i) {
  buildLevel = 0;
  const idx = (who.id * 7) % 97;
  const c = makeCharacter({ color: GUEST_COLORS[idx % GUEST_COLORS.length], look: idx % 12, index: idx + 3, visitor: true });
  c.g.visible = false; FLOORG[0].add(c.g); pose(c, 'stand');
  const tag = document.createElement('a'); tag.className = 'tag name visitor' + (who.waiting ? ' waiting' : ''); tag.textContent = who.name; tag.title = guestTitle(who);
  tag.dataset.i = String(who.name || '?').replace(/^\+/, '').trim().charAt(0).toUpperCase();
  if (who.chat && DATA.urls && DATA.urls.inbox) tag.href = DATA.urls.inbox + '?c=' + who.chat;
  tag.addEventListener('click', (e) => { if (e.metaKey || e.ctrlKey) return; e.preventDefault(); openClient(guests.get(who.id) || g); });
  labels.appendChild(tag);
  const sayEl = document.createElement('div'); sayEl.className = 'tag say'; sayEl.hidden = true; labels.appendChild(sayEl);
  const g = { id: who.id, who, c, seat, tag, sayEl, state: 'new', path: [], baked: null, served: 0, standing: !seat.seated, t: Math.random() * 5 };
  seat.by = g; if (seat.chair) seat.chair.visible = true;
  guests.set(who.id, g);
  return g;
}
/** Sits (or stands in the queue) without walking: used when the page opens. */
function settle(g) {
  const s = g.seat;
  g.c.g.position.set(s.pos[0], 0, s.pos[1]); g.c.g.rotation.y = s.face;
  if (s.seated) { pose(g.c, 'sit'); g.c.armR.fore.rotation.x = -1.0; g.c.head.rotation.y = ((g.id * 37) % 9 - 4) * 0.08; } else pose(g.c, 'stand');
  if (g.baked) { g.baked.parent && g.baked.parent.remove(g.baked); }
  const lvl = s.level || 0;
  if (g.c.g.parent !== FLOORG[lvl]) FLOORG[lvl].add(g.c.g);
  g.baked = bake(g.c); FLOORG[lvl].add(g.baked); g.c.g.visible = false;
  g.state = s.seated ? 'seated' : 'queue';
}
function walkIn(g) {
  const s = g.seat, gp = gatePoint();
  g.c.g.position.set(gp[0], 0, gp[1]); g.c.g.visible = true; pose(g.c, 'stand');
  const pts = [[entrance ? entrance.x + 1.2 : 0, bounds.front + 4.2]];
  if (s.desk) {
    if (MARKS.entranceOut) pts.push(MARKS.entranceOut, MARKS.entranceIn);
    if (MARKS.reception) pts.push(MARKS.reception);
    pts.push(...deskPath(s));
  } else if (s.seated) {
    if (MARKS.entranceOut) pts.push(MARKS.entranceOut, MARKS.entranceIn);
    if (MARKS.reception) pts.push(MARKS.reception);
    pts.push(s.serve || s.pos, s.pos);
  } else pts.push(s.pos);
  g.path = pts; g.state = 'arriving'; g.greeted = false;
}
function walkOut(g) {
  if (g.seat && g.seat.desk) {
    const s = g.seat; s.by = null;
    if ((s.level || 0) > 0 || still()) { if (s.chair) s.chair.visible = false; g.state = 'leaving'; removeGuest(g); return; }
    if (g.baked) { g.baked.parent && g.baked.parent.remove(g.baked); g.baked = null; }
    g.c.g.visible = true; pose(g.c, 'stand');
    g.path = [...[...s.via].reverse(), MARKS.entranceIn, MARKS.entranceOut, [entrance ? entrance.x + 1.2 : 0, bounds.front + 4.2], gatePoint()].filter(Boolean);
    g.state = 'leaving'; g.tag.hidden = true;
    if (s.chair) setTimeout(() => { if (!s.by) s.chair.visible = false; }, 9000);
    return;
  }
  if (g.baked) { g.baked.parent && g.baked.parent.remove(g.baked); g.baked = null; }
  const p0 = [g.c.g.position.x, g.c.g.position.z];
  g.c.g.visible = true; pose(g.c, 'stand');
  const pts = [];
  if (g.seat.seated && g.state !== 'arriving') pts.push(g.seat.serve || p0);
  if (g.seat.seated && MARKS.entranceIn) pts.push(MARKS.entranceIn, MARKS.entranceOut);
  pts.push([entrance ? entrance.x + 1.2 : 0, bounds.front + 4.2], gatePoint());
  g.path = pts; g.state = 'leaving';
  if (g.seat.cup) g.seat.cup.visible = false;
  g.seat.by = null;
  g.tag.hidden = true;
  // Someone waiting outside takes the free sofa.
  const freed = g.seat;
  if (freed.seated) { const q = [...guests.values()].find((x) => x.state === 'queue'); if (q) moveInside(q, freed); }
}
function moveInside(q, seat) {
  q.seat.by = null; q.seat = seat; seat.by = q; q.standing = false;
  if (q.baked) { q.baked.parent && q.baked.parent.remove(q.baked); q.baked = null; }
  q.c.g.visible = true; pose(q.c, 'stand');
  q.path = [MARKS.entranceOut, MARKS.entranceIn, seat.serve || seat.pos, seat.pos].filter(Boolean); q.state = 'arriving'; q.greeted = true;
}
function tickGuests(dt) {
  guests.forEach((g) => {
    if (g.sayUntil && g.sayUntil < clock.elapsedTime) { g.sayText = ''; g.sayUntil = 0; }
    if (g.state !== 'arriving' && g.state !== 'leaving') return;
    if (still()) { if (g.state === 'leaving') removeGuest(g); else settle(g); return; }
    if (g.state === 'arriving' && !g.greeted && MARKS.reception && Math.hypot(g.c.g.position.x - MARKS.reception[0], g.c.g.position.z - MARKS.reception[1]) < 0.6) {
      g.greeted = true;
      const rec = [...people.values()].find((q) => q.a.reception && q.g.visible);
      if (rec) say(rec, 'Welcome, ' + firstName(g.who.name) + '! Please have a seat in the lounge.', 5);
    }
    if (stepAlong(g.c, g.path, dt, 1.45)) { if (g.state === 'leaving') removeGuest(g); else settle(g); }
  });
}
function removeGuest(g) {
  if (g.baked) { g.baked.parent && g.baked.parent.remove(g.baked); }
  g.c.g.parent && g.c.g.parent.remove(g.c.g);
  g.tag.remove(); g.sayEl.remove();
  guests.delete(g.id);
  const i = visitors.indexOf(g); if (i >= 0) visitors.splice(i, 1);
}
function guestTags(w, h, names) {
  if (zoneTags.queue) zoneTags.queue.el.hidden = ![...guests.values()].some((g) => g.state === 'queue');
  guests.forEach((g) => {
    const lvl = (g.seat && g.seat.level) || 0, y0 = lvl * FH;
    const on = viewLevel === lvl && names && g.state !== 'leaving';
    g.tag.style.display = on ? '' : 'none';
    const pos = guestPos(g);
    if (on) { g.tag.classList.toggle('mini', stage.classList.contains('lbl-far')); head.set(pos.x, y0 + (g.state === 'seated' ? 2.12 : 2.62), pos.z); place(g.tag, head, w, h); }
    const talk = viewLevel === lvl && !!g.sayText && (!stage.classList.contains('lbl-far') || (g.sayUntil && g.sayUntil > clock.elapsedTime));
    g.sayEl.hidden = !talk;
    if (talk) { if (g.sayEl.textContent !== g.sayText) g.sayEl.textContent = g.sayText; head.set(pos.x, y0 + (g.state === 'seated' ? 2.12 : 2.62) + 0.35, pos.z); place(g.sayEl, head, w, h); }
  });
}
const firstName = (n) => String(n || '').replace(/^\+/, '').split(' ')[0] || 'there';


/** busy = working now, idle = free, off = AI switched off (lounge), away = person not signed in (not in the office). */
const stateOf = (a) => (!a.enabled ? (a.type === 'human' ? 'away' : 'off') : a.live ? 'busy' : 'idle');

function refreshPerson(p) {
  const s = stateOf(p.a);
  p.dot.className = 'state ' + (s === 'away' ? 'off' : s);
  p.nameTag.classList.toggle('off', s === 'off');
  p.g.visible = s !== 'away';
  if (!p.a.you) p.shirt.color.set(s === 'off' ? THEMES[themeName()].off : p.a.color); // the Director keeps the suit
  const row = document.querySelector('[data-person="' + p.a.id + '"]');
  if (row) {
    const d = row.querySelector('.state'); if (d) { d.className = 'state ' + (s === 'away' ? 'off' : s); d.title = { busy: 'Working now', idle: 'Free', off: 'Off duty', away: 'Away' }[s]; }
    row.querySelector('.orb')?.classList.toggle('off', s === 'off' || s === 'away');
  }
  if (s === 'away') { if (p.mode !== 'sit' || p.at) seatNow(p); return; }
  if (p.player || p.attending) return; // the Director is walking around, or standing with them
  if (p.goal === 'call') return; // they have been called to a meeting or to the Director's office
  if (p.goal === 'report' && (p.next || p.at || p.mode === 'walk')) return; // on the way to report, or reporting
  if (p.goal === 'print') return; // walking to, or back from, the printer
  if (s === 'off') { if (!sofaSeats.length) { if (p.at || p.mode !== 'sit') home(p); } else if (p.goal !== 'sofa') { p.goal = 'sofa'; go(p, sofaSeats[p.sofa % sofaSeats.length], ''); } return; }
  if (s === 'busy' && p.goal !== 'desk') { p.goal = 'desk'; home(p); }
  if (s === 'busy' && p.goal === 'desk' && (p.at || p.next)) home(p); // called back from a break
  if (s === 'idle' && p.goal === 'sofa') { p.goal = 'desk'; home(p); }
  if (s === 'idle' && !p.goal) p.goal = 'desk';
}

function seatNow(p) {
  if (p.level !== p.homeLevel && FLOORG[p.homeLevel]) { FLOORG[p.homeLevel].add(p.g); p.level = p.homeLevel; }
  p.transfer = null; p.attending = null;
  p.g.position.set(p.slot.seat[0], 0, p.slot.seat[1]); p.g.rotation.y = 0; p.path = []; p.mode = 'sit'; p.at = null; p.next = null; p.goal = null; p.doing = ''; pose(p, 'sit');
}

/** Way out from where someone is to the open walkway, through doors and corridors so nobody walks through glass. */
function wayOut(p) {
  const pts = [];
  if (p.at) { // leaving a break spot: retrace how we came in
    [...(p.at.via || [])].reverse().forEach((q) => pts.push(q));
    if (!(p.at.via || []).length) pts.push([p.at.pos[0], STREET]);
    return pts;
  }
  const here = [p.g.position.x, p.g.position.z];
  if (!p.room) { // the receptionist, from the front desk
    if (Math.hypot(here[0] - p.slot.seat[0], here[1] - p.slot.seat[1]) < 0.4) [...p.slot.home].reverse().forEach((q) => pts.push(q));
    return pts;
  }
  const r = p.room;
  const inside = here[0] > r.x0 && here[0] < r.x1 && here[1] > r.z0 && here[1] < r.z1;
  if (!inside) return pts;
  pts.push([p.slot.aisle, here[1]], [r.door[0], r.z1 - 0.9], [r.door[0], r.z1 + 1.3]);
  if (r.row > 0) pts.push([bounds.spineX, r.z1 + 1.3], [bounds.spineX, STREET]);
  else pts.push([r.door[0], STREET]);
  return pts;
}

/** Back to the desk, unless they are already sitting there or on the way. */
function home(p) {
  const seated = p.mode === 'sit' && !p.at;
  const returning = p.mode === 'walk' && !p.next;
  if (!seated && !returning) go(p, null, '');
}

/** Walk to a break spot, or back to the desk when spot is null. */
function go(p, spot, doing) {
  const target = spot ? (spot.level || 0) : p.homeLevel;
  if (CORE && target !== p.level) { // another floor: walk to the lift, ride, carry on there
    const out = wayOut(p);
    p.at = null;
    out.push([bounds.halfW - 0.8, STREET], CORE.liftFront);
    p.path = out; p.next = null; p.transfer = { to: target, spot, doing }; p.mode = 'walk'; p.doing = 'Taking the lift';
    pose(p, 'stand');
    if (still()) { p.path = []; arrive(p); }
    return;
  }
  const pts = wayOut(p);
  p.at = null;
  if (spot) {
    const via = spot.via && spot.via.length ? spot.via : [[spot.pos[0], STREET]];
    via.forEach((q) => pts.push(q));
    pts.push(spot.pos);
  } else if (!p.room) {
    p.slot.home.forEach((q) => pts.push(q));
    pts.push(p.slot.seat);
  } else {
    const r = p.room;
    if (r.row > 0) pts.push([bounds.spineX, STREET], [bounds.spineX, r.z1 + 1.3]);
    else pts.push([r.door[0], STREET]);
    pts.push([r.door[0], r.z1 + 1.3], [r.door[0], r.z1 - 0.9], [p.slot.aisle, p.slot.seat[1]], p.slot.seat);
  }
  p.path = pts; p.next = spot || null; p.nextDoing = doing || ''; p.mode = 'walk'; p.doing = '';
  pose(p, 'stand');
  if (still()) { const end = pts[pts.length - 1]; p.g.position.set(end[0], 0, end[1]); p.path = []; arrive(p); }
}

function arrive(p) {
  if (p.transfer) { // stepped out of the lift on the other floor
    const t = p.transfer; p.transfer = null;
    if (FLOORG[t.to]) FLOORG[t.to].add(p.g);
    p.level = t.to; p.g.position.set(CORE.liftFront[0], 0, CORE.liftFront[1]);
    go(p, t.spot, t.doing);
    return;
  }
  if (p.goal === 'report' && !p.next) p.goal = 'desk';
  const spot = p.next;
  p.at = spot;
  p.doing = p.nextDoing;
  if (!spot) { p.mode = 'sit'; p.g.rotation.y = 0; pose(p, 'sit'); p.wait = 20 + Math.random() * 30; if (p.goal === 'print') p.goal = 'desk'; return; }
  p.g.rotation.y = spot.face || 0;
  if (spot.pose === 'sit') { p.mode = p.goal === 'sofa' ? 'sofa' : 'rest'; pose(p, 'sit'); } else { p.mode = spot.pose === 'play' ? 'play' : 'stand'; pose(p, 'stand'); }
  p.wait = spot.meeting ? 22 + Math.random() * 14 : spot.pose === 'play' ? 14 + Math.random() * 10 : 7 + Math.random() * 8;
}

/** What people tend to do at this hour: chai in the morning and evening, lunch at the pantry or lounge, otherwise any break. */
function breakKeys(S = SPOTS) {
  const d = new Date(), t = d.getHours() + d.getMinutes() / 60;
  const pantry = ['tea', 'coffee', 'snacks', 'water'].filter((k) => S[k]);
  if ((t >= 10.5 && t < 11.25) || (t >= 16.5 && t < 17.25)) return { keys: pantry.filter((k) => k === 'tea' || k === 'coffee'), label: 'Chai break' };
  if (t >= 13 && t < 14.25) return { keys: [...pantry.filter((k) => k === 'snacks' || k === 'water'), ...(S.lounge ? ['lounge'] : [])], label: 'Lunch break' };
  return null;
}

function takeBreak(p) {
  const S = p.level ? (FLOOR_SPOTS[p.level] || {}) : SPOTS;
  const routine = breakKeys(S);
  let options = Object.keys(S).filter((k) => !(p.a.reception && k === 'reception') && k !== 'printer');
  if (routine && routine.keys.length && Math.random() < 0.85) options = routine.keys;
  if (!options.length) return;
  const s = S[options[Math.floor(Math.random() * options.length)]];
  let spot = s;
  if (s.seats) { // shared places: take a free seat, or do something else if it is full
    const busy = new Set([...people.values()].map((q) => q.at || q.next).filter(Boolean));
    spot = s.seats.find((x) => !busy.has(x));
    if (!spot) return;
  } else if ([...people.values()].some((q) => q.at === s || q.next === s)) return;
  p.slot.screen.emissiveIntensity = 0.15;
  go(p, spot, routine && options === routine.keys ? routine.label : s.label);
}

function pose(p, kind) {
  const sit = kind === 'sit';
  p.body.position.set(0, sit ? -0.4 : 0, 0);
  [p.legL, p.legR].forEach((l) => { l.thigh.position.y = sit ? 0.54 : 0.94; l.thigh.rotation.x = sit ? -Math.PI / 2 + 0.06 : 0; l.shin.rotation.x = sit ? Math.PI / 2 - 0.06 : 0; });
  [p.armL, p.armR].forEach((a, i) => { a.upper.rotation.set(sit ? -0.25 : 0, 0, i ? 0.07 : -0.07); a.fore.rotation.x = sit ? -0.9 : -0.08; });
  if (p.g.userData.skirt) { p.g.userData.skirt.scale.set(1, sit ? 0.55 : 1, sit ? 1.5 : 0.8); p.g.userData.skirt.position.set(0, sit ? 0.9 : 0.8, sit ? 0.13 : 0); }
  p.head.rotation.set(0, 0, 0);
}

function animate(p, dt) {
  if (!p.g.visible) return;
  if (p.player) return; // moved by the keyboard in walk mode (stepPlayer)
  if (p.mode === 'attend') { // standing with the Director, listening
    p.t += dt; standStill(p); p.body.position.y = Math.sin(p.t * 1.4) * 0.006;
    p.armL.upper.rotation.x += (0.05 - p.armL.upper.rotation.x) * dt * 4; p.armR.upper.rotation.x += (0.05 - p.armR.upper.rotation.x) * dt * 4;
    p.armL.fore.rotation.x += (-0.25 - p.armL.fore.rotation.x) * dt * 4; p.armR.fore.rotation.x += (-0.25 - p.armR.fore.rotation.x) * dt * 4;
    return;
  }
  p.t += dt;
  const s = p.a ? stateOf(p.a) : 'idle';
  const breathe = Math.sin(p.t * 1.4) * 0.006;
  if (p.eyes) { const ph = (p.t + p.blink) % 4.3; const k = ph > 4.15 ? 0.12 : 1; p.eyes[0].scale.y = p.eyes[1].scale.y = k; } // blinking
  if (p.mode === 'walk') {
    const next = p.path[0];
    if (!next) { arrive(p); return; }
    const dx = next[0] - p.g.position.x, dz = next[1] - p.g.position.z, dist = Math.hypot(dx, dz);
    const step = 2.2 * dt;
    if (dist <= step) { p.g.position.set(next[0], 0, next[1]); p.path.shift(); if (!p.path.length) arrive(p); return; }
    p.g.position.x += (dx / dist) * step; p.g.position.z += (dz / dist) * step;
    let diff = Math.atan2(dx, dz) - p.g.rotation.y; diff = Math.atan2(Math.sin(diff), Math.cos(diff));
    p.g.rotation.y += diff * Math.min(1, dt * 9);
    const ph = p.t * 8.5, sw = Math.sin(ph) * 0.5;
    p.legL.thigh.rotation.x = -sw; p.legR.thigh.rotation.x = sw;
    p.legL.shin.rotation.x = Math.max(0, Math.sin(ph + 0.9)) * 0.75; p.legR.shin.rotation.x = Math.max(0, Math.sin(ph + 0.9 + Math.PI)) * 0.75;
    p.armL.upper.rotation.x = sw * 0.7; p.armR.upper.rotation.x = -sw * 0.7; p.armL.fore.rotation.x = p.armR.fore.rotation.x = -0.35;
    p.body.position.y = Math.abs(Math.sin(ph)) * 0.025;
    return;
  }
  if (p.mode === 'sit') {
    const busy = s === 'busy';
    const mac = p.slot.screen.userData && p.slot.screen.userData.mac;
    p.slot.screen.emissiveIntensity += ((busy ? (mac ? 1.0 : 1.6) : (mac ? 0.7 : 0.3)) - p.slot.screen.emissiveIntensity) * Math.min(1, dt * 3);
    p.body.position.y = -0.4 + breathe;
    if (busy) { // typing: elbows bent, hands moving over the keyboard
      p.armL.upper.rotation.x = p.armR.upper.rotation.x = -0.42;
      p.armL.fore.rotation.x = -1.18 + Math.sin(p.t * 17) * 0.07; p.armR.fore.rotation.x = -1.18 + Math.sin(p.t * 19 + 1.3) * 0.07;
      p.head.rotation.x = 0.1 + Math.sin(p.t * 0.7) * 0.03; p.head.rotation.y = Math.sin(p.t * 0.5) * 0.08;
    } else if (!still()) { // relaxed at the desk, looking around now and then
      p.armL.fore.rotation.x += (-0.9 - p.armL.fore.rotation.x) * dt * 3; p.armR.fore.rotation.x += (-0.9 - p.armR.fore.rotation.x) * dt * 3;
      p.head.rotation.y = Math.sin(p.t * 0.45) * 0.45; p.head.rotation.x = 0;
      p.wait -= dt;
      if (p.wait <= 0 && s === 'idle' && p !== selected && !p.talking && !call) { p.wait = 10; takeBreak(p); }
    }
    return;
  }
  if (p.mode === 'sofa') { p.head.rotation.y = Math.sin(p.t * 0.3) * 0.3; p.body.position.y = -0.4 + breathe; return; }
  if (p.mode === 'play') { // swinging a bat, or turning the foosball rods
    p.armR.upper.rotation.x = -0.6 + Math.sin(p.t * 7) * 0.5; p.armR.fore.rotation.x = -0.9 + Math.sin(p.t * 7 + 0.6) * 0.5; p.armL.fore.rotation.x = -0.7;
    p.body.position.x = Math.sin(p.t * 3.5) * 0.08; p.head.rotation.y = Math.sin(p.t * 3.5) * 0.2;
  } else if (p.mode === 'rest') { // seated in the meeting room or the waiting area
    p.head.rotation.y = Math.sin(p.t * 0.8) * 0.4; p.armR.fore.rotation.x = -0.9 + Math.sin(p.t * 1.7) * 0.2; p.body.position.y = -0.4 + breathe;
  } else { // standing with a cup, at the printer, at reception
    p.head.rotation.y = Math.sin(p.t * 0.6) * 0.4; p.armR.upper.rotation.x = -0.3; p.armR.fore.rotation.x = -1.3 + Math.sin(p.t * 1.3) * 0.3;
    p.body.position.y = breathe;
  }
  if (!p.a) return; // visitors just wait
  if (p.goal === 'call' || p.talking) return; // stays until the call ends, or while the Director talks to them
  p.wait -= dt;
  if (p.wait <= 0) go(p, null, '');
}

// ---------------------------------------------------------------- live displays

function applyTheme() {
  const c = THEMES[themeName()], acc = accent();
  Object.keys(M).forEach((n) => { if (c[n] !== undefined && typeof c[n] === 'number' && M[n].color) M[n].color.set(c[n]); });
  M.chair.color.set(acc);
  M.glass.color.set(acc); M.edge.color.set(acc); M.ring.color.set(acc); M.grid.color.set(c.grid);
  M.glow.color.set(acc); M.glow.emissive.set(acc);
  M.glass.opacity = themeName() === 'light' ? 0.07 : 0.1;
  hemi.color.set(c.hemiSky); hemi.groundColor.set(c.hemiGround); hemi.intensity = c.hemi; sun.intensity = c.sun;
  rooms.forEach((r) => {
    r.tintMat.color.set(c.tint).lerp(new THREE.Color(r.o.color), themeName() === 'light' ? 0.1 : 0.16);
    r.seats.forEach((s) => { if (!s.screen.userData.mac) { s.screen.color.set(c.screenOff); s.screen.emissive.set(acc); } });
  });
  if (receptionSeat) { receptionSeat.screen.color.set(c.screenOff); receptionSeat.screen.emissive.set(acc); }
  const light = themeName() === 'light';
  M.ground.color.set(light ? 0xd9e4d0 : 0x0b1428); M.grass.color.set(light ? 0x93c98a : 0x1d4a37); M.pave.color.set(light ? 0xe7ebf2 : 0x24314f);
  M.asphalt.color.set(light ? 0x707784 : 0x161d2e); M.loungeFloor.color.set(light ? 0xe4ebf8 : 0x1b2a52); M.loungeSofa.color.set(light ? 0x9fb3dc : 0x334a7d);
  M.ringSoft.color.set(acc); M.holo.color.set(acc);
  M.floorUp.color.set(light ? 0xeef2f9 : 0x1a2648); M.runner.color.set(light ? 0xd8e1f2 : 0x24366a);
  if (M.city) M.city.emissiveIntensity = light ? 0.12 : 0.4;
  if (panels.front) drawFrontSign(panels.front);
  people.forEach(refreshPerson);
  applyDaylight();
}

/** Light follows the clock: dawn, day, evening, night. Mode: auto (real time) or fixed from the sun button. */
function dayPhase() {
  if (dayMode !== 'auto') return { day: 12, evening: 18.5, night: 23 }[dayMode];
  const n = new Date(); return n.getHours() + n.getMinutes() / 60;
}
function applyDaylight() {
  if (!hemi) return;
  const h = dayPhase(), c = THEMES[themeName()], acc = accent();
  const lerp = (a, b, t) => a + (b - a) * Math.max(0, Math.min(1, t));
  let k = 1, sk = 1, warm = 0, night = 0;
  if (h < 5.5 || h >= 20.5) { k = 0.55; sk = 0.12; night = 1; }
  else if (h < 8) { const t = (h - 5.5) / 2.5; k = lerp(0.55, 1, t); sk = lerp(0.12, 1, t); warm = 1 - t; night = 1 - t; }
  else if (h < 16.5) { /* full daylight */ }
  else if (h < 20.5) { const t = (h - 16.5) / 4; k = lerp(1, 0.55, t); sk = lerp(1, 0.12, t); warm = Math.sin(Math.min(1, t * 1.6) * Math.PI / 2); night = Math.max(0, (t - 0.5) * 2); }
  hemi.intensity = c.hemi * k; sun.intensity = c.sun * sk;
  sun.color.set(0xffffff).lerp(new THREE.Color(0xff9a52), warm * 0.85).lerp(new THREE.Color(0x8da0ff), night * 0.6);
  hemi.color.set(c.hemiSky).lerp(new THREE.Color(0x2a3566), night * 0.5);
  const a = (h - 6) / 14 * Math.PI; // the sun crosses the sky from east to west
  const ang = Math.max(0.05, Math.min(Math.PI - 0.05, a));
  sun.position.set(-Math.cos(ang) * 34, 14 + Math.sin(ang) * 22, (bounds.cz || 0) + 22);
  sun.target.position.set(0, 0, bounds.cz || 0); sun.target.updateMatrixWorld();
  M.window.color.set(0x9fd4ff).lerp(new THREE.Color(0x1a2547), night * 0.8);
  M.window.emissive.set(0x6fb8ff).lerp(new THREE.Color(0xffc16a), night);
  M.window.emissiveIntensity = lerp(themeName() === 'light' ? 0.15 : 0.5, 0.55, night);
  M.glow.emissiveIntensity = 0.9 + night * 0.6; // the accent light strips and screens glow stronger in the evening
  const b = $('day-mode'); if (b) { const label = { auto: 'Auto (time of day)', day: 'Day', evening: 'Evening', night: 'Night' }[dayMode]; b.title = 'Light: ' + label + '. Click to change.'; b.dataset.mode = dayMode; b.classList.toggle('on', dayMode !== 'auto'); }
}

function drawAll() { drawRoomBoards(); drawToday(); drawNotices(); drawSign(); drawData(); drawTv(true); drawClock(true); }
function drawData() {
  const p = panels.data; if (!p) return;
  const { g, c, ink } = frameOf(p, 20);
  g.fillStyle = ink; g.font = '800 34px system-ui, sans-serif'; g.fillText('DATA ROOM', 30, 28);
  g.fillStyle = c.boardInk; g.font = '800 96px system-ui, sans-serif'; g.fillText(String(board.documents ?? 0), 30, 92);
  g.fillStyle = c.boardDim; g.font = '500 26px system-ui, sans-serif'; g.fillText('documents filed', 30, 200);
  g.fillText((board.tasks_open ?? 0) + ' tasks in progress', 30, 250);
  p.texture.needsUpdate = true;
}
const money = (n) => '₹' + Number(n || 0).toLocaleString('en-IN');
function frameOf(p, radius = 26) {
  const c = THEMES[themeName()], g = p.ctx;
  g.clearRect(0, 0, p.W, p.H);
  g.fillStyle = c.boardBg; g.globalAlpha = 0.95; roundRect(g, 4, 4, p.W - 8, p.H - 8, radius); g.fill(); g.globalAlpha = 1;
  g.strokeStyle = accent(); g.lineWidth = 3; roundRect(g, 4, 4, p.W - 8, p.H - 8, radius); g.stroke();
  g.textBaseline = 'top'; g.textAlign = 'left';
  return { g, c, ink: accent() };
}

function drawRoomBoards() {
  roomBoards.forEach((b) => {
    const { g, c, ink } = frameOf(b, 22), W = b.W;
    const crew = [...people.values()].filter((p) => p.a.dept === b.key);
    g.fillStyle = ink; g.font = '700 30px system-ui, sans-serif'; g.fillText(clip(g, b.label, W - 300), 30, 24);
    const total = crew.reduce((n, p) => n + (p.a.actions || 0), 0);
    g.textAlign = 'right'; g.font = '600 24px system-ui, sans-serif'; g.fillText(total + ' actions' + (tvData ? ' · ' + tvData.hot + ' hot leads' : ''), W - 30, 28); g.textAlign = 'left';
    const rows = crew.slice(0, 3), gap = rows.length > 2 ? 54 : 76;
    rows.forEach((p, i) => {
      const y = 84 + i * gap, s = stateOf(p.a);
      g.fillStyle = s === 'busy' ? '#4fe0a6' : s === 'idle' ? '#ffb95e' : c.boardDim;
      g.beginPath(); g.arc(44, y + 18, 10, 0, Math.PI * 2); g.fill();
      g.fillStyle = c.boardInk; g.font = '700 26px system-ui, sans-serif'; g.fillText(p.a.name, 70, y);
      const w = g.measureText(p.a.name).width;
      g.fillStyle = c.boardDim; g.font = '500 22px system-ui, sans-serif';
      const tk = p.a.tasks || [];
      const text = s === 'off' ? 'Off duty' : s === 'away' ? 'Away' : tk.length ? (tk[0].s === 'working' ? '▶ ' : '• ') + tk[0].t + (tk.length > 1 ? '  (+' + (tk.length - 1) + ')' : '') : (p.a.done ? '✓ ' + p.a.done + ' done today' : (p.a.status || 'Ready for work'));
      if (rows.length > 2) g.fillText(clip(g, '  ' + text, W - 110 - w), 70 + w, y + 3); else g.fillText(clip(g, text, W - 110), 70, y + 34);
    });
    if (!crew.length) { g.fillStyle = c.boardDim; g.font = '500 24px system-ui, sans-serif'; g.fillText('No one sits here yet. Add employees under Team.', 30, 110); }
    b.texture.needsUpdate = true;
  });
}

/** The big wall display by the walkway: today's live numbers. */
function drawToday() {
  const p = panels.today; if (!p) return;
  const { g, c, ink } = frameOf(p);
  g.fillStyle = ink; g.font = '800 34px system-ui, sans-serif'; g.fillText('LIVE TODAY', 40, 30);
  g.fillStyle = '#4fe0a6'; g.beginPath(); g.arc(p.W - 150, 48, 9, 0, Math.PI * 2); g.fill();
  g.fillStyle = c.boardDim; g.font = '600 24px system-ui, sans-serif'; g.fillText('LIVE', p.W - 130, 34);
  const cells = [['Leads', board.leads], ['Sales', board.sales], ['Revenue', money(board.revenue)], ['Chats waiting', board.waiting], ['AI messages', board.ai_messages], ['Customer messages', board.customer_messages], ['To ship', board.to_ship], ['Awaiting payment', board.awaiting_payment]];
  const cw = (p.W - 80) / 4;
  cells.forEach(([label, val], i) => {
    const x = 40 + (i % 4) * cw, y = 96 + Math.floor(i / 4) * 132;
    g.fillStyle = c.boardDim; g.font = '500 24px system-ui, sans-serif'; g.fillText(label, x, y);
    g.fillStyle = label === 'Chats waiting' && Number(val) > 0 ? '#ffb95e' : c.boardInk; g.font = '800 56px system-ui, sans-serif'; g.fillText(String(val ?? 0), x, y + 32);
  });
  p.texture.needsUpdate = true;
}

/** The pin board in the pantry: notices that need attention. */
function drawNotices() {
  const p = panels.notices; if (!p) return;
  const c = THEMES[themeName()], g = p.ctx;
  g.clearRect(0, 0, p.W, p.H); g.fillStyle = c.cork; g.fillRect(0, 0, p.W, p.H);
  g.textBaseline = 'top'; g.textAlign = 'left';
  g.fillStyle = c.boardInk; g.font = '800 34px system-ui, sans-serif'; g.fillText('NOTICE BOARD', 34, 26);
  const list = notices.length ? notices.slice(0, 4) : [{ tone: 'ok', text: 'All clear. Nothing needs attention.' }];
  const tones = { warn: '#ffb95e', bad: '#ff7a7a', info: accent(), ok: '#4fe0a6' };
  list.forEach((n, i) => {
    const y = 88 + i * 68;
    g.fillStyle = c.boardBg; roundRect(g, 30, y, p.W - 60, 56, 12); g.fill();
    g.fillStyle = tones[n.tone] || accent(); roundRect(g, 30, y, 12, 56, 6); g.fill();
    g.fillStyle = c.boardInk; g.font = '600 26px system-ui, sans-serif'; g.fillText(clip(g, n.text, p.W - 130), 62, y + 13);
  });
  p.texture.needsUpdate = true;
}

/** The company name on the reception wall. */
function drawSign() {
  const p = panels.sign; if (!p) return;
  const c = THEMES[themeName()], g = p.ctx;
  g.clearRect(0, 0, p.W, p.H);
  g.textAlign = 'center'; g.textBaseline = 'middle';
  let size = 120; const name = DATA.company || 'Your company';
  do { g.font = '800 ' + size + 'px system-ui, sans-serif'; size -= 6; } while (g.measureText(name).width > p.W - 80 && size > 40);
  g.shadowColor = accent(); g.shadowBlur = themeName() === 'dark' ? 28 : 0;
  g.fillStyle = themeName() === 'dark' ? '#ffffff' : c.boardInk; g.fillText(name, p.W / 2, p.H * 0.44);
  g.shadowBlur = 0;
  g.fillStyle = accent(); g.fillRect(p.W / 2 - 90, p.H * 0.66, 180, 6);
  g.fillStyle = c.boardDim; g.font = '600 30px system-ui, sans-serif'; g.fillText('WELCOME', p.W / 2, p.H * 0.8);
  p.texture.needsUpdate = true;
}

/** Meeting-room TV: a video call while people are in the room, today's numbers otherwise. */
function drawTv(force) {
  const p = panels.tv; if (!p) return;
  const inRoom = [...people.values()].filter((q) => q.at && q.at.meeting && q.mode !== 'walk');
  const key = inRoom.map((q) => q.a.id).join(',') + '|' + board.leads + '|' + board.sales + '|' + board.waiting + '|' + (tvData ? tvData.recent.length + ':' + tvData.approvals + ':' + tvData.working.length : '') + '|' + Math.floor(Date.now() / 6000) + (call ? call.id : '');
  if (!force && key === lastTv) return;
  lastTv = key;
  const g = p.ctx; g.textBaseline = 'top'; g.textAlign = 'left';
  g.fillStyle = '#060b18'; g.fillRect(0, 0, p.W, p.H);
  const tv = tvData || { agenda: [], working: [], handoffs: [], recent: [], approvals: 0, hot: 0, tickets: 0 };
  if (inRoom.length) {
    const tiles = [{ n: 'Client', c: '#7c8bb0' }, ...inRoom.slice(0, 3).map((q) => ({ n: q.a.name, c: q.a.color }))];
    const cols = 2, tw = (p.W - 60) / cols, th = (p.H - 150) / 2;
    tiles.forEach((t, i) => {
      const x = 20 + (i % cols) * (tw + 20), y = 20 + Math.floor(i / cols) * (th + 14);
      g.fillStyle = '#111a30'; roundRect(g, x, y, tw, th, 14); g.fill();
      g.fillStyle = t.c; g.beginPath(); g.arc(x + tw / 2, y + th / 2 - 12, th * 0.26, 0, Math.PI * 2); g.fill();
      g.fillStyle = '#0b1020'; g.font = '800 ' + Math.round(th * 0.26) + 'px system-ui, sans-serif'; g.textAlign = 'center'; g.fillText(t.n.charAt(0).toUpperCase(), x + tw / 2, y + th / 2 - 12 - th * 0.14); g.textAlign = 'left';
      g.fillStyle = '#eaf1ff'; g.font = '600 24px system-ui, sans-serif'; g.fillText(t.n, x + 16, y + th - 38);
      if (i === 0) { g.strokeStyle = '#4fe0a6'; g.lineWidth = 4; roundRect(g, x, y, tw, th, 14); g.stroke(); }
    });
    g.fillStyle = '#ff5c5c'; g.beginPath(); g.arc(40, p.H - 112, 9, 0, Math.PI * 2); g.fill();
    g.fillStyle = '#eaf1ff'; g.font = '700 26px system-ui, sans-serif'; g.fillText(clip(g, 'LIVE · ' + (call && call.topic ? call.topic : 'Team meeting'), p.W - 260), 60, p.H - 126);
    g.textAlign = 'right'; g.fillStyle = '#7f97c6'; g.font = '500 24px system-ui, sans-serif'; g.fillText(tiles.length + ' in the call', p.W - 30, p.H - 124); g.textAlign = 'left';
    const rc = tv.recent && tv.recent[Math.floor(Date.now() / 6000) % Math.max(1, tv.recent.length)];
    g.fillStyle = '#4fe0a6'; g.font = '600 22px system-ui, sans-serif'; g.fillText('LATEST', 30, p.H - 70);
    g.fillStyle = '#c9d6f2'; g.font = '500 22px system-ui, sans-serif'; g.fillText(clip(g, rc ? (rc.who ? rc.who + ': ' : '') + rc.text : 'Nothing new yet', p.W - 190), 130, p.H - 70);
    g.fillStyle = '#7f97c6'; g.fillText('Needs you: ' + tv.approvals + ' approvals · ' + tv.hot + ' hot leads · ' + tv.tickets + ' tickets', 30, p.H - 36);
  } else {
    g.fillStyle = accent(); g.font = '800 34px system-ui, sans-serif'; g.fillText(clip(g, (DATA.company || 'Office').toUpperCase(), p.W - 260), 36, 28);
    g.textAlign = 'right'; g.fillStyle = '#7f97c6'; g.font = '600 26px system-ui, sans-serif'; g.fillText(new Date().toLocaleTimeString([], { hour: '2-digit', minute: '2-digit' }), p.W - 36, 32); g.textAlign = 'left';
    const col = (x, w, title, rows, empty) => {
      g.fillStyle = '#7f97c6'; g.font = '700 22px system-ui, sans-serif'; g.fillText(title, x, 92);
      g.fillStyle = '#1b2a4d'; g.fillRect(x, 122, w, 2);
      const list = rows.length ? rows : [empty];
      list.slice(0, 4).forEach((r, i) => {
        g.fillStyle = rows.length ? '#eaf1ff' : '#6b7ea8'; g.font = '600 23px system-ui, sans-serif'; g.fillText(clip(g, r, w), x, 140 + i * 62);
      });
    };
    const half = (p.W - 100) / 2;
    col(36, half, 'TODAY\'S AGENDA', (tv.agenda || []).map((e) => e.t + '  ' + e.title), 'No meetings planned');
    col(64 + half, half, 'WORKING NOW', (tv.working || []).map((t) => (t.who ? t.who.split(' ')[0] + ': ' : '') + t.title), 'Everyone is free');
    const chips = [['Leads', board.leads], ['Sales', board.sales], ['Hot', tv.hot], ['Approvals', tv.approvals], ['Tickets', tv.tickets]];
    const cw = (p.W - 72) / chips.length;
    chips.forEach(([l, val], i) => {
      const x = 36 + i * cw;
      g.fillStyle = '#7f97c6'; g.font = '500 22px system-ui, sans-serif'; g.fillText(l, x, p.H - 128);
      g.fillStyle = (l === 'Approvals' || l === 'Hot') && Number(val) > 0 ? '#ffb95e' : '#eaf1ff'; g.font = '800 52px system-ui, sans-serif'; g.fillText(String(val ?? 0), x, p.H - 98);
    });
    const hf = (tv.handoffs || [])[Math.floor(Date.now() / 6000) % Math.max(1, (tv.handoffs || []).length)];
    g.fillStyle = '#4fe0a6'; g.font = '600 22px system-ui, sans-serif'; g.fillText(clip(g, hf ? 'Handed over to ' + hf.to + ': ' + hf.title : 'Revenue today ' + money(board.revenue), p.W - 72), 36, p.H - 36);
  }
  p.texture.needsUpdate = true;
}

function drawClock(force) {
  const p = panels.clock; if (!p) return;
  const now = new Date(), key = now.getHours() + ':' + now.getMinutes();
  if (!force && key === lastClock) return;
  lastClock = key;
  const c = THEMES[themeName()], g = p.ctx, R = p.W / 2;
  g.clearRect(0, 0, p.W, p.H);
  g.fillStyle = c.boardBg; g.beginPath(); g.arc(R, R, R - 6, 0, Math.PI * 2); g.fill();
  g.strokeStyle = accent(); g.lineWidth = 8; g.stroke();
  g.strokeStyle = c.boardDim; g.lineWidth = 5;
  for (let i = 0; i < 12; i++) { const a = (i / 12) * Math.PI * 2; g.beginPath(); g.moveTo(R + Math.sin(a) * (R - 26), R - Math.cos(a) * (R - 26)); g.lineTo(R + Math.sin(a) * (R - 14), R - Math.cos(a) * (R - 14)); g.stroke(); }
  const hand = (a, len, w, col) => { g.strokeStyle = col; g.lineWidth = w; g.lineCap = 'round'; g.beginPath(); g.moveTo(R, R); g.lineTo(R + Math.sin(a) * len, R - Math.cos(a) * len); g.stroke(); };
  hand(((now.getHours() % 12) + now.getMinutes() / 60) / 12 * Math.PI * 2, R * 0.48, 10, c.boardInk);
  hand(now.getMinutes() / 60 * Math.PI * 2, R * 0.72, 7, c.boardInk);
  p.texture.needsUpdate = true;
}

function roundRect(g, x, y, w, h, r) { g.beginPath(); g.moveTo(x + r, y); g.arcTo(x + w, y, x + w, y + h, r); g.arcTo(x + w, y + h, x, y + h, r); g.arcTo(x, y + h, x, y, r); g.arcTo(x, y, x + w, y, r); g.closePath(); }
function clip(g, text, max) { text = String(text); if (g.measureText(text).width <= max) return text; let t = text; while (t.length > 4 && g.measureText(t + '…').width > max) t = t.slice(0, -1); return t + '…'; }

function place(el, world, w, h) {
  v.copy(world).project(camera);
  const hide = v.z > 1 || v.x < -1.15 || v.x > 1.15 || v.y < -1.15 || v.y > 1.15;
  el.style.visibility = hide ? 'hidden' : 'visible';
  if (!hide) el.style.translate = Math.round((v.x * 0.5 + 0.5) * w) + 'px ' + Math.round((-v.y * 0.5 + 0.5) * h) + 'px';
}

// ---------------------------------------------------------------- interaction

function onClick(e) {
  if (editing) return;
  if (Math.hypot(e.clientX - downAt[0], e.clientY - downAt[1]) > 6) return; // that was a drag
  const r = canvas.getBoundingClientRect();
  mouse.set(((e.clientX - r.left) / r.width) * 2 - 1, -((e.clientY - r.top) / r.height) * 2 + 1);
  ray.setFromCamera(mouse, camera);
  if (walk.on) { walkClick(); return; }
  const hit = ray.intersectObjects([...people.values()].filter((p) => p.g.visible && p.level === viewLevel).map((p) => p.g), true)[0];
  if (!hit) return;
  let o = hit.object; while (o && !o.userData.agentId) o = o.parent;
  if (o) select(people.get(o.userData.agentId));
}

function select(p) {
  if (selected) { selected.ring.visible = false; selected.nameTag.classList.remove('sel'); }
  selected = p || null;
  document.querySelectorAll('[data-person]').forEach((b) => b.classList.toggle('on', !!p && Number(b.dataset.person) === p.a.id));
  $('peek').hidden = !p; $('feed-wrap').hidden = !!p;
  if (!p) return;
  openSide();
  if (p.level !== viewLevel) setView(p.level);
  p.ring.visible = true; p.nameTag.classList.add('sel');
  // Aim a little to the right of them, so they stay clear of the side panel.
  const t = new THREE.Vector3(p.g.position.x + (stage.clientWidth > 900 ? 2.2 : 0), 1 + (p.level || 0) * FH, p.g.position.z);
  flyTo = { target: t, pos: t.clone().add(new THREE.Vector3(5, 7.5, 11.5)) };
  fillPeek(p, null);
  loadPeek(p);
}

// ---------------------------------------------------------------- avatar editor

const hex6 = (n) => '#' + n.toString(16).padStart(6, '0');
const AV_HAIR = [['short', 'Short'], ['side', 'Side parting'], ['bald', 'Bald'], ['bun', 'Bun'], ['long', 'Long'], ['bob', 'Bob'], ['pony', 'Ponytail'], ['curly', 'Curly'], ['turban', 'Turban']];
const AV_OUTFIT = [['shirt', 'Shirt'], ['polo', 'Polo'], ['kurta', 'Kurta'], ['blazer', 'Blazer']];

/** What the preset look gives this person today, so the editor starts from what you already see. */
function avatarDefaults(a, index) {
  const look = Number.isInteger(a.look) ? a.look : index, idx = a.id || index, spec = lookOf(look);
  return {
    fem: !!spec.fem, hair: spec.hair, hair_color: (look * 3 + idx) % HAIR.length, skin: (look + idx) % SKIN.length, beard: spec.beard, glasses: !!spec.glasses,
    outfit: spec.outfit, trousers: 0, shoes: (idx + look) % SHOES.length, height: 1, badge: true, watch: idx % 2 === 0, color: a.color,
  };
}

/** Rebuild one person's body in place after their look changed. */
function rebuildPerson(p) {
  const old = p.g, pos = old.position.clone(), rot = old.rotation.y, vis = old.visible, ud = old.userData.agentId;
  const look = Number.isInteger(p.a.look) ? p.a.look : 0;
  const c = makeCharacter({ color: p.a.color, look, index: p.a.id || 0, you: p.a.you, headset: !!p.a.reception, av: p.a.avatar || undefined });
  old.parent?.remove(old);
  c.g.position.copy(pos); c.g.rotation.y = rot; c.g.visible = vis; c.g.userData.agentId = ud;
  (old.parent || root()).add(c.g);
  Object.assign(p, { g: c.g, body: c.body, head: c.head, armL: c.armL, armR: c.armR, legL: c.legL, legR: c.legR, ring: c.ring, shirt: c.shirt, eyes: c.eyes });
  pose(p, p.mode === 'sit' ? 'sit' : 'stand');
  p.ring.visible = selected === p;
  refreshPerson(p);
}

function initAvatarEditor() {
  const dlg = $('dlg-avatar'), btn = $('peek-avatar');
  if (!dlg || !btn || !DATA.canEdit) return;
  const form = {}; let target = null, pv = null;
  const body = dlg.querySelector('.av-fields');
  const mk = (tag, cls, txt) => { const e = document.createElement(tag); if (cls) e.className = cls; if (txt) e.textContent = txt; return e; };
  const row = (label, el) => { const r = mk('div', 'av-row'); r.append(mk('label', 'f', label), el); body.appendChild(r); return r; };
  const seg = (key, opts) => { const w = mk('div', 'seg'); opts.forEach(([v, t]) => { const b = mk('button', '', t); b.type = 'button'; b.dataset.v = v; b.onclick = () => { form[key] = v; sync(); }; w.appendChild(b); }); w.dataset.key = key; return w; };
  const sw = (key, colors) => { const w = mk('div', 'av-sw'); colors.forEach((c, i) => { const b = mk('button'); b.type = 'button'; b.style.background = hex6(c); b.dataset.v = i; b.setAttribute('aria-label', key + ' ' + (i + 1)); b.onclick = () => { form[key] = i; sync(); }; w.appendChild(b); }); w.dataset.key = key; return w; };
  const chk = (key, label) => { const l = mk('label', 'av-chk'); const i = document.createElement('input'); i.type = 'checkbox'; i.onchange = () => { form[key] = i.checked; sync(); }; l.append(i, ' ' + label); l.dataset.key = key; return l; };
  row('Looks', seg('fem', [[false, 'Man'], [true, 'Woman']]));
  row('Hair style', seg('hair', AV_HAIR));
  row('Hair colour', sw('hair_color', HAIR));
  row('Skin', sw('skin', SKIN));
  row('Beard', seg('beard', [[0, 'None'], [1, 'Full'], [2, 'Moustache']]));
  const extras = mk('div', 'av-extras'); extras.append(chk('glasses', 'Glasses'), chk('badge', 'ID badge'), chk('watch', 'Watch')); row('Extras', extras);
  row('Clothes', seg('outfit', AV_OUTFIT));
  const col = mk('input'); col.type = 'color'; col.oninput = () => { form.color = col.value; sync(); }; col.dataset.key = 'color'; row('Clothes colour', col);
  row('Trousers', sw('trousers', TROUSERS));
  row('Shoes', sw('shoes', SHOES));
  const h = mk('input'); h.type = 'range'; h.min = 0.9; h.max = 1.1; h.step = 0.01; h.oninput = () => { form.height = +h.value; sync(); }; h.dataset.key = 'height'; row('Height', h);

  const canvas = $('av-canvas');
  function sync() {
    body.querySelectorAll('[data-key]').forEach((el) => {
      const k = el.dataset.key, v = form[k];
      if (el.classList.contains('seg')) el.querySelectorAll('button').forEach((b) => b.classList.toggle('on', String(b.dataset.v) === String(v)));
      else if (el.classList.contains('av-sw')) el.querySelectorAll('button').forEach((b) => b.classList.toggle('on', +b.dataset.v === v));
      else if (el.classList.contains('av-chk')) el.querySelector('input').checked = !!v;
      else el.value = v;
    });
    drawPreview();
  }
  function drawPreview() {
    if (!pv || !target) return;
    if (pv.c) pv.scene.remove(pv.c.g);
    pv.c = makeCharacter({ color: form.color, look: Number.isInteger(target.a.look) ? target.a.look : 0, index: target.a.id || 0, you: target.a.you, headset: !!target.a.reception, av: form });
    pose(pv.c, 'stand'); pv.scene.add(pv.c.g); pv.draw();
  }
  function startPreview() {
    if (pv) return;
    try {
      const r = new THREE.WebGLRenderer({ canvas, antialias: true, alpha: true }); r.setPixelRatio(Math.min(devicePixelRatio, 2)); r.setSize(240, 300, false);
      const scene = new THREE.Scene(); scene.add(new THREE.HemisphereLight(0xffffff, 0x8a93a8, 1.7)); const d = new THREE.DirectionalLight(0xffffff, 1.6); d.position.set(2, 4, 4); scene.add(d);
      const cam = new THREE.PerspectiveCamera(30, 240 / 300, 0.1, 50); cam.position.set(0, 1.25, 6.6); cam.lookAt(0, 1.2, 0);
      pv = { r, scene, cam, c: null, spin: 0.35, draw() { pv.r.render(pv.scene, pv.cam); } };
      const tick = () => { if (!pv) return; if (pv.c) { pv.c.g.rotation.y = pv.spin; } pv.draw(); pv.raf = requestAnimationFrame(tick); };
      pv.raf = requestAnimationFrame(tick);
      let dragX = null;
      canvas.onpointerdown = (e) => { dragX = e.clientX; canvas.setPointerCapture(e.pointerId); };
      canvas.onpointermove = (e) => { if (dragX !== null) { pv.spin += (e.clientX - dragX) * 0.012; dragX = e.clientX; } };
      canvas.onpointerup = () => { dragX = null; };
    } catch (e) { canvas.style.display = 'none'; }
  }
  function stopPreview() { if (!pv) return; cancelAnimationFrame(pv.raf); pv.r.dispose(); pv = null; }

  btn.addEventListener('click', () => {
    if (!selected) return;
    target = selected;
    const i = [...people.values()].indexOf(target);
    Object.assign(form, avatarDefaults(target.a, i), target.a.avatar || {});
    $('av-name').textContent = target.a.name;
    $('av-msg').textContent = '';
    dlg.showModal(); startPreview(); sync();
  });
  dlg.addEventListener('close', stopPreview);
  dlg.querySelectorAll('[data-close]').forEach((b) => b.addEventListener('click', () => dlg.close()));
  const send = async (payload) => {
    const token = document.querySelector('meta[name="csrf-token"]')?.content || '';
    const res = await fetch(DATA.urls.avatar.replace('__ID__', target.a.id), { method: 'POST', headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-TOKEN': token }, body: JSON.stringify(payload) });
    if (!res.ok) throw new Error('Could not save (' + res.status + ')');
    return res.json();
  };
  $('av-save').addEventListener('click', async () => {
    try {
      const r = await send(Object.assign({}, form, { fem: form.fem ? 1 : 0, glasses: form.glasses ? 1 : 0, badge: form.badge ? 1 : 0, watch: form.watch ? 1 : 0 }));
      target.a.avatar = r.avatar; target.a.color = r.color; rebuildPerson(target); dlg.close();
    } catch (e) { $('av-msg').textContent = e.message; }
  });
  $('av-reset').addEventListener('click', async () => {
    try { await send({ reset: 1 }); target.a.avatar = null; rebuildPerson(target); dlg.close(); } catch (e) { $('av-msg').textContent = e.message; }
  });
}

function fillPeek(p, d) {
  const orb = $('peek-orb'); orb.style.setProperty('--c', p.a.color); orb.textContent = p.a.name.charAt(0); orb.classList.toggle('off', !p.a.enabled);
  $('peek-name').textContent = p.a.name; $('peek-title').textContent = p.a.title + (p.a.type === 'ai' ? ' · AI employee' : p.a.you ? ' · You' : ' · Person');
  if ($('peek-edit')) $('peek-edit').href = $('peek-edit').dataset.base + '?edit=' + p.a.id;
  $('peek-now-label').textContent = p.doing ? 'Right now' : 'Working on';
  $('peek-status').textContent = p.doing || (stateOf(p.a) === 'off' ? 'Off duty' : stateOf(p.a) === 'away' ? 'Away (not signed in)' : (d ? d.status : p.a.status));
  $('peek-actions').textContent = d ? d.actions_today : p.a.actions; $('peek-queue').textContent = p.a.queued;
  $('peek-queue-label').textContent = p.a.type === 'human' ? 'chats waiting' : 'tasks waiting';
  if (!d) return;
  $('peek-active').textContent = p.a.type === 'human' ? (p.a.enabled ? 'Signed in now' : 'Not signed in') : (d.last_active ? 'Last active ' + d.last_active : 'No activity yet');
  $('peek-messages').textContent = d.messages_week; $('peek-open').href = d.url;
  const list = (boxEl, rows, empty) => {
    boxEl.textContent = '';
    if (!rows.length) { const n = document.createElement('div'); n.className = 'none'; n.textContent = empty; boxEl.appendChild(n); return; }
    rows.forEach(([text, meta]) => { const li = document.createElement('div'); li.className = 'li'; const a = document.createElement('span'); a.textContent = text; const b = document.createElement('span'); b.textContent = meta; li.append(a, b); boxEl.appendChild(li); });
  };
  $('peek-tasks-label').textContent = p.a.type === 'human' ? 'Chats in hand' : 'Tasks in hand';
  const hand = p.a.type === 'human' ? d.chats.map((c) => [c.title || 'Customer', c.status || '']) : d.tasks.map((t) => [t.title, t.status === 'working' ? 'Working' : 'Waiting']);
  list($('peek-tasks'), hand, p.a.type === 'human' ? 'No chats waiting for them.' : 'No tasks waiting. Assign one above.');
  const res = $('peek-results'); res.textContent = '';
  if (!(d.results || []).length) { const n = document.createElement('div'); n.className = 'none'; n.textContent = 'No results yet. Finished tasks are filed in the Data room.'; res.appendChild(n); }
  (d.results || []).forEach((r) => { const a = document.createElement('a'); a.className = 'li'; a.href = r.url; const t = document.createElement('span'); t.textContent = r.title; const m = document.createElement('span'); m.textContent = r.ago; a.append(t, m); res.appendChild(a); });
  list($('peek-recent'), d.recent.map((r) => [r.text, r.ago || '']), 'Nothing yet today.');
}

async function loadPeek(p) {
  try {
    const res = await fetch(p.a.peek, { headers: { Accept: 'application/json' } });
    if (res.ok && selected === p) fillPeek(p, await res.json());
  } catch (e) { /* keeps the last known details */ }
}

/** Morning standup: once everyone has walked in, each one says their line in turn (twice round, then quiet). */
let standupT = null;
function runStandup() {
  clearTimeout(standupT);
  if (!call || !Array.isArray(call.lines) || !call.lines.length) return;
  const lines = call.lines, id = call.id; let i = 0, waited = 0;
  const next = () => {
    if (!call || call.id !== id || i >= lines.length * 2) return;
    // Start when most of the team has sat down in the meeting room (or after 45 s at most).
    if (i === 0 && !still()) {
      const inCall = [...people.values()].filter((q) => q.callId === id);
      const arrived = inCall.filter((q) => q.mode !== 'walk').length;
      if (inCall.length && arrived < Math.ceil(inCall.length * 0.6) && waited < 45000) { waited += 2000; standupT = setTimeout(next, 2000); return; }
    }
    const l = lines[i % lines.length], p = people.get(l.id);
    if (p) {
      say(p, l.text, 7);
      if (sound.on && 'speechSynthesis' in window && i < lines.length) { try { const u = new SpeechSynthesisUtterance(l.text.replace(/₹/g, 'rupees ')); u.rate = 1.05; speechSynthesis.speak(u); } catch (_) { /* no voice */ } }
    }
    i++; standupT = setTimeout(next, 7600);
  };
  standupT = setTimeout(next, still() ? 500 : 4000); // give them time to walk to the meeting room
}
/** A meeting, or "come to my office": the people who were called walk there and stay until it ends. */
function applyCall() {
  if (call && call.id !== applyCall.ran) { applyCall.ran = call.id; runStandup(); }
  if (call && call.id !== applyCall.last) play2('call'); applyCall.last = call && call.id;
  const live = $('call-live');
  if (live) {
    live.hidden = !call;
    if (call) { $('call-kind').textContent = call.type === 'visit' ? 'In your office' : 'Meeting in progress'; $('call-topic').textContent = call.topic; }
  }
  const spots = call ? [...(call.type === 'meeting' ? [...((SPOTS.meeting || {}).seats || []), ...callSpots.meeting] : callSpots.visit)] : [];
  const taken = new Set([...people.values()].filter((q) => call && q.callId === call.id).map((q) => q.at || q.next));
  people.forEach((p) => {
    const wanted = !!call && call.ids.includes(p.a.id) && p.g.visible && p.a.enabled && !(call.type === 'visit' && p.a.you);
    if (wanted && p.callId !== call.id) {
      const spot = spots.find((x) => !taken.has(x));
      if (!spot) return; // the room is full
      taken.add(spot);
      p.callId = call.id; p.goal = 'call';
      go(p, spot, call.type === 'meeting' ? 'In the meeting: ' + call.topic : 'With the Director: ' + call.topic);
    } else if (!wanted && p.goal === 'call') {
      p.callId = null; p.goal = 'desk';
      go(p, null, '');
      refreshPerson(p);
    }
  });
}

/** The copier flashes and pushes sheets out while a print job runs, and a few sheets stay in the tray. */
function tickPrinter() {
  if (!printer) return;
  const now = performance.now(), on = now < printer.until;
  printer.led.emissiveIntensity = on ? 1.2 + Math.sin(now / 90) * 0.9 : 0.15;
  printer.led.color.set(on ? 0x22c55e : 0x16a34a);
  printer.sheet.visible = on;
  if (on) { const k = ((now / 700) % 1); printer.sheet.position.z = 0.28 + k * 0.22; printer.sheet.position.y = 0.215 - k * 0.01; }
  printer.stack.scale.y += ((printer.shown ? 1 + printer.shown * 0.5 : 0.2) - printer.stack.scale.y) * 0.05;
}

/** A print job just finished: the employee who made it walks to the printer, and it runs. */
function onPrint(j) {
  if (!j || !j.id || j.id <= lastPrint) return;
  const fresh = lastPrint !== 0 || (j.age !== undefined && j.age < 30);
  lastPrint = j.id;
  if (!fresh || !printer) return;
  sfx('print');
  printer.until = performance.now() + (j.status === 'sent' ? 9000 : 3000);
  printer.shown = Math.min(6, printer.shown + 1);
  setTimeout(() => { printer.shown = 0; }, 40000);
  const p = j.agent_id && people.get(j.agent_id);
  if (p && p.g.visible && SPOTS.printer && !still() && p.goal !== 'call') { p.goal = 'print'; go(p, SPOTS.printer, j.status === 'sent' ? 'Collecting the printout' : 'Checking the printout'); }
}

// ---------------------------------------------------------------- layout editor

/** Drag rooms, areas and desks with the mouse or a finger; they snap to half a metre. Saved on the server, then the office reloads. */
function initLayoutEditor() {
  const btn = $('layout-edit'), bar = $('layout-bar');
  if (!btn || !bar || !DATA.canEdit) { btn?.remove(); bar?.remove(); return; }
  const info = $('layout-info');
  editBox = new THREE.Box3Helper(new THREE.Box3(), 0x2dd4bf); editBox.visible = false; scene.add(editBox);

  const pick = (e) => {
    const r = canvas.getBoundingClientRect();
    mouse.set(((e.clientX - r.left) / r.width) * 2 - 1, -((e.clientY - r.top) / r.height) * 2 + 1);
    ray.setFromCamera(mouse, camera);
    const hit = ray.intersectObjects(draggables.filter((d) => (d.level || 0) === (viewLevel === 'all' ? 0 : viewLevel)).map((d) => d.g), true)[0];
    if (!hit) return null;
    let o = hit.object; while (o && !o.userData.drag) o = o.parent;
    return o ? o.userData.drag : null;
  };
  const floorPoint = (e) => {
    const r = canvas.getBoundingClientRect();
    mouse.set(((e.clientX - r.left) / r.width) * 2 - 1, -((e.clientY - r.top) / r.height) * 2 + 1);
    ray.setFromCamera(mouse, camera);
    const pt = new THREE.Vector3();
    return ray.ray.intersectPlane(new THREE.Plane(new THREE.Vector3(0, 1, 0), -(viewLevel === 'all' ? 0 : viewLevel) * FH), pt) ? pt : null;
  };
  const outline = (d) => { if (!d) { editBox.visible = false; return; } editBox.box.setFromObject(d.g); editBox.visible = true; };
  const place = (d) => d.g.position.set(d.pos0.x + d.cur[0] - d.base[0], d.pos0.y, d.pos0.z + d.cur[1] - d.base[1]);

  const setEditing = (on) => {
    editing = on; bar.hidden = !on; btn.classList.toggle('on', on);
    labels.style.visibility = on ? 'hidden' : '';
    if (on) { select(null); topView(); info.textContent = 'Drag a room, an area or a desk. Everything snaps to half a metre.'; }
    else { outline(null); }
  };
  btn.addEventListener('click', () => { if (editing) { location.reload(); } else setEditing(true); });
  $('layout-cancel').addEventListener('click', () => location.reload());
  const send = async (layout) => {
    const t = document.querySelector('meta[name="csrf-token"]')?.content || '';
    const r = await fetch(DATA.urls.layout, { method: 'POST', headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-TOKEN': t }, body: JSON.stringify({ layout }) });
    if (!r.ok) throw new Error('save failed');
  };
  $('layout-save').addEventListener('click', async () => {
    const layout = {};
    draggables.forEach((d) => { if (d.cur[0] || d.cur[1]) layout[d.key] = d.cur; });
    info.textContent = 'Saving...';
    try { await send(layout); location.reload(); } catch (e) { info.textContent = 'Could not save. Check your connection and try again.'; }
  });
  $('layout-reset').addEventListener('click', async () => {
    if (!confirm('Put every room, area and desk back to the automatic layout?')) return;
    try { await send({}); location.reload(); } catch (e) { info.textContent = 'Could not reset.'; }
  });

  canvas.addEventListener('pointerdown', (e) => {
    if (!editing || e.button > 0) return;
    const d = pick(e), pt = floorPoint(e);
    if (!d || !pt) return;
    dragging = { d, start: pt, from: [...d.cur] };
    controls.enabled = false; canvas.setPointerCapture(e.pointerId); canvas.style.cursor = 'grabbing';
    outline(d); info.textContent = d.label + ': drag to move';
  }, true);
  canvas.addEventListener('pointermove', (e) => {
    if (!editing) return;
    if (!dragging) { const d = pick(e); if (d !== editHover) { editHover = d; outline(d); canvas.style.cursor = d ? 'grab' : ''; if (d) info.textContent = d.label; } return; }
    const pt = floorPoint(e); if (!pt) return;
    const snap = (v) => Math.round(v * 2) / 2, lim = 80;
    dragging.d.cur = [Math.max(-lim, Math.min(lim, snap(dragging.from[0] + pt.x - dragging.start.x))), Math.max(-lim, Math.min(lim, snap(dragging.from[1] + pt.z - dragging.start.z)))];
    place(dragging.d); outline(dragging.d); layoutDirty = true;
    info.textContent = dragging.d.label + ': moved ' + (dragging.d.cur[0] - dragging.d.base[0]).toFixed(1) + ' m across, ' + (dragging.d.cur[1] - dragging.d.base[1]).toFixed(1) + ' m up/down';
  });
  const end = () => { if (dragging) { dragging = null; controls.enabled = true; canvas.style.cursor = editing ? 'grab' : ''; } };
  canvas.addEventListener('pointerup', end); canvas.addEventListener('pointercancel', end);
  window.addEventListener('keydown', (e) => { if (e.key === 'Escape' && editing) location.reload(); });
}

function onPulse(d) {
  if (d && d.print) onPrint(d.print);
  if (!d) return;
  if ($('needs-you') && typeof d.needs_you === 'number') $('needs-you').textContent = d.needs_you;
  let onDuty = 0;
  (d.agents || []).forEach((u) => {
    const p = people.get(u.id); if (!p) return;
    Object.assign(p.a, { live: !!u.live, enabled: u.enabled !== false && u.enabled !== 0, status: u.status || 'Ready for work', actions: u.actions, queued: u.queued, tasks: u.tasks || [], done: u.done || 0 });
    if (p.a.enabled) onDuty++;
    refreshPerson(p);
  });
  if (d.tv) { tvData = d.tv; drawTv(true); }
  if (typeof d.approvals === 'number') { if (lastApprovals !== null && d.approvals > lastApprovals) sfx('chime'); lastApprovals = d.approvals; }
  if (d.agents) { if ($('on-duty')) $('on-duty').textContent = onDuty; drawRoomBoards(); }
  if (d.board) { celebrate(board, d.board); board = d.board; drawToday(); drawData(); syncGuests(); onPlayPulse(); document.querySelectorAll('[data-board]').forEach((el) => { const val = board[el.dataset.board]; if (val !== undefined) el.textContent = el.dataset.money ? money(val) : val; }); }
  if (d.call !== undefined && d.call !== null) { const next = d.call || null; if ((next && next.id) !== (call && call.id)) { call = next; applyCall(); } }
  if (d.notices) { notices = d.notices; drawNotices(); document.dispatchEvent(new CustomEvent('pilot:notices', { detail: notices })); }
  if (selected && ++beats % 2 === 0) loadPeek(selected);
}

function homeView() {
  const aspect = stage.clientWidth && stage.clientHeight ? stage.clientWidth / stage.clientHeight : 1.4;
  const lv = viewLevel === 'all' ? LEVELS * 0.45 : viewLevel;
  const target = new THREE.Vector3(0, lv * FH, bounds.cz + 2.2);
  const dist = THREE.MathUtils.clamp(Math.max((bounds.halfW * 2 * 1.66) / aspect, bounds.depth * 1.42) * (viewLevel === 'all' ? 1.3 : 1), 24, 170);
  return { target, pos: target.clone().add(new THREE.Vector3(0.36, 0.62, 0.7).normalize().multiplyScalar(dist)) };
}
function resetView(now) {
  const h = homeView();
  if (now) { camera.position.copy(h.pos); controls.target.copy(h.target); controls.update(); } else flyTo = h;
}
function topView() { // floor-plan view from above
  const h = homeView(), aspect = stage.clientWidth / Math.max(1, stage.clientHeight);
  const height = Math.max((bounds.halfW * 2) / aspect, bounds.depth) * 1.62;
  flyTo = { target: h.target, pos: h.target.clone().add(new THREE.Vector3(0, height, height * 0.22)) };
}
function zoom(f) {
  const dir = camera.position.clone().sub(controls.target);
  const len = THREE.MathUtils.clamp(dir.length() * f, controls.minDistance, controls.maxDistance);
  flyTo = { pos: controls.target.clone().add(dir.setLength(len)), target: controls.target.clone() };
}

function resize() {
  const w = stage.clientWidth, h = stage.clientHeight;
  if (!w || !h) return;
  renderer.setSize(w, h, false);
  camera.aspect = w / h;
  camera.fov = w / h < 1.25 ? 46 : 34; // narrow screens need a wider lens to fit the floor
  camera.updateProjectionMatrix();
}

let slow = 0, shadowAcc = 0;
function frame() {
  if (document.hidden) return; // nothing to draw while the window is minimised or in the tray: no CPU or GPU used
  autoQuality();
  if (lite) { const nowMs = performance.now(); if (nowMs - lastFrameAt < 30) return; lastFrameAt = nowMs; }
  tickPrinter(clock.running ? 0.016 : 0);
  const dt = Math.min(clock.getDelta(), 0.05);
  if (flyTo) {
    const k = reduced ? 1 : Math.min(1, dt * 4);
    camera.position.lerp(flyTo.pos, k); controls.target.lerp(flyTo.target, k);
    if (camera.position.distanceTo(flyTo.pos) < 0.05) flyTo = null;
  }
  const camMoved = controls.update();
  people.forEach((p) => animate(p, dt));
  tickWorld(dt);
  if (editing) { people.forEach((p) => { p.g.visible = false; }); guests.forEach((g) => { if (g.c) g.c.g.visible = false; if (g.baked) g.baked.visible = false; }); } // nobody walks around while you rearrange
  if (selected && !reduced) selected.ring.scale.setScalar(1 + Math.sin(clock.elapsedTime * 3) * 0.06);
  if ((slow += dt) > 1) { slow = 0; drawTv(false); drawClock(false); }
  // Refresh shadows only ~8 times a second, and immediately while the camera or layout moves, instead of every
  // frame. People's soft ground shadows a few frames stale are invisible to the eye but save a lot of GPU.
  shadowAcc += dt;
  if (camMoved || flyTo || editing || shadowAcc > 0.12) { renderer.shadowMap.needsUpdate = true; shadowAcc = 0; }
  renderer.render(scene, camera);

  // Labels are plain DOM over the canvas. Moving dozens of them every frame is what makes a modest PC lag,
  // so when the camera is still we refresh them ~18 times a second instead of 60; while dragging or flying
  // (camMoved) they update every frame so they stay glued to people.
  labelAcc += dt;
  if (!camMoved && !flyTo && labelAcc < 0.055) return;
  labelAcc = 0;
  const w = stage.clientWidth, h = stage.clientHeight;
  const names = prefs().office_names !== false, bubbles = prefs().office_bubbles !== false;
  // How much writing to show: fewer labels when looking at the whole office, everything when close up.
  const dist = camera.position.distanceTo(controls.target), lm = labelMode();
  const far = lm === 'less' ? dist > 18 : lm === 'all' ? false : dist > 34;
  const near = lm === 'all' ? true : lm === 'less' ? dist < 14 : dist < 24;
  stage.classList.toggle('lbl-far', far); stage.classList.toggle('lbl-near', near);
  people.forEach((p) => {
    const lvl = p.player ? walk.viewOf() : p.level;
    const here = viewLevel !== 'all' && lvl === viewLevel;
    const show = here && p.g.visible && (names || p === selected);
    p.nameTag.hidden = !show;
    const seated = p.mode === 'sit' || p.mode === 'sofa' || p.mode === 'rest';
    head.set(p.g.position.x, (seated ? 1.6 : 2.0) * 1.2 + 0.22 + (p.player ? p.g.position.y : (p.level || 0) * FH), p.g.position.z);
    if (show) { p.nameTag.classList.toggle('mini', far && p !== selected); place(p.nameTag, head, w, h); }
    const speaking = p.talkText && p.talkUntil > clock.elapsedTime;
    // Status lines ("Replying to Ramesh…") only close up or for the selected person; things said out loud always.
    const text = (speaking ? p.talkText : '') || (p.player ? '' : (near || p === selected) ? (p.doing || ((p.a.live || p === selected) && p.a.enabled ? p.a.status : '')) : '');
    const talk = here && p.g.visible && !!text && (bubbles || p === selected || speaking) && !(p.goal === 'call' && p !== selected) && (!far || p === selected || speaking); // one strip says what the meeting is about
    p.say.hidden = !talk;
    if (talk) { if (p.say.textContent !== text) p.say.textContent = text; p.say.classList.toggle('break', !!p.doing); place(p.say, head, w, h); }
  });
  guestTags(w, h, names);
  if (staff) { staff.tag.hidden = !(staff.c.g.visible && names && viewLevel === 0); if (!staff.tag.hidden) { head.set(staff.c.g.position.x, 2.62, staff.c.g.position.z); place(staff.tag, head, w, h); }
    staff.say.hidden = !staff.text || viewLevel !== 0; if (staff.text) { if (staff.say.textContent !== staff.text) staff.say.textContent = staff.text; place(staff.say, head, w, h); } }
  placeWalkUi(w, h);
  zoneTags.forEach((z) => {
    const minor = !z.el.classList.contains('room') || z.el.classList.contains('zone'); // "OPEN DESKS", "FOCUS 1", the floor line: only close up
    const on = (viewLevel === 'all' ? !!z.outdoor : (z.level || 0) === viewLevel) && (lm === 'all' || !minor || near || z.el.classList.contains('warn'));
    z.el.style.display = on && !z.el.hidden ? '' : 'none'; if (on) place(z.el, z.pos, w, h);
  });
}
/** A new sale: confetti over the office, a bell, and the team cheers. A new lead: a soft chime. */
function celebrate(prev, next) {
  if (!prev || prev.sales === undefined) return;
  const sold = (next.sales || 0) - (prev.sales || 0), leads = (next.leads || 0) - (prev.leads || 0);
  if (sold > 0) {
    if (!still()) {
      const box = document.createElement('div'); box.className = 'confetti'; box.setAttribute('aria-hidden', 'true');
      const cols = ['#16a34a', '#f59e0b', '#2f6fed', '#e11d48', '#8b5cf6', '#06b6d4'];
      box.innerHTML = Array.from({ length: 70 }, (_, i) => `<i style="left:${Math.random() * 100}%;background:${cols[i % cols.length]};animation-delay:${Math.random() * 0.6}s;animation-duration:${2.2 + Math.random() * 1.6}s;transform:rotate(${Math.random() * 360}deg)"></i>`).join('');
      stage.appendChild(box); setTimeout(() => box.remove(), 4500);
    }
    const banner = document.createElement('div'); banner.className = 'win-banner'; banner.textContent = sold === 1 ? '🎉 New order!' : '🎉 ' + sold + ' new orders!';
    stage.appendChild(banner); setTimeout(() => banner.remove(), 4200);
    try { play2('ring', 1); } catch (_) { /* sound off */ }
    [...people.values()].filter((p) => p.g.visible && p.a.enabled).slice(0, 6).forEach((p, i) => setTimeout(() => say(p, ['Yes! 🎉', 'Great work!', 'Another one!', 'Well done team!', 'Shabash!', '👏'][i % 6], 3.5), i * 260));
  } else if (leads > 0) {
    try { play2('ring', 0.4); } catch (_) { /* sound off */ }
  }
}
function labelMode() { try { return localStorage.getItem('pilot-office-labels') || 'auto'; } catch (_) { return 'auto'; } }
/** Labels button: Auto (by zoom) → Fewer → All. */
function labelsButton() {
  const bar = stage.querySelector('.hud-tools'); if (!bar || bar.querySelector('#labels-mode')) return;
  const b = document.createElement('button'); b.type = 'button'; b.className = 'btn icon'; b.id = 'labels-mode';
  b.innerHTML = '<svg class="i" viewBox="0 0 24 24"><path d="M4 7V5h16v2M9 19h6M12 5v14"/></svg><span class="lbl-mode"></span>';
  const NAMES = { auto: 'Labels: automatic (fewer when zoomed out)', less: 'Labels: fewer', all: 'Labels: all' };
  const paint = () => { const m = labelMode(); b.title = NAMES[m] + '. Click to change.'; b.setAttribute('aria-label', NAMES[m]); b.querySelector('.lbl-mode').textContent = m === 'auto' ? 'A' : m === 'less' ? '−' : '+'; };
  b.addEventListener('click', () => { const order = ['auto', 'less', 'all'], m = order[(order.indexOf(labelMode()) + 1) % 3]; try { localStorage.setItem('pilot-office-labels', m); } catch (_) { /* this page only */ } paint(); window.pilot?.toast?.(NAMES[m] + '.'); });
  paint();
  bar.insertBefore(b, bar.querySelector('#cam-top') || null);
}

// ---------------------------------------------------------------- sound and light mode (phones)

/** A quiet office: air-conditioning hum, keyboard clicks (more when more people are working), a printer whirr and a soft chime. Off until the person taps the speaker. */
const sound = { ctx: null, on: false, master: null, timer: 0 };
function soundStart() {
  if (!sound.ctx) {
    const AC = window.AudioContext || window.webkitAudioContext; if (!AC) return false;
    const ctx = sound.ctx = new AC(), master = sound.master = ctx.createGain(); master.gain.value = 0.7; master.connect(ctx.destination);
    const len = ctx.sampleRate * 2, buf = ctx.createBuffer(1, len, ctx.sampleRate), d = buf.getChannelData(0); let last = 0;
    for (let i = 0; i < len; i++) { const w = Math.random() * 2 - 1; last = (last + 0.02 * w) / 1.02; d[i] = last * 3.5; } // brown noise
    sound.noise = buf;
    const hum = ctx.createBufferSource(); hum.buffer = buf; hum.loop = true;
    const lp = ctx.createBiquadFilter(); lp.type = 'lowpass'; lp.frequency.value = 380;
    const hg = ctx.createGain(); hg.gain.value = 0.05; hum.connect(lp); lp.connect(hg); hg.connect(master); hum.start();
  }
  sound.ctx.resume(); sound.on = true; clearTimeout(sound.timer); typingLoop();
  return true;
}
function soundStop() { sound.on = false; clearTimeout(sound.timer); if (sound.ctx) sound.ctx.suspend(); }
function blip(freq, dur, type, vol, when) {
  const c = sound.ctx, t = c.currentTime + (when || 0), o = c.createOscillator(), g = c.createGain();
  o.type = type; o.frequency.value = freq; g.gain.setValueAtTime(0.0001, t); g.gain.exponentialRampToValueAtTime(vol, t + 0.02); g.gain.exponentialRampToValueAtTime(0.0001, t + dur);
  o.connect(g); g.connect(sound.master); o.start(t); o.stop(t + dur + 0.05);
}
function click(vol = 1) {
  const c = sound.ctx, src = c.createBufferSource(); src.buffer = sound.noise; src.playbackRate.value = 3 + Math.random() * 3;
  const hp = c.createBiquadFilter(); hp.type = 'highpass'; hp.frequency.value = 1800; const g = c.createGain(); const t = c.currentTime;
  g.gain.setValueAtTime(0.5 * vol, t); g.gain.exponentialRampToValueAtTime(0.0001, t + 0.04);
  src.connect(hp); hp.connect(g); g.connect(sound.master); src.start(t, Math.random()); src.stop(t + 0.05);
}
function typingLoop() {
  if (!sound.on) return;
  const busy = [...people.values()].filter((p) => p.g.visible && p.mode === 'sit' && stateOf(p.a) === 'busy').length;
  const vol = typingNear();
  if (busy && vol > 0.06 && document.visibilityState === 'visible') { const n = 1 + Math.floor(Math.random() * 3); for (let i = 0; i < n; i++) setTimeout(() => sound.on && click(vol), i * 90); }
  sound.timer = setTimeout(typingLoop, busy ? Math.max(160, 900 / Math.sqrt(busy)) + Math.random() * 300 : 1500);
}
function sfx(kind) {
  if (!sound.on || !sound.ctx) return;
  if (kind === 'chime') { blip(880, 0.5, 'sine', 0.12); blip(1318, 0.7, 'sine', 0.1, 0.16); }
  if (kind === 'print') for (let i = 0; i < 14; i++) blip(150 + (i % 2) * 40, 0.18, 'sawtooth', 0.025, i * 0.2);
}

/** Light mode: no shadows, a smaller picture and 30 frames a second, so phones and old laptops stay smooth. */
let lite = false, lastFrameAt = 0, labelAcc = 0;
// On a PC that cannot keep up (under ~30 frames a second in the first seconds), switch to smooth mode by itself,
// unless the person has chosen a mode before.
const autoQ = { on: false, start: 0, prev: 0, gaps: [] };
function autoQuality() {
  if (!autoQ.on) return;
  const now = performance.now();
  if (!autoQ.start) { autoQ.start = now + 1500; autoQ.prev = now; return; } // let the first heavy frames pass
  if (now < autoQ.start) { autoQ.prev = now; return; }
  autoQ.gaps.push(now - autoQ.prev); autoQ.prev = now;
  if (now - autoQ.start < 3500) return;
  autoQ.on = false;
  const g = autoQ.gaps.sort((a, b) => a - b), median = g[Math.floor(g.length / 2)] || 0;
  if (median > 30 && !lite) {
    setLite(true, false);
    if (window.pilot && pilot.toast) pilot.toast('This computer is running the office slowly, so smooth mode is on. You can switch it off with the lightning button above the office.');
  }
}
function setLite(on, save) {
  lite = on;
  renderer.shadowMap.enabled = !on; sun.castShadow = !on;
  renderer.setPixelRatio(on ? 1 : Math.min(window.devicePixelRatio || 1, 1.5));
  scene.traverse((o) => { if (o.material) [].concat(o.material).forEach((m) => { m.needsUpdate = true; }); });
  resize();
  const b = $('lite-mode'); if (b) { b.classList.toggle('on', on); b.title = on ? 'Smooth mode is on (no shadows). Click for full quality.' : 'Full quality. Click for smooth mode (no shadows) on slow devices.'; }
  if (save) { try { localStorage.setItem('pilot-lite', on ? '1' : '0'); } catch (e) { /* not saved */ } }
}
function initSoundAndLite() {
  const sb = $('sound-toggle');
  if (sb) sb.addEventListener('click', () => {
    if (sound.on) soundStop(); else if (!soundStart()) return;
    sb.classList.toggle('on', sound.on); sb.setAttribute('aria-pressed', String(sound.on)); sb.title = sound.on ? 'Office sound is on. Click to mute.' : 'Turn on soft office sound';
    if (sound.on) sfx('chime');
  });
  document.addEventListener('visibilitychange', () => { if (document.hidden && sound.on) sound.ctx.suspend(); else if (sound.on) sound.ctx.resume(); });
  let saved = null; try { saved = localStorage.getItem('pilot-lite'); } catch (e) { saved = null; }
  const small = window.matchMedia && (matchMedia('(max-width: 760px)').matches || matchMedia('(pointer: coarse)').matches);
  setLite(saved === null ? !!small : saved === '1', false);
  autoQ.on = saved === null && !small;
  const lb = $('lite-mode'); if (lb) lb.addEventListener('click', () => setLite(!lite, true));
}

// ---------------------------------------------------------------- v11.5: client lounge, the building outside, walk mode

/** A sliding glass door. axis 'x': the door runs along x at depth z. Opens when someone comes near, unless locked. */
function slidingDoor(cx, z, width, axis, opts = {}) {
  const half = width / 2, panels = [];
  const glass = M.doorGlass || M.glass;
  [-1, 1].forEach((s) => {
    const g = new THREE.Group(); g.position.set(cx + s * half / 2, 0, z); root().add(g);
    box(half - 0.04, 2.6, 0.05, glass, 0, 1.32, 0, g, false);
    box(half - 0.04, 0.06, 0.08, M.metal, 0, 2.64, 0, g, false); box(0.05, 2.6, 0.08, M.metal, s * (half / 2 - 0.05), 1.32, 0, g, false);
    panels.push({ g, s });
  });
  const lamp = new THREE.MeshStandardMaterial({ color: 0x22c55e, emissive: 0x22c55e, emissiveIntensity: 0.9 });
  if (opts.locked !== undefined) box(0.3, 0.08, 0.06, lamp, cx + half + 0.25, 1.5, z + 0.05, undefined, false);
  const d = { seg: [cx - half, z, cx + half, z], panels, cx, half, open: 0, auto: opts.auto !== false, locked: !!opts.locked, kind: opts.kind || 'door', lamp, level: buildLevel };
  d.base = [cx, z];
  DOORS.push(d);
  return d;
}

function buildClientLounge(H) {
  const z0 = bounds.lounge0 + 0.25, z1 = bounds.front - 0.3, x0 = -H + 0.35, x1 = Math.max(-H + 12, Math.min(6.2, H - 9));
  const cz = (z0 + z1) / 2;
  rug(x1 - x0 - 0.3, z1 - z0 - 0.3, (x0 + x1) / 2, cz, M.loungeFloor);
  zoneTag('CLIENT LOUNGE', (x0 + x1) / 2, 3.25, z0 + 0.2, 'room zone');
  // The refreshment bar along the wall: tea, coffee, snacks and water for waiting clients.
  const bx = x0 + 1.3, bz0 = z0 + 0.8, bz1 = z1 - 0.7, bcz = (bz0 + bz1) / 2, blen = bz1 - bz0;
  box(0.8, 1.02, blen, M.wood, bx, 0.51, bcz); box(0.98, 0.06, blen + 0.1, M.deskTop, bx, 1.05, bcz);
  box(0.03, 0.05, blen - 0.2, M.glow, bx + 0.42, 0.8, bcz, undefined, false);
  box(0.5, 0.56, 0.44, M.dark, bx - 0.08, 1.36, bz0 + 0.45); box(0.22, 0.08, 0.22, M.glow, bx + 0.1, 1.22, bz0 + 0.45, undefined, false); // coffee machine
  cyl(0.17, 0.19, 0.44, M.metal, bx - 0.05, 1.3, bz0 + 1.35, 16); cyl(0.035, 0.035, 0.1, M.dark, bx + 0.16, 1.17, bz0 + 1.35, 8); // tea urn
  [0xf59e0b, 0xef4444, 0x22c55e].forEach((c, i) => { cyl(0.1, 0.1, 0.26, M.jar, bx - 0.05, 1.21, bz0 + 2.1 + i * 0.34, 14); cyl(0.105, 0.105, 0.04, new THREE.MeshStandardMaterial({ color: c, roughness: 0.5 }), bx - 0.05, 1.36, bz0 + 2.1 + i * 0.34, 14); }); // snack jars
  cyl(0.24, 0.24, 0.025, M.white, bx, 1.095, bz0 + 3.3, 20); [[-0.08, 0], [0.08, 0.05], [0, -0.09], [0.02, 0.1]].forEach(([dx, dz]) => cyl(0.05, 0.05, 0.03, M.cookie, bx + dx, 1.12, bz0 + 3.3 + dz, 10)); // biscuits
  for (let i = 0; i < 6 && bz1 - 0.3 - i * 0.15 > bz0 + 3.7; i++) cyl(0.045, 0.04, 0.09, M.white, bx + 0.22, 1.125, bz1 - 0.3 - i * 0.15, 10); // cups
  cyl(0.2, 0.2, 0.5, M.water, bx - 0.1, 1.33, bz1 - 1.5, 16); // water dispenser
  const menu = panel('menu', Math.min(3.0, blen - 0.6), 1.0, 640, x0 + 0.06, 2.25, bcz, Math.PI / 2);
  drawMenu(menu);
  MARKS.bar = [bx + 1.15, bcz]; MARKS.barStaff = [x0 + 0.42, bcz];
  const stools = [];
  for (let z = bz0 + 0.55; z < bz1 - 0.3 && stools.length < 6; z += 1.05) {
    cyl(0.21, 0.21, 0.07, M.chair, bx + 0.92, 0.66, z, 16); cyl(0.03, 0.03, 0.62, M.metal, bx + 0.92, 0.32, z, 8); cyl(0.22, 0.24, 0.03, M.metal, bx + 0.92, 0.02, z, 16);
    const cup = cyl(0.045, 0.04, 0.09, M.white, bx + 0.3, 1.125, z, 10); cup.visible = false;
    stools.push({ pos: [bx + 0.92, z], face: -Math.PI / 2, cup, serve: [bx + 1.6, z] });
  }
  // Sofa pods around low tables, each on a glowing floor ring.
  const seats = [];
  const room = x1 - (bx + 2.2);
  const pods = Math.max(1, Math.min(3, Math.floor(room / 6.4)));
  const gap = room / pods;
  for (let i = 0; i < pods; i++) {
    const px = bx + 2.2 + gap * (i + 0.5), pz = cz;
    const ring = new THREE.Mesh(new THREE.RingGeometry(2.85, 2.98, 72), M.ringSoft); ring.rotation.x = -Math.PI / 2; ring.position.set(px, 0.056, pz); root().add(ring);
    const ring2 = new THREE.Mesh(new THREE.RingGeometry(3.2, 3.24, 72), M.ringSoft); ring2.rotation.x = -Math.PI / 2; ring2.position.set(px, 0.056, pz); root().add(ring2);
    SPIN.push({ m: ring, kind: 'pulse', ph: i }, { m: ring2, kind: 'pulse', ph: i + 1.5 });
    [-1, 1].forEach((side) => { // side -1: south sofa facing +z, side 1: north sofa facing -z
      const sz = pz + side * 1.5;
      box(3.5, 0.42, 0.9, M.loungeSofa, px, 0.21, sz); box(3.5, 0.72, 0.24, M.loungeSofa, px, 0.6, sz + side * 0.42);
      box(0.24, 0.6, 0.9, M.loungeSofa, px - 1.86, 0.3, sz); box(0.24, 0.6, 0.9, M.loungeSofa, px + 1.86, 0.3, sz);
      [-1.1, 0, 1.1].forEach((dx) => {
        const cup = cyl(0.045, 0.04, 0.09, M.white, px + dx, 0.5, pz + side * 0.3, 10); cup.visible = false;
        seats.push({ pos: [px + dx, pz + side * 1.42], face: side < 0 ? 0 : Math.PI, cup, serve: [px + dx + (dx >= 0 ? 0.55 : -0.55), pz + side * 0.82] });
      });
    });
    box(2.3, 0.06, 1.0, M.deskTop, px, 0.43, pz); box(1.9, 0.4, 0.7, M.deskLeg, px, 0.2, pz);
    box(0.34, 0.03, 0.24, M.paper, px - 0.6, 0.475, pz + 0.1, undefined, false); box(0.32, 0.03, 0.22, M.glow, px + 0.5, 0.475, pz - 0.1, undefined, false).rotation.y = 0.5; // magazines, a tablet
    plant(px - 2.6, pz + 2.4, 0.95); plant(px + 2.6, pz - 2.4, 0.95);
  }
  waitSeats = [...seats, ...stools];
}

function drawMenu(p) {
  const g = p.ctx, W = p.W, Hh = p.H;
  g.fillStyle = '#0b1530'; roundRect(g, 0, 0, W, Hh, 18); g.fill();
  g.fillStyle = '#7fe0ff'; g.font = '800 44px system-ui, sans-serif'; g.textBaseline = 'middle'; g.fillText('Refreshments', 28, 52);
  g.fillStyle = '#eaf1ff'; g.font = '600 32px system-ui, sans-serif';
  ['☕ Coffee', '🍵 Masala chai', '🍪 Snacks', '💧 Water'].forEach((t, i) => g.fillText(t, 28 + (i % 2) * (W / 2), 122 + Math.floor(i / 2) * 62));
  g.fillStyle = '#7f97c6'; g.font = '500 24px system-ui, sans-serif'; g.fillText('Complimentary for our guests', 28, Hh - 30);
  p.texture.needsUpdate = true;
}

/** The front of the building, the entrance, the street, parking, security, a garden and the city around it. */
function buildOutside() {
  const H = bounds.halfW, F = bounds.front, B = bounds.back;
  const prev = curParent; curParent = null;
  const decor = new THREE.Group(); scene.add(decor); // static things outside, merged into a few meshes at the end
  const lx1 = has('reception') ? Math.max(-H + 12, Math.min(6.2, H - 9)) : -3;
  const ex = THREE.MathUtils.clamp((lx1 + H) / 2, -H + 3, H - 3);
  entrance = { x: ex, z: F };
  // Glass front with the main doors, a glass side wall, metal frames.
  glassWall(-H, F, ex - 1.6, F, 3.2); glassWall(ex + 1.6, F, H, F, 3.2); glassWall(H, B, H, 0.6, 3.2); glassWall(H, 2.8, H, F, 3.2);
  for (let x = -H; x <= H + 0.01; x += 2.4) if (Math.abs(x - ex) > 1.8) box(0.07, 3.2, 0.1, M.metal, x, 1.6, F, undefined, false);
  for (let z = B; z <= F + 0.01; z += 2.4) if (z < 0.4 || z > 3.0) box(0.1, 3.2, 0.07, M.metal, H, 1.6, z, undefined, false);
  box(H * 2, 0.14, 0.16, M.metal, 0, 3.27, F, undefined, false); box(0.16, 0.14, F - B, M.metal, H, 3.27, (F + B) / 2, undefined, false);
  slidingDoor(ex, F, 3.2, 'x', { kind: 'entrance' });
  box(5.4, 0.16, 3.2, M.metal, ex, 3.4, F + 1.4, undefined, false); box(5.0, 0.04, 0.08, M.glow, ex, 3.31, F + 2.9, undefined, false); // canopy with a light
  [-2.5, 2.5].forEach((dx) => cyl(0.08, 0.08, 3.35, M.metal, ex + dx, 1.67, F + 2.85, 10));
  const sign = panel('front', 4.6, 0.86, 1024, ex, 3.95, F + 0.04);
  drawFrontSign(sign);
  rug(2.8, 1.4, ex, F + 0.95, M.dark);
  // Lobby: a hologram pillar with the company name ring, glowing floor rings, plants.
  const hx = ex, hz = F - 3.4;
  cyl(0.75, 0.85, 0.12, M.metal, hx, 0.06, hz, 28);
  const holo = cyl(0.5, 0.5, 2.3, M.holo, hx, 1.3, hz, 28); holo.castShadow = false;
  [0.55, 1.3, 2.05].forEach((y, i) => { const t = new THREE.Mesh(new THREE.TorusGeometry(0.62 - i * 0.04, 0.02, 8, 48), M.ring); t.position.set(hx, y, hz); t.rotation.x = Math.PI / 2; scene.add(t); SPIN.push({ m: t, kind: 'tilt', ph: i }); });
  const core = new THREE.Mesh(new THREE.IcosahedronGeometry(0.22, 1), M.glow); core.position.set(hx, 1.35, hz); scene.add(core); SPIN.push({ m: core, kind: 'spin', ph: 0 });
  const fr = new THREE.Mesh(new THREE.RingGeometry(1.5, 1.6, 64), M.ringSoft); fr.rotation.x = -Math.PI / 2; fr.position.set(hx, 0.056, hz); scene.add(fr); SPIN.push({ m: fr, kind: 'pulse', ph: 2 });
  plant(ex - 3.1, F - 1.0, 1.25); plant(ex + 3.1, F - 1.0, 1.25);
  zoneTag('ENTRANCE', ex, 3.0, F - 0.3, 'room zone'); zoneTags[zoneTags.length - 1].outdoor = true;
  MARKS.entranceIn = [ex, F - 1.4]; MARKS.entranceOut = [ex, F + 1.6];

  // Grounds
  curParent = decor;
  const ground = new THREE.Mesh(new THREE.PlaneGeometry(700, 700), M.ground); ground.rotation.x = -Math.PI / 2; ground.position.set(0, -0.33, bounds.cz); ground.receiveShadow = true; scene.add(ground);
  box(H * 2 + 30, 0.04, F - B + 22, M.grass, 0, -0.31, (B + F) / 2 + 2, undefined, false);
  box(H * 2 + 6, 0.05, 6.2, M.pave, 0, -0.02, F + 3.1, undefined, false); // plaza
  box(H * 2 + 90, 0.04, 4.6, M.asphalt, 0, -0.03, F + 8.5, undefined, false); // road
  for (let x = -H - 40; x < H + 40; x += 3.2) box(1.5, 0.01, 0.12, M.line, x, 0.0, F + 8.5, undefined, false);
  const p0 = F + 11.0;
  box(H * 2 + 4, 0.04, 13.6, M.asphalt, 0, -0.03, p0 + 6.6, undefined, false); // parking
  const bays = [];
  for (let x = -H + 1.4; x <= H - 1.4; x += 2.7) {
    [[p0 + 2.4, 0], [p0 + 10.8, Math.PI]].forEach(([z, turn], row) => { bays.push({ x, z, turn, row }); box(0.08, 0.01, 4.6, M.line, x - 1.35, 0.0, z, undefined, false); });
  }
  box(H * 2 - 0.5, 0.01, 0.08, M.line, 0, 0.0, p0 + 0.1, undefined, false); box(H * 2 - 0.5, 0.01, 0.08, M.line, 0, 0.0, p0 + 13.1, undefined, false);
  const near = bays.filter((b) => b.row === 0).sort((a, b) => Math.abs(a.x - ex) - Math.abs(b.x - ex))[0];
  if (near) {
    directorBay = near;
    const lbl = panel(null, 2.2, 0.55, 512, near.x, 0.012, near.z + 1.4);
    const g = lbl.ctx; g.fillStyle = '#facc15'; g.font = '800 120px system-ui, sans-serif'; g.textAlign = 'center'; g.textBaseline = 'middle'; g.fillText('DIRECTOR', lbl.W / 2, lbl.H / 2 + 6); lbl.texture.needsUpdate = true;
    decor.children[decor.children.length - 1].rotation.x = -Math.PI / 2;
    curParent = null; directorCar = car(near.x, near.z, 0, 0x111827, true); curParent = decor;
    directorCar.visible = !DATA.away;
    MARKS.car = [near.x + 1.5, near.z - 2.6];
  }
  const humans = (DATA.team || []).filter((t) => t.type === 'human' && t.enabled && !t.you).length;
  const want = Math.min(bays.length - 1, 4 + humans);
  const colors = [0xe5e7eb, 0x1f2937, 0xb91c1c, 0x1d4ed8, 0x9ca3af, 0x0f766e, 0xf59e0b, 0x6d28d9];
  bays.filter((b) => b !== near).sort((a, b) => ((a.x * 7 + a.z * 13) % 5) - ((b.x * 7 + b.z * 13) % 5)).slice(0, want).forEach((b, i) => car(b.x, b.z, b.turn, colors[i % colors.length]));
  // Security cabin with a guard, and a barrier at the gate.
  const sx = H + 3.6, sz = F + 3.2;
  box(2.2, 2.5, 2.2, M.white, sx, 1.25, sz); box(2.25, 0.8, 2.25, M.window, sx, 1.6, sz, undefined, false); box(2.7, 0.16, 2.7, M.metal, sx, 2.58, sz, undefined, false);
  box(0.9, 1.9, 0.05, M.dark, sx - 0.4, 0.95, sz + 1.12, undefined, false);
  box(0.25, 1.0, 0.25, M.metal, sx + 1.6, 0.5, F + 6.3); const arm = box(4.2, 0.09, 0.09, M.red, sx + 3.7, 1.0, F + 6.3, undefined, false); arm.userData.barrier = true;
  WALLS.push([sx - 1.1, sz - 1.1, sx + 1.1, sz - 1.1], [sx - 1.1, sz + 1.1, sx + 1.1, sz + 1.1], [sx - 1.1, sz - 1.1, sx - 1.1, sz + 1.1], [sx + 1.1, sz - 1.1, sx + 1.1, sz + 1.1]);
  curParent = null;
  const guard = makeCharacter({ color: '#1e293b', look: 10, index: 77 }); guard.g.position.set(sx - 1.6, 0, sz + 1.4); guard.g.rotation.y = 0.3; pose(guard, 'stand'); guard.armL.upper.rotation.x = guard.armR.upper.rotation.x = 0.15; scene.add(bake(guard));
  const gt = document.createElement('div'); gt.className = 'tag name visitor staff'; gt.textContent = 'Security'; labels.appendChild(gt);
  zoneTags.push({ el: gt, pos: new THREE.Vector3(sx - 1.6, 2.6, sz + 1.4), outdoor: true });
  zoneTag('PARKING', 0, 1.6, p0 + 6.6, 'room zone'); zoneTags[zoneTags.length - 1].outdoor = true;
  curParent = decor;
  // Trees along the plaza and the sides; a garden with a fountain and benches on the left.
  for (let x = -H - 1; x <= H + 1; x += 5.5) if (Math.abs(x - ex) > 4) tree(x, F + 5.6, 1);
  for (let z = B + 2; z < F + 5; z += 5) { tree(-H - 3.5, z, 1.1); if (z < -5.5 || z > 4.8) tree(H + 9.2, z, 0.95); }
  const gx = -H - 9;
  box(1.6, 0.04, F - B + 4, M.pave, gx, -0.01, (B + F) / 2, undefined, false);
  cyl(1.6, 1.7, 0.5, M.pave, gx, 0.0, bounds.cz, 32); cyl(1.35, 1.35, 0.1, M.water, gx, 0.22, bounds.cz, 32); cyl(0.12, 0.18, 1.1, M.pave, gx, 0.55, bounds.cz, 12);
  WALLS.push([gx - 1.7, bounds.cz - 1.7, gx + 1.7, bounds.cz - 1.7], [gx - 1.7, bounds.cz + 1.7, gx + 1.7, bounds.cz + 1.7], [gx - 1.7, bounds.cz - 1.7, gx - 1.7, bounds.cz + 1.7], [gx + 1.7, bounds.cz - 1.7, gx + 1.7, bounds.cz + 1.7]);
  [bounds.cz - 5, bounds.cz + 5].forEach((z) => { box(1.8, 0.08, 0.5, M.wood, gx + 1.6, 0.45, z); box(1.8, 0.4, 0.08, M.wood, gx + 1.6, 0.68, z - 0.22); box(0.08, 0.45, 0.4, M.metal, gx + 0.8, 0.22, z); box(0.08, 0.45, 0.4, M.metal, gx + 2.4, 0.22, z); });
  for (let z = B + 1; z < F; z += 4.5) { tree(gx - 3, z, 1.25); if ((z | 0) % 2) tree(gx + 3.5, z + 2, 0.85); }
  // The city around the office.
  buildSkyline();
  curParent = null;
  const merged = bake({ g: decor }); scene.remove(decor); merged.children.forEach((m) => { m.receiveShadow = true; }); scene.add(merged);
  // When the lounge is full, more clients queue outside the entrance.
  queueSpots = [];
  for (let i = 0; i < 8; i++) queueSpots.push({ pos: [ex + 2.0 + i * 0.85, F + 1.7], face: -Math.PI / 2 });
  zoneTag('MORE CLIENTS WAITING', ex + 4.6, 2.9, F + 1.7, 'room zone warn'); zoneTags.queue = zoneTags[zoneTags.length - 1]; zoneTags.queue.el.hidden = true; zoneTags.queue.outdoor = true;
  curParent = prev;
}

function drawFrontSign(p) {
  const g = p.ctx, W = p.W, Hh = p.H;
  g.clearRect(0, 0, W, Hh); g.fillStyle = 'rgba(6,14,34,.92)'; roundRect(g, 0, 0, W, Hh, 26); g.fill();
  g.fillStyle = accent(); g.fillRect(0, Hh - 10, W, 10);
  g.fillStyle = '#ffffff'; g.font = '800 92px system-ui, sans-serif'; g.textAlign = 'center'; g.textBaseline = 'middle';
  g.fillText(clip(g, (DATA.company || 'Our company').toUpperCase(), W - 60), W / 2, Hh / 2 - 4);
  p.texture.needsUpdate = true;
}

function car(x, z, turn, color, director) {
  const g = new THREE.Group(); g.position.set(x, 0, z); g.rotation.y = turn; root().add(g);
  const paint = new THREE.MeshStandardMaterial({ color, roughness: 0.35, metalness: 0.55 });
  box(1.8, 0.55, 4.2, paint, 0, 0.55, 0, g); box(1.6, 0.5, 2.2, M.carGlass, 0, 1.05, -0.15, g, false); box(1.62, 0.06, 2.0, paint, 0, 1.32, -0.15, g, false);
  [[-0.85, 1.35], [0.85, 1.35], [-0.85, -1.35], [0.85, -1.35]].forEach(([wx, wz]) => { const w = cyl(0.34, 0.34, 0.26, M.tyre, wx, 0.34, wz, 16, g); w.rotation.z = Math.PI / 2; });
  box(1.5, 0.12, 0.05, M.glow, 0, 0.62, 2.11, g, false); box(1.5, 0.1, 0.05, M.red, 0, 0.66, -2.11, g, false);
  if (director) box(0.5, 0.12, 0.02, M.paper, 0, 0.5, -2.12, g, false);
  WALLS.push(...rectSegs(x, z, 1.0, 2.2, turn));
  g.userData.walls = WALLS.length - 4;
  return g;
}
function rectSegs(x, z, hw, hd, turn) {
  const c = Math.cos(turn), s = Math.sin(turn);
  const pts = [[-hw, -hd], [hw, -hd], [hw, hd], [-hw, hd]].map(([a, b]) => [x + a * c + b * s, z - a * s + b * c]);
  return pts.map((p, i) => [p[0], p[1], pts[(i + 1) % 4][0], pts[(i + 1) % 4][1]]);
}
function tree(x, z, s = 1) {
  cyl(0.12 * s, 0.16 * s, 1.6 * s, M.trunk, x, 0.8 * s, z, 8);
  const top = new THREE.Mesh(new THREE.IcosahedronGeometry(1.0 * s, 1), M.leaf); top.position.set(x, 2.2 * s, z); top.castShadow = true; root().add(top);
  const top2 = new THREE.Mesh(new THREE.IcosahedronGeometry(0.7 * s, 1), M.leaf); top2.position.set(x + 0.3 * s, 2.9 * s, z - 0.2 * s); top2.castShadow = true; root().add(top2);
  WALLS.push([x - 0.25, z, x + 0.25, z]);
}
function buildSkyline() {
  const c = document.createElement('canvas'); c.width = 64; c.height = 128; const g = c.getContext('2d');
  g.fillStyle = '#0d1630'; g.fillRect(0, 0, 64, 128);
  for (let y = 4; y < 124; y += 8) for (let x = 4; x < 60; x += 8) { const lit = Math.random(); g.fillStyle = lit > 0.62 ? (lit > 0.9 ? '#ffd27a' : '#9fd4ff') : '#16244a'; g.fillRect(x, y, 5, 5); }
  const tex = new THREE.CanvasTexture(c); tex.colorSpace = THREE.SRGBColorSpace; tex.wrapS = tex.wrapT = THREE.RepeatWrapping; tex.repeat.set(2, 4);
  M.city = new THREE.MeshStandardMaterial({ map: tex, emissiveMap: tex, emissive: 0xffffff, emissiveIntensity: 0.35, roughness: 0.6, metalness: 0.2 });
  const rnd = (i) => { const x = Math.sin(i * 12.9898) * 43758.5453; return x - Math.floor(x); };
  for (let i = 0; i < 46; i++) {
    const a = (i / 46) * Math.PI * 2 + rnd(i) * 0.1, r = 85 + rnd(i + 3) * 50;
    const x = Math.cos(a) * r, z = bounds.cz + Math.sin(a) * r;
    const w = 8 + rnd(i + 7) * 12, d = 8 + rnd(i + 9) * 12, h = 14 + rnd(i + 11) * 52;
    const m = new THREE.Mesh(new THREE.BoxGeometry(w, h, d), M.city); m.position.set(x, h / 2 - 0.3, z); root().add(m);
    if (rnd(i + 5) > 0.7) { const top = new THREE.Mesh(new THREE.BoxGeometry(0.4, 4, 0.4), M.metal); top.position.set(x, h + 1.7, z); root().add(top); const l = new THREE.Mesh(new THREE.SphereGeometry(0.3, 8, 8), M.red); l.position.set(x, h + 3.8, z); root().add(l); }
  }
}

/** The café attendant who serves tea, coffee and snacks to clients in the lounge. */
function buildStaff() {
  if (!MARKS.barStaff) return;
  const c = makeCharacter({ color: '#7c4a2d', look: 2, index: 91 });
  box(0.38, 0.5, 0.02, M.white, 0, 1.05, 0.15, c.body, false); // apron
  const tray = new THREE.Group(); tray.position.set(0, 1.12, 0.38); c.body.add(tray);
  box(0.42, 0.025, 0.3, M.metal, 0, 0, 0, tray, false); cyl(0.04, 0.035, 0.08, M.white, -0.1, 0.05, 0, 8, tray); cyl(0.04, 0.035, 0.08, M.white, 0.1, 0.05, 0.05, 8, tray);
  c.g.position.set(MARKS.barStaff[0], 0, MARKS.barStaff[1]); c.g.rotation.y = Math.PI / 2; scene.add(c.g); pose(c, 'stand');
  const tag = document.createElement('div'); tag.className = 'tag name visitor staff'; tag.textContent = 'Café · tea & snacks'; labels.appendChild(tag);
  const say = document.createElement('div'); say.className = 'tag say break'; say.hidden = true; labels.appendChild(say);
  staff = { c, tray, tag, say, state: 'idle', t: 3, path: [], text: '', job: null };
}

/** Walk a character along a list of points. Returns true when there. */
function stepAlong(p, path, dt, speed) {
  const next = path[0];
  if (!next) return true;
  const dx = next[0] - p.g.position.x, dz = next[1] - p.g.position.z, dist = Math.hypot(dx, dz), step = speed * dt;
  if (dist <= step) { p.g.position.set(next[0], 0, next[1]); path.shift(); return !path.length; }
  p.g.position.x += (dx / dist) * step; p.g.position.z += (dz / dist) * step;
  turnTo(p, Math.atan2(dx, dz), dt);
  legs(p, dt, speed);
  return false;
}
function turnTo(p, ang, dt) { let d = ang - p.g.rotation.y; d = Math.atan2(Math.sin(d), Math.cos(d)); p.g.rotation.y += d * Math.min(1, dt * 9); }
function legs(p, dt, speed) {
  p.t = (p.t || 0) + dt * (speed / 2.2);
  const ph = p.t * 8.5, sw = Math.sin(ph) * 0.5;
  p.legL.thigh.rotation.x = -sw; p.legR.thigh.rotation.x = sw;
  p.legL.shin.rotation.x = Math.max(0, Math.sin(ph + 0.9)) * 0.75; p.legR.shin.rotation.x = Math.max(0, Math.sin(ph + 0.9 + Math.PI)) * 0.75;
  p.armL.upper.rotation.x = sw * 0.7; p.armR.upper.rotation.x = -sw * 0.7; p.armL.fore.rotation.x = p.armR.fore.rotation.x = -0.35;
  p.body.position.y = Math.abs(Math.sin(ph)) * 0.025;
}
function standStill(p) { [p.legL, p.legR].forEach((l) => { l.thigh.rotation.x *= 0.8; l.shin.rotation.x *= 0.8; }); p.body.position.y *= 0.8; }

function tickStaff(dt) {
  if (!staff) return;
  const s = staff, c = s.c;
  const carry = () => { c.armL.upper.rotation.x = c.armR.upper.rotation.x = -0.45; c.armL.fore.rotation.x = c.armR.fore.rotation.x = -1.25; };
  if (s.state === 'idle') {
    standStill(c); carry(); turnTo(c, Math.PI / 2, dt); s.text = '';
    if ((s.t -= dt) > 0) return;
    s.t = 4;
    const now = clock.elapsedTime;
    let job = s.wantPlayer && walk.on && walk.p ? { player: true } : null;
    if (!job) {
      const v = [...guests.values()].find((q) => q.state === 'seated' && q.seat.serve && (!q.served || now - q.served > 150));
      if (v) job = { v, item: ['Masala chai', 'Coffee', 'Biscuits', 'Water', 'Green tea'][Math.floor(Math.random() * 5)] };
    }
    if (!job) return;
    s.job = job; s.wantPlayer = false;
    const to = job.player ? [walk.p.g.position.x + 0.7, walk.p.g.position.z + 0.4] : job.v.seat.serve;
    s.path = [MARKS.bar, to]; s.state = 'go';
    s.text = job.player ? 'Bringing your coffee' : (job.item + ' for ' + (job.v.who ? job.v.who.name : 'our guest'));
    return;
  }
  if (s.state === 'go') { carry(); if (stepAlong(c, s.path, dt, 1.7)) { s.state = 'serve'; s.t = 2.6; } return; }
  if (s.state === 'serve') {
    standStill(c); carry();
    const tp = s.job.player ? (walk.p && walk.p.g.position) : (s.job.v && guestPos(s.job.v));
    if (tp) turnTo(c, Math.atan2(tp.x - c.g.position.x, tp.z - c.g.position.z), dt);
    if ((s.t -= dt) > 0) return;
    if (s.job.player) { if (walk.on) giveCup('Coffee from the café'); s.text = 'Here is your coffee!'; } else if (s.job.v.state === 'seated') { s.job.v.served = clock.elapsedTime; if (s.job.v.seat.cup) s.job.v.seat.cup.visible = true; s.text = 'Enjoy!'; }
    s.path = [MARKS.bar, MARKS.barStaff]; s.state = 'back';
    return;
  }
  if (s.state === 'back') { carry(); if (stepAlong(c, s.path, dt, 1.7)) { s.state = 'idle'; s.t = 5 + Math.random() * 6; } }
}

function tickWorld(dt) {
  const t = clock.elapsedTime;
  if (!still()) SPIN.forEach((o) => {
    if (o.kind === 'pulse') o.m.material.opacity !== undefined && (o.m.scale.setScalar(1 + Math.sin(t * 1.4 + o.ph) * 0.015));
    else if (o.kind === 'tilt') { o.m.rotation.z = t * (0.6 + o.ph * 0.25); o.m.rotation.x = Math.PI / 2 + Math.sin(t + o.ph) * 0.12; }
    else if (o.kind === 'globe') o.m.rotation.y = t * 0.3;
    else if (o.kind === 'spin') { o.m.rotation.y = t * 0.9; o.m.rotation.x = t * 0.4; o.m.position.y = 1.35 + Math.sin(t * 1.6) * 0.08; }
  });
  if (M.ringSoft) M.ringSoft.opacity = 0.35 + Math.sin(t * 1.4) * 0.15;
  // Doors open for anyone close by, unless locked.
  const movers = [];
  if (walk.on && walk.p && walk.p.g.visible) movers.push({ q: walk.p.g.position, me: true, l: walk.level });
  people.forEach((p) => { if (p.g.visible && p.mode === 'walk' && !p.player) movers.push({ q: p.g.position, l: p.level }); });
  if (staff) movers.push({ q: staff.c.g.position, l: 0 });
  guests.forEach((g) => { if (g.state === 'arriving' || g.state === 'leaving') movers.push({ q: g.c.g.position, l: 0 }); });
  DOORS.forEach((d) => {
    let want = 0;
    const mx = (d.seg[0] + d.seg[2]) / 2;
    for (const m of movers) { if ((m.l || 0) === (d.level || 0) && (!d.locked || !m.me) && Math.hypot(m.q.x - mx, m.q.z - d.seg[1]) < 2.6) { want = 1; break; } }
    d.open += (want - d.open) * Math.min(1, dt * 4);
    d.panels.forEach(({ g, s }) => { g.position.x = d.cx + s * (d.half / 2 + d.open * d.half * 0.92); });
    if (d.lamp) { const col = d.locked ? 0xef4444 : 0x22c55e; d.lamp.color.setHex(col); d.lamp.emissive.setHex(col); }
  });
  tickStaff(dt);
  tickGuests(dt);
  tickLift(dt);
  tickScreens(dt);
  tickManners(dt);
  if (walk.on) stepPlayer(dt);
  if (walk.on) tickDrink(dt);
  tickSounds(dt);
  tickPlay(dt);
  if (walk.talk) faceEachOther(walk.talk, dt);
  if (walk.drive) driveAway(dt);
}

// ---------------------------------------------------------------- walk mode: the Director walks the office

const walk = { on: false, p: null, keys: new Set(), target: null, near: null, nearAt: 0, talk: null, cup: null, sitting: false, drive: null, info: null, level: 0, stair: null, ride: null, waypoints: null, after: null,
  viewOf() { return this.stair !== null && this.p ? (this.p.g.position.y - this.stair * FH > FH / 2 ? this.stair + 1 : this.stair) : this.level; } };
const typing = () => { const a = document.activeElement; return a && (a.tagName === 'INPUT' || a.tagName === 'TEXTAREA' || a.tagName === 'SELECT' || a.isContentEditable); };
const urlFor = (key, id) => (DATA.urls && DATA.urls[key] ? DATA.urls[key].replace('__ID__', id) : null);

function initWalk() {
  const btn = $('walk-mode'); if (!btn) return;
  walk.hud = el('div', 'walk-hud', stage, '<b>Walk mode</b><button type="button" class="btn sm walk-go">Go to…</button><span>W A S D or arrows · Shift to run · click the floor or a person to walk there · <kbd>E</kbd> to talk or use · <kbd>Esc</kbd> to stop</span>');
  walk.hud.querySelector('.walk-go').addEventListener('click', goToMenu);
  walk.hud.hidden = true;
  walk.act = el('button', 'walk-act', stage, ''); walk.act.type = 'button'; walk.act.hidden = true;
  walk.act.addEventListener('click', () => useNear());
  buildTalkPanel(); buildInfoPanel(); buildKeypad(); buildClientPanel(); buildDiscussion();
  btn.addEventListener('click', () => toggleWalk(!walk.on));
  window.addEventListener('keydown', (e) => {
    if (!walk.on) return;
    if ((e.key === 'g' || e.key === 'G') && !typing()) { goToMenu(); e.preventDefault(); return; }
    if (e.key === 'Escape') { if (walk.clientEl && !walk.clientEl.hidden) { closeClient(); e.preventDefault(); return; } if (walk.discEl && !walk.discEl.hidden && !walk.disc) { walk.discEl.hidden = true; e.preventDefault(); return; } if (play.win2 && !play.win2.hidden) { play.win2.hidden = true; e.preventDefault(); return; } if (!walk.talkEl.hidden) closeTalk(); else if (!walk.infoEl.hidden) walk.infoEl.hidden = true; else if (!walk.padEl.hidden) walk.padEl.hidden = true; else toggleWalk(false); e.preventDefault(); return; }
    if (typing() || document.querySelector('dialog[open]')) return;
    const k = e.key.toLowerCase();
    if (['w', 'a', 's', 'd', 'arrowup', 'arrowdown', 'arrowleft', 'arrowright', 'shift'].includes(k)) { walk.keys.add(k); if (k.startsWith('arrow')) e.preventDefault(); }
    if (k === 'e' || k === 'enter') { useNear(); e.preventDefault(); }
  });
  window.addEventListener('keyup', (e) => walk.keys.delete(e.key.toLowerCase()));
  window.addEventListener('blur', () => walk.keys.clear());
  document.addEventListener('pilot:reports', (e) => onReports(e.detail || []));
  document.addEventListener('pilot:presence', (e) => { DATA.away = !!(e.detail && e.detail.away); if (directorCar && !walk.drive) directorCar.visible = !DATA.away; });
  if (/[?&]walk=1/.test(location.search)) setTimeout(() => toggleWalk(true), 400);
}
function el(tag, cls, parent, html) { const n = document.createElement(tag); n.className = cls; if (html) n.innerHTML = html; parent.appendChild(n); return n; }

function me() {
  if (walk.p) return walk.p;
  let p = [...people.values()].find((q) => q.a.you);
  if (!p) { // the Director has no desk yet: a stand-in walks in from the car park
    const c = makeCharacter({ color: '#2563eb', look: 6, index: 1, you: true });
    scene.add(c.g);
    const nameTag = el('div', 'tag name you', labels, '<i class="state idle"></i><span>You</span>');
    const say = el('div', 'tag say', labels, ''); say.hidden = true;
    p = Object.assign(c, { a: { id: 0, name: 'You', you: true, enabled: true, type: 'human', status: '' }, nameTag, say, mode: 'stand', path: [], t: 0, ghost: true });
    const start = MARKS.car || MARKS.entranceOut || [0, bounds.front + 2];
    p.g.position.set(start[0], 0, start[1]);
  }
  walk.p = p;
  return p;
}

function toggleWalk(on) {
  const p = me(), btn = $('walk-mode');
  walk.on = on;
  btn.classList.toggle('on', on); btn.setAttribute('aria-pressed', String(on));
  stage.classList.toggle('walking', on); walk.hud.hidden = !on;
  if (on) {
    select(null);
    if (p.attending) p.attending = null;
    p.player = true; p.mode = 'stand'; p.path = []; p.at = null; p.next = null; p.goal = null; p.doing = ''; p.transfer = null;
    walk.level = p.level || 0; walk.stair = null; walk.waypoints = null; walk.ride = null;
    if (!p.g.visible || DATA.away) { const st = MARKS.car || MARKS.entranceOut; walk.level = 0; if (FLOORG[0]) FLOORG[0].add(p.g); if (st) p.g.position.set(st[0], 0, st[1] + 0.8); p.g.rotation.y = Math.PI; }
    else if (p.slot && p.slot.seat && Math.hypot(p.g.position.x - p.slot.seat[0], p.g.position.z - p.slot.seat[1]) < 0.5) { p.g.position.set(p.slot.seat[0] - 1.25, 0, p.slot.seat[1]); }
    scene.attach(p.g); // walks in world space: y follows floors, stairs and the lift
    p.g.visible = true; pose(p, 'stand');
    setView(walk.level, true);
    controls.minDistance = 2.5; controls.maxDistance = 45;
    const tgt = new THREE.Vector3(p.g.position.x, p.g.position.y + 1.4, p.g.position.z);
    flyTo = { target: tgt, pos: tgt.clone().add(new THREE.Vector3(2.6, 5.2, 7.4)) };
    if (sound.on) sfx('chime');
  } else {
    closeTalk(); walk.infoEl.hidden = true; walk.padEl.hidden = true; walk.target = null; walk.waypoints = null; walk.ride = null; walk.near = null; walk.act.hidden = true; dropCup(true); closeClient();
    people.forEach((q) => { if (q.attending) endAttend(q); });
    p.player = false; walk.stair = null;
    if (p.ghost) { p.g.visible = false; scene.attach(p.g); }
    else { const home = FLOORG[p.homeLevel] || scene; home.attach(p.g); p.level = p.homeLevel; if (p.slot) { seatNow(p); refreshPerson(p); } }
    controls.minDistance = 7; controls.maxDistance = 150;
    resetView();
  }
}

function dist2seg(px, pz, s) {
  const [x0, z0, x1, z1] = s, dx = x1 - x0, dz = z1 - z0, L = dx * dx + dz * dz;
  let t = L ? ((px - x0) * dx + (pz - z0) * dz) / L : 0; t = Math.max(0, Math.min(1, t));
  return Math.hypot(px - (x0 + t * dx), pz - (z0 + t * dz));
}
function blocked(x, z, level = walk.level, onStair = false) {
  const H = bounds.halfW;
  if (x < -H - 15 || x > H + 12 || z < bounds.back - 7 || z > bounds.front + 25) return true;
  if (!onStair && !walkable(x, z, level)) return true;
  const R = 0.28;
  for (const w of WALLS) { const wl = w[4] || 0; if ((wl === level || wl === -1) && !(onStair && w.entry) && dist2seg(x, z, w) < R) return true; }
  for (const d of DOORS) if ((d.level || 0) === level && d.open < 0.7 && dist2seg(x, z, d.seg) < R) return true;
  return false;
}

function stepPlayer(dt) {
  const p = walk.p; if (!p || walk.drive || walk.ride) return;
  const k = walk.keys;
  const f = (k.has('w') || k.has('arrowup') ? 1 : 0) - (k.has('s') || k.has('arrowdown') ? 1 : 0);
  const r = (k.has('d') || k.has('arrowright') ? 1 : 0) - (k.has('a') || k.has('arrowleft') ? 1 : 0);
  let fx = controls.target.x - camera.position.x, fz = controls.target.z - camera.position.z; const fl = Math.hypot(fx, fz) || 1; fx /= fl; fz /= fl;
  let dx = f * fx + r * -fz, dz = f * fz + r * fx;
  if (f || r) { walk.target = null; walk.waypoints = null; walk.after = null; }
  else {
    if (!walk.target && walk.waypoints && walk.waypoints.length) walk.target = walk.waypoints.shift();
    if (walk.target) {
      dx = walk.target[0] - p.g.position.x; dz = walk.target[1] - p.g.position.z;
      if (Math.hypot(dx, dz) < 0.22) {
        walk.target = null; dx = dz = 0;
        if (!(walk.waypoints && walk.waypoints.length) && walk.after) { const a = walk.after; walk.after = null; walk.waypoints = null; a(); }
      }
    }
  }
  const len = Math.hypot(dx, dz);
  const before = p.g.position.clone();
  if (len > 0.001) {
    if (walk.sitting) { walk.sitting = false; pose(p, 'stand'); }
    dx /= len; dz /= len;
    const speed = k.has('shift') || (walk.waypoints && walk.waypoints.length > 2) ? 5.0 : 2.9, step = speed * dt;
    const x = p.g.position.x, z = p.g.position.z;
    const ok = (nx, nz) => {
      const w = inWell(nx, nz), there = w.A || w.B || w.land;
      if (walk.stair === null && there) { // stepping onto the stairs
        if (w.A && walk.level < LEVELS - 1) return !blocked(nx, nz, walk.level, true);
        if (w.B && walk.level > 0) return !blocked(nx, nz, walk.level - 1, true);
        return false;
      }
      if (walk.stair !== null) return !blocked(nx, nz, walk.stair, true) && (there || !blocked(nx, nz, (stairHeight(x, z) || 0) > FH / 2 ? walk.stair + 1 : walk.stair));
      return !blocked(nx, nz);
    };
    if (ok(x + dx * step, z + dz * step)) p.g.position.set(x + dx * step, p.g.position.y, z + dz * step);
    else if (ok(x + dx * step, z)) p.g.position.x = x + dx * step;
    else if (ok(x, z + dz * step)) p.g.position.z = z + dz * step;
    else { walk.target = null; if (walk.waypoints) { walk.waypoints = null; walk.after = null; } }
    turnTo(p, Math.atan2(dx, dz), dt);
    legs(p, dt, speed);
    walk.moving = true;
  } else if (walk.moving) { walk.moving = false; if (!walk.sitting) pose(p, 'stand'); }
  else if (!walk.sitting) { standStill(p); p.body.position.y = Math.sin(clock.elapsedTime * 1.4) * 0.006; }
  // Stairs: height follows the steps; leaving the stairs puts you on the floor at that end.
  const w = inWell(p.g.position.x, p.g.position.z), onIt = w.A || w.B || w.land;
  if (onIt) {
    if (walk.stair === null) walk.stair = w.B ? walk.level - 1 : walk.level;
    p.g.position.y = walk.stair * FH + stairHeight(p.g.position.x, p.g.position.z);
    const v = walk.viewOf(); if (v !== viewLevel) setView(v, true);
  } else if (walk.stair !== null) {
    walk.level = p.g.position.y - walk.stair * FH > FH / 2 ? walk.stair + 1 : walk.stair;
    walk.stair = null; p.g.position.y = walk.level * FH; setView(walk.level, true);
  } else p.g.position.y = walk.level * FH;
  if (walk.cup && walk.moving && !(walk.drink && walk.drink.sipping > 0)) { p.armR.upper.rotation.x = -0.3; p.armR.fore.rotation.x = -1.35; }
  if (walk.brewing) { p.armR.upper.rotation.x = -0.6; p.armR.fore.rotation.x = -0.9; }
  // The camera follows.
  const moved = p.g.position.clone().sub(before);
  if (moved.lengthSq() > 0) { camera.position.add(moved); controls.target.add(moved); if (flyTo) { flyTo.pos.add(moved); flyTo.target.add(moved); } }
  if ((walk.nearAt -= dt) <= 0) { walk.nearAt = 0.15; walk.near = findNear(); }
  if (walk.talk && (walk.talk.level !== walk.level || walk.talk.g.position.distanceTo(new THREE.Vector3(p.g.position.x, walk.talk.g.position.y, p.g.position.z)) > 4.5)) closeTalk();
}

/** What the Director can do right here: talk to someone, have a coffee, open the data center… */
function findNear() {
  const p = walk.p, x = p.g.position.x, z = p.g.position.z;
  const opts = [];
  if (walk.stair !== null) return null;
  const L = walk.level;
  const add = (pos, r, label, act, y = 2.5) => { if ((pos.level || 0) !== L && !pos.any) return; const d = Math.hypot(pos[0] - x, pos[1] - z); if (d < r) opts.push({ d, pos, label, act, y: y + L * FH }); };
  const at = (q) => Object.assign([q.g.position.x, q.g.position.z], { level: q.level || 0 });
  people.forEach((q) => { if (q !== p && q.g.visible && !q.player) add(at(q), 2.8, 'Talk to ' + q.a.name, () => openTalk(q), 2.9); });
  if (walk.cup) opts.push({ d: 3, pos: Object.assign([x, z], { level: L }), label: 'Finish your ' + ((walk.drink && walk.drink.label) || 'drink').toLowerCase() + ' · put the cup down', act: () => dropCup(), y: 2.3 + L * FH });
  guests.forEach((g) => { if (g.state === 'seated' || g.state === 'queue') { const gp = guestPos(g); add([gp.x, gp.z], 1.9, 'Talk to ' + g.who.name + (g.who.waiting ? ' · waiting' : ''), () => openClient(g), 2.4); } });
  const lift = MARKS['lift' + L]; if (lift) add(lift, 1.4, 'Take the lift', showLiftPanel, 2.6);
  const cof = MARKS['coffee' + L]; if (cof && !walk.cup) add(cof, 1.4, 'Make a coffee', () => startDrink('Hot coffee', 'coffee', cof));
  if (MARKS.cafe && !walk.cup) add(MARKS.cafe, 2.0, 'Get a drink at the cafeteria', () => startDrink('Fresh lime soda', 'tea', MARKS.cafe));
  if (staff) add([staff.c.g.position.x, staff.c.g.position.z], 2.0, 'Ask for a coffee', () => { staff.wantPlayer = true; staff.t = 0; say(staff, 'Coming right up, sir!'); }, 2.9);
  if (MARKS.bar && !walk.cup) add(MARKS.bar, 1.4, 'Have a cup of chai', () => startDrink('Masala chai', 'tea', MARKS.bar));
  if (SPOTS.coffee && !walk.cup) add(SPOTS.coffee.pos, 1.4, 'Make a coffee', () => startDrink('Hot coffee', 'coffee', SPOTS.coffee.pos));
  if (SPOTS.tea && !walk.cup) add(SPOTS.tea.pos, 1.4, 'Make a tea', () => startDrink('Masala chai', 'tea', SPOTS.tea.pos));
  if (MARKS.reception) add(MARKS.reception, 1.8, 'Ask reception who is waiting', showWaiting);
  if (MARKS.notices) add(MARKS.notices, 2.0, 'Read the notice board', showNotices);
  if (MARKS.today) add(MARKS.today, 2.0, "See today's numbers", showToday);
  if (MARKS.meeting) add(MARKS.meeting, 1.8, 'Call the team to a meeting', () => document.querySelector('[data-open="dlg-call"]')?.click());
  if (p.slot && p.slot.seat && !p.ghost) add(Object.assign([...p.slot.seat], { level: p.homeLevel }), 1.3, walk.sitting ? 'Read reports from your team' : 'Sit at your desk · read reports', () => { sitAtDesk(); $('rep-btn')?.click(); });
  const dc = DOORS.find((d) => d.kind === 'datacenter');
  if (dc && MARKS.dcdoor) add(MARKS.dcdoor, 1.8, dc.locked ? 'Open the data center (passcode)' : 'Data center is open', () => { if (dc.locked) openKeypad(dc); });
  if (dc && MARKS.dcin && !dc.locked) add(MARKS.dcin, 1.6, 'Open the files in the data center', () => { if (DATA.urls.dataroom) location.href = DATA.urls.dataroom; });
  if (MARKS.car && directorCar) add(MARKS.car, 2.0, DATA.away ? 'Park here' : 'Leave the office · the AI covers your chats', () => { if (!DATA.away) leaveByCar(); });
  if (MARKS.entranceIn && DATA.away) add(MARKS.entranceIn, 2.2, "Tell the office you're back", () => presence('in'));
  opts.sort((a, b) => a.d - b.d);
  return opts[0] || null;
}
function useNear() { if (walk.near) walk.near.act(); }
function placeWalkUi(w, h) {
  if (!walk.act) return;
  const n = walk.on && walk.near && walk.talkEl.hidden && walk.padEl.hidden && (!walk.clientEl || walk.clientEl.hidden) && (!walk.discEl || walk.discEl.hidden) && !(play.on && (!play.win.hidden || !play.el.querySelector('.ph-pause').hidden)) ? walk.near : null;
  walk.act.hidden = !n;
  if (!n) return;
  const txt = n.label;
  if (walk.act.dataset.t !== txt) { walk.act.dataset.t = txt; walk.act.innerHTML = '<kbd>E</kbd> ' + esc(txt); }
  head.set(n.pos[0], n.y, n.pos[1]); place(walk.act, head, w, h);
}
const esc = (t) => String(t ?? '').replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
function say(p, text, secs = 6) { p.talkText = text; p.talkUntil = clock.elapsedTime + secs; if (p === staff) { staff.text = text; } }

function sitAtDesk() {
  const p = walk.p; if (!p.slot || !p.slot.seat) return;
  walk.target = null; walk.waypoints = null; walk.sitting = true; walk.level = p.homeLevel || 0; p.g.position.set(p.slot.seat[0], walk.level * FH, p.slot.seat[1]); p.g.rotation.y = 0; pose(p, 'sit');
}
function faceEachOther(q, dt) {
  const p = walk.p; if (!p) return;
  const ang = Math.atan2(p.g.position.x - q.g.position.x, p.g.position.z - q.g.position.z);
  if (q.mode === 'sit' || q.mode === 'rest' || q.mode === 'sofa') { let d = ang - q.g.rotation.y; d = Math.atan2(Math.sin(d), Math.cos(d)); q.head.rotation.y = THREE.MathUtils.clamp(d, -1.1, 1.1); }
  else if (q.mode !== 'walk') turnTo(q, ang, dt);
  if (!walk.moving && !walk.sitting) turnTo(p, ang + Math.PI, dt);
}

// --- talking to an employee
function buildTalkPanel() {
  const t = walk.talkEl = el('div', 'talk-panel', stage, `
    <div class="talk-h"><span class="talk-orb"></span><div class="talk-who"><b></b><small></small></div><span class="chip talk-st"></span><button type="button" class="talk-x" aria-label="Close">×</button></div>
    <div class="talk-screen-wrap"><canvas class="talk-screen" width="320" height="200" hidden></canvas></div>
    <div class="talk-log" aria-live="polite"></div>
    <div class="talk-quick"><button type="button" data-q="What are you working on right now?">What are you working on?</button><button type="button" data-q="Please report to me as soon as you finish.">Report to me when done</button><button type="button" data-call="1">Come to my office</button></div>
    <form class="talk-form"><button type="button" class="btn icon mic" title="Speak" aria-label="Speak">🎤</button><input type="text" maxlength="1000" placeholder="Say something, or give a task…" aria-label="Message"><button class="btn primary">Send</button></form>`);
  t.querySelector('.mic').addEventListener('click', (e) => listen(e.currentTarget, t.querySelector('form input'), (v) => sendTalk(v)));
  const vb = el('button', 'talk-x voice-t', t.querySelector('.talk-h'), voiceOn() ? '🔊' : '🔇'); vb.type = 'button'; vb.title = 'Hear replies spoken'; t.querySelector('.talk-h').insertBefore(vb, t.querySelector('.talk-x'));
  vb.addEventListener('click', () => { const on = !voiceOn(); try { localStorage.setItem('pilot-voice', on ? '1' : '0'); } catch (e) { /* not saved */ } vb.textContent = on ? '🔊' : '🔇'; if (!on && window.speechSynthesis) speechSynthesis.cancel(); });
  t.hidden = true;
  t.querySelector('.talk-x').addEventListener('click', closeTalk);
  t.querySelector('.talk-quick').addEventListener('click', (e) => {
    const b = e.target.closest('button'); if (!b || !walk.talk) return;
    if (b.dataset.call) { if (window.pilotCallOne) window.pilotCallOne(walk.talk.a.id); return; }
    sendTalk(b.dataset.q);
  });
  t.querySelector('form').addEventListener('submit', (e) => { e.preventDefault(); const i = t.querySelector('input'); const v = i.value.trim(); if (v) { i.value = ''; sendTalk(v); } });
}
function logLine(who, text, cls, link) {
  const log = walk.talkEl.querySelector('.talk-log');
  const d = el('div', 'talk-line ' + (cls || ''), log, `<b>${esc(who)}</b><span>${esc(text)}</span>`);
  if (link) { const a = el('a', 'talk-link', d, esc(link.text)); a.href = link.url; }
  log.scrollTop = log.scrollHeight;
}
async function openTalk(q) {
  if (walk.talk && walk.talk !== q) closeTalk();
  walk.talk = q; q.talking = true;
  const t = walk.talkEl; t.hidden = false;
  t.querySelector('.talk-orb').style.setProperty('--c', q.a.color || '#54c8ff'); t.querySelector('.talk-orb').textContent = (q.a.name || '?')[0];
  t.querySelector('.talk-who b').textContent = q.a.name; t.querySelector('.talk-who small').textContent = (q.a.title || '') + (q.a.type === 'ai' ? ' · AI employee' : '');
  const s = stateOf(q.a); t.querySelector('.talk-st').textContent = { busy: 'Working', idle: 'Free', off: 'Off duty', away: 'Away' }[s] || '';
  t.querySelector('.talk-quick').hidden = !DATA.canTask && false;
  t.querySelector('.talk-log').innerHTML = '';
  say(q, q.a.type === 'ai' ? 'Hello! How can I help?' : 'Hi! Yes?', 4);
  logLine(q.a.name, q.a.type === 'ai' ? 'Hello! How can I help?' : 'Hi! Yes?', 'them');
  t.querySelector('input').focus({ preventScroll: true });
  const u = urlFor('brief', q.a.id); if (!u) return;
  try {
    const d = await (await pilot.get(u)).json();
    const parts = [];
    if (d.status) parts.push('Now: ' + d.status);
    if (d.working && d.working.length) parts.push('On my list: ' + d.working.map((w) => w.title).join('; '));
    parts.push('Done today: ' + (d.done_today || 0) + ' task(s)' + (d.reports_to ? ' · I report to ' + d.reports_to : ''));
    logLine(q.a.name, parts.join('\n'), 'them dim');
  } catch (e) { /* no brief */ }
}
async function sendTalk(text) {
  const q = walk.talk; if (!q) return;
  logLine('You', text, 'me');
  const u = urlFor('talk', q.a.id); if (!u) return;
  const wait = el('div', 'talk-line them typing', walk.talkEl.querySelector('.talk-log'), '<b>' + esc(q.a.name) + '</b><span>…</span>');
  say(q, '…', 20);
  try {
    const res = await pilot.post(u, { text }); const d = await res.json().catch(() => ({}));
    wait.remove();
    if (!res.ok) { logLine(q.a.name, d.error || d.message || 'Sorry, I could not take that.', 'them err'); say(q, 'Sorry, I could not take that.', 5); return; }
    logLine(q.a.name, d.reply || 'Okay.', 'them', d.task ? { text: 'Task: ' + d.task.title + ' →', url: d.task.url } : null);
    say(q, d.reply || 'Okay.', 9); speak(d.reply, q); play2('pop', 0.6);
    if (d.task) { q.a.live = true; refreshPerson(q); }
  } catch (e) { wait.remove(); logLine(q.a.name, 'No connection right now.', 'them err'); }
}
function closeTalk() {
  if (walk.talk) { walk.talk.talking = false; walk.talk.head.rotation.y = 0; }
  walk.talk = null; if (walk.talkEl) walk.talkEl.hidden = true;
  if (document.activeElement && walk.talkEl && walk.talkEl.contains(document.activeElement)) document.activeElement.blur();
}

// --- information boards
function buildInfoPanel() {
  const n = walk.infoEl = el('div', 'talk-panel info-panel', stage, '<div class="talk-h"><div class="talk-who"><b></b><small></small></div><button type="button" class="talk-x" aria-label="Close">×</button></div><div class="talk-log"></div>');
  n.hidden = true; n.querySelector('.talk-x').addEventListener('click', () => { n.hidden = true; });
}
function showInfo(title, sub, rows) {
  const n = walk.infoEl; n.hidden = false; closeTalk();
  n.querySelector('b').textContent = title; n.querySelector('small').textContent = sub || '';
  const log = n.querySelector('.talk-log'); log.innerHTML = '';
  if (!rows.length) el('div', 'talk-line dim', log, '<span>Nothing here right now.</span>');
  rows.forEach((r) => { const d = el(r.url ? 'a' : 'div', 'talk-line info ' + (r.tone || ''), log, `<b>${esc(r.a)}</b><span>${esc(r.b || '')}</span>`); if (r.url) d.href = r.url; });
}
function showWaiting() {
  const list = Array.isArray(board.waiting_list) ? board.waiting_list : [];
  say([...people.values()].find((q) => q.a.reception) || walk.p, list.length ? list.length + ' client(s) waiting' : 'Nobody is waiting', 5);
  showInfo('Clients waiting for a person', list.length ? 'Longest wait first. Click one to open the chat.' : 'All clients are being looked after.', list.map((w) => ({ a: w.name, b: 'Waiting ' + (w.since || '') + (w.why ? ' · ' + w.why : ''), url: w.chat && DATA.urls.inbox ? DATA.urls.inbox + '?c=' + w.chat : null })));
}
function showNotices() { showInfo('Notice board', '', (notices || []).map((x) => ({ a: x.tone === 'warn' ? 'Needs attention' : x.tone === 'ok' ? 'Good news' : 'Notice', b: x.text, url: x.url, tone: x.tone }))); }
function showToday() {
  const b = board || {};
  showInfo("Today's numbers", 'Live from the office', [['Leads', b.leads], ['Sales', b.sales], ['Revenue', money(b.revenue)], ['Chats waiting', b.waiting], ['AI messages', b.ai_messages], ['Customer messages', b.customer_messages], ['To ship', b.to_ship], ['Awaiting payment', b.awaiting_payment]].map(([a, v]) => ({ a, b: String(v ?? 0) })));
}

// --- data center passcode at the door
function buildKeypad() {
  const k = walk.padEl = el('div', 'talk-panel pad-panel', stage, `<div class="talk-h"><div class="talk-who"><b>Data center</b><small>Enter the passcode to open the door</small></div><button type="button" class="talk-x" aria-label="Close">×</button></div>
    <form class="talk-form"><input type="password" inputmode="numeric" maxlength="8" autocomplete="off" placeholder="Passcode" aria-label="Passcode"><button class="btn primary">Open</button></form><p class="pad-msg small muted"></p>`);
  k.hidden = true;
  k.querySelector('.talk-x').addEventListener('click', () => { k.hidden = true; });
  k.querySelector('form').addEventListener('submit', async (e) => {
    e.preventDefault();
    const i = k.querySelector('input'), msg = k.querySelector('.pad-msg');
    const res = await pilot.post(DATA.urls.unlock, { code: i.value.replace(/\D/g, '') }); const d = await res.json().catch(() => ({}));
    i.value = '';
    if (!res.ok) { msg.textContent = d.message || (d.errors && Object.values(d.errors)[0][0]) || 'Wrong passcode.'; k.classList.remove('shake'); void k.offsetWidth; k.classList.add('shake'); return; }
    if (walk.padDoor) walk.padDoor.locked = false;
    DATA.dcOpen = true; k.hidden = true; pilot.toast(d.message || 'Data center open.'); if (sound.on) sfx('chime');
  });
}
function openKeypad(door) { walk.padDoor = door; walk.padEl.hidden = false; walk.padEl.querySelector('.pad-msg').textContent = ''; closeTalk(); walk.padEl.querySelector('input').focus({ preventScroll: true }); }

// --- in office / away, from inside the 3D office
async function presence(state) {
  if (!DATA.urls.presence) return;
  const res = await pilot.post(DATA.urls.presence, { state }); const d = await res.json().catch(() => ({}));
  if (!res.ok) { pilot.toast(d.error || d.message || 'Could not update.', true); return; }
  if (window.pilot.presence) window.pilot.presence(d.presence);
  DATA.away = !!(d.presence && d.presence.away);
  if (play.on) feed(d.text.split('\n')[0]); else { const t = document.createElement('div'); t.className = 'toast long'; t.textContent = d.text; document.body.appendChild(t); t.addEventListener('click', () => t.remove()); setTimeout(() => t.remove(), 12000); }
  if (state === 'in' && directorCar) directorCar.visible = true;
}
function leaveByCar() {
  closeTalk();
  walk.drive = { t: 0, from: directorCar.position.clone() };
  walk.p.g.visible = false; walk.act.hidden = true;
  presence('away');
}
function driveAway(dt) {
  const d = walk.drive, c = directorCar; d.t += dt;
  const F = bounds.front;
  if (d.t < 1.6) c.position.z = d.from.z - d.t * 1.2; // reverse out of the bay toward the road
  else if (c.position.z > F + 8.5 + 0.05 && d.t < 3.2) { c.position.z -= dt * 3; c.rotation.y += (Math.PI / 2 - c.rotation.y) * Math.min(1, dt * 2.5); }
  else { c.rotation.y += (Math.PI / 2 - c.rotation.y) * Math.min(1, dt * 3); c.position.x += dt * (6 + d.t * 2); }
  const cp = c.position.clone().add(new THREE.Vector3(0, 1.2, 0));
  controls.target.lerp(cp, Math.min(1, dt * 2));
  if (d.t > 6.5) { c.visible = false; c.position.copy(d.from); c.rotation.y = 0; walk.drive = null; toggleWalk(false); }
}

// --- employees walk over to the Director's office to report when they finish
let reportsSeen = null;
function onReports(list) {
  const ids = list.map((r) => r.id);
  if (reportsSeen === null) { reportsSeen = new Set(ids); return; }
  list.filter((r) => !reportsSeen.has(r.id)).reverse().forEach((r) => {
    reportsSeen.add(r.id);
    if (!['done', 'failed'].includes(r.kind)) return;
    const p = people.get(r.agent_id);
    if (!p || p.a.you || p.player || !p.g.visible || !callSpots.visit.length || p.goal === 'call') return;
    const busy = new Set([...people.values()].map((q) => q.at || q.next).filter(Boolean));
    const spot = callSpots.visit.find((s) => !busy.has(s) && s.pose !== 'sit') || callSpots.visit[0];
    p.goal = 'report';
    go(p, spot, (r.kind === 'done' ? 'Reporting: ' : 'Problem: ') + r.title.replace(/^(Done|Could not finish): /, ''));
  });
}

// ---------------------------------------------------------------- v11.6: floors, lift and stairs, Mac screens, manners, easy walking

const C = () => { const H = bounds.halfW; return { x0: H, x1: H + 7, zb: -4.1, zf: 3.2, liftX: H + 1.6, shaft: [H + 0.4, H + 2.8, -2.4, 0.4], ax: [H + 3.35, H + 5.0], bx: [H + 5.0, H + 6.65], zTop: 0.4, zLand: -2.3, zBack: -4.0 }; };
const mark = (name, x, z, level = buildLevel) => { const m = [x, z]; m.level = level; MARKS[name] = m; return m; };

/** Ground floor without offices: a cafeteria with a serving counter and dining tables. */
function buildCafeteria() {
  const H = bounds.halfW, z0 = bounds.back + 0.6, z1 = -3.2, cx = 0;
  rug(Math.min(26, H * 2 - 6), z1 - z0 - 0.4, cx, (z0 + z1) / 2, M.loungeFloor);
  box(10, 1.0, 0.8, M.wood, cx, 0.5, z0 + 0.9); box(10.2, 0.06, 0.95, M.deskTop, cx, 1.03, z0 + 0.9); // serving counter
  box(9.6, 0.04, 0.06, M.glow, cx, 0.7, z0 + 1.31, undefined, false);
  for (let i = 0; i < 6; i++) { box(1.2, 0.3, 0.45, i % 2 ? M.metal : M.white, cx - 4.2 + i * 1.7, 1.21, z0 + 0.8); } // warmers
  box(10, 1.4, 0.04, M.dark, cx, 2.3, z0 + 0.25, undefined, false); panel('cafemenu', 9.4, 1.2, 1024, cx, 2.3, z0 + 0.28);
  drawCafeMenu();
  const rows = Math.max(1, Math.floor((z1 - (z0 + 3.2)) / 3.2));
  for (let r = 0; r < rows; r++) for (let c = -2; c <= 2; c++) {
    const x = cx + c * 4.6, z = z0 + 3.6 + r * 3.2;
    cyl(0.75, 0.75, 0.05, M.deskTop, x, 0.75, z, 24); cyl(0.06, 0.06, 0.72, M.metal, x, 0.37, z, 8); cyl(0.35, 0.4, 0.03, M.metal, x, 0.02, z, 16);
    [0, Math.PI / 2, Math.PI, -Math.PI / 2].forEach((a) => chair(x + Math.sin(a) * 1.05, z + Math.cos(a) * 1.05, a + Math.PI));
  }
  plant(cx - 7, z0 + 0.8, 1.2); plant(cx + 7, z0 + 0.8, 1.2);
  zoneTag('CAFETERIA', cx, 3.2, z0 + 0.5, 'room zone');
  mark('cafe', cx, z0 + 2.2, 0);
}
function drawCafeMenu() {
  const p = panels.cafemenu; if (!p) return; const g = p.ctx;
  g.fillStyle = '#0b1530'; g.fillRect(0, 0, p.W, p.H); g.fillStyle = '#ffd27a'; g.font = '800 46px system-ui, sans-serif'; g.textBaseline = 'middle'; g.fillText("Today's menu", 30, 40);
  g.fillStyle = '#eaf1ff'; g.font = '600 30px system-ui, sans-serif';
  ['Veg thali', 'Paneer wrap', 'Masala dosa', 'Fresh juice', 'Filter coffee', 'Fruit bowl'].forEach((t, i) => g.fillText('• ' + t, 30 + (i % 3) * 330, 92 + Math.floor(i / 3) * 34));
  p.texture.needsUpdate = true;
}

/** An upper floor: slab, walls, a glass front, a break area, restrooms; floor 1 also gets the terrace over the lounge. */
function buildUpper(L) {
  const H = bounds.halfW, B = bounds.back, Z1 = bounds.lounge0, W = H * 2, D = Z1 - B, cz = (B + Z1) / 2, k = C();
  box(W + 0.6, 0.28, D + 0.6, M.slab, 0, -0.14, cz, undefined, false);
  box(W, 0.04, D, M.floorUp, 0, 0.01, cz, undefined, false);
  box(W, 3.3, 0.3, M.wall, 0, 1.65, B - 0.15, undefined, false); box(0.3, 3.3, D, M.wall, -H - 0.15, 1.65, cz, undefined, false);
  for (let x = -H + 2.2; x < H - 1.5; x += 4.4) box(2.6, 1.3, 0.06, M.window, x, 2.05, B + 0.03, undefined, false);
  for (let z = B + 2.4; z < Z1 - 2; z += 4.4) box(0.06, 1.3, 2.6, M.window, -H + 0.03, 2.05, z, undefined, false);
  WALLS.push([-H, B, H, B, L], [-H, B, -H, Z1, L]);
  // Glass on the right (with the way to the lift lobby) and at the front.
  glassWall(H, B, H, 0.6, 3.2); glassWall(H, 2.8, H, Z1, 3.2);
  if (L === 1) { const tx = -H / 2; glassWall(-H, Z1, tx - 1.3, Z1, 3.2); glassWall(tx + 1.3, Z1, H, Z1, 3.2); slidingDoor(tx, Z1, 2.6, 'x', { kind: 'terrace' }); mark('terraceIn', tx, Z1 - 1.2, 1); buildTerrace(tx); }
  else glassWall(-H, Z1, H, Z1, 3.2);
  for (let x = -H; x <= H + 0.01; x += 2.4) box(0.07, 3.2, 0.1, M.metal, x, 1.6, Z1, undefined, false);
  box(W, 0.14, 0.16, M.metal, 0, 3.27, Z1, undefined, false);
  // Corridor carpet runner, ceiling-style light strips over the corridor.
  box(W - 2, 0.012, 2.2, M.runner, 0, 0.035, STREET, undefined, false);
  for (let x = -H + 3; x < H - 2; x += 6) box(3.2, 0.03, 0.18, M.glow, x, 3.15, STREET, undefined, false);
  buildBreakArea(L);
  buildOpenDesks(L);
  if (L === LEVELS - 1) buildBoardroom(L);
  // Safety and building services: extinguishers, exit signs, CCTV, AC units.
  cyl(0.11, 0.11, 0.42, M.red, -H + 0.35, 0.21, -1.6, 12); cyl(0.11, 0.11, 0.42, M.red, H - 0.35, 0.21, 3.4, 12);
  box(0.5, 0.18, 0.05, M.exit, H - 0.3, 2.7, 1.7, undefined, false);
  [[-H + 0.4, B + 0.4], [H - 0.4, B + 0.4], [-H + 0.4, Z1 - 0.4]].forEach(([x, z]) => { const cam = new THREE.Mesh(new THREE.SphereGeometry(0.12, 12, 8, 0, Math.PI * 2, 0, Math.PI / 2), M.dark); cam.position.set(x, 3.1, z); cam.rotation.x = Math.PI; root().add(cam); });
  for (let x = -H + 6; x < H - 4; x += 12) box(1.2, 0.35, 0.25, M.white, x, 2.75, B + 0.2, undefined, false);
  const names = rooms.filter((r) => r.level === L).map((r) => r.o.name);
  zoneTag('FLOOR ' + L + (names.length ? ' · ' + names.slice(0, 3).join(', ') : ''), 0, 3.4, B + 0.4, 'room zone');
}
/** Open-plan benches with Macs in the middle of an upper floor. */
let sharedScreens = null;
function buildOpenDesks(L) {
  const H = bounds.halfW, Z1 = bounds.lounge0, cz = Math.min(Z1 - 5.5, 11), cx = 5.5;
  if (Z1 - 3.4 < 10) return;
  if (!sharedScreens) sharedScreens = [0, 1, 2].map((i) => { const sc = makeScreen(256, 160); drawLaptop(sc, i); return sc; });
  [-1, 1].forEach((side) => {
    const z = cz + side * 0.55;
    box(8.4, 0.06, 1.0, M.deskTop, cx, 0.75, z); box(0.06, 0.72, 0.9, M.deskLeg, cx - 4.1, 0.37, z); box(0.06, 0.72, 0.9, M.deskLeg, cx + 4.1, 0.37, z);
    for (let i = 0; i < 4; i++) {
      const x = cx - 3.15 + i * 2.1, sc = sharedScreens[(i + (side > 0 ? 1 : 0) + L) % 3];
      const sh = new THREE.MeshStandardMaterial({ color: IMAC[(i + L * 2 + (side > 0 ? 3 : 0)) % IMAC.length], roughness: 0.32, metalness: 0.35 });
      box(0.62, 0.42, 0.02, sh, x, 1.17, z + side * 0.28); const scr = new THREE.Mesh(new THREE.PlaneGeometry(0.56, 0.32), sc.mat); scr.position.set(x, 1.19, z + side * 0.27 - side * 0.012); scr.rotation.y = side > 0 ? Math.PI : 0; root().add(scr);
      box(0.14, 0.24, 0.02, M.alu, x, 0.9, z + side * 0.32); box(0.32, 0.01, 0.1, M.alu, x, 0.787, z - side * 0.05, undefined, false);
      chair(x, z - side * 0.95, side > 0 ? 0 : Math.PI);
    }
    box(8.0, 0.3, 0.03, M.loungeSofa, cx, 1.0, cz, undefined, false); // a low screen between the two benches
  });
  WALLS.push([cx - 4.2, cz - 1.1, cx + 4.2, cz - 1.1, L], [cx - 4.2, cz + 1.1, cx + 4.2, cz + 1.1, L], [cx - 4.2, cz - 1.1, cx - 4.2, cz + 1.1, L], [cx + 4.2, cz - 1.1, cx + 4.2, cz + 1.1, L]);
  zoneTag('OPEN DESKS', cx, 2.6, cz, 'room zone');
  const wb = panel(null, 3.2, 1.3, 640, cx - 6.4, 1.55, cz); // a whiteboard on wheels
  { const g = wb.ctx; g.fillStyle = '#ffffff'; g.fillRect(0, 0, wb.W, wb.H); g.strokeStyle = '#2563eb'; g.lineWidth = 6; g.beginPath(); g.moveTo(40, 200); g.bezierCurveTo(160, 60, 300, 220, 600, 70); g.stroke(); g.fillStyle = '#0e1a30'; g.font = '700 34px system-ui, sans-serif'; g.fillText('This week', 30, 50); g.font = '500 24px system-ui, sans-serif'; ['Follow up dealers', 'New brochure', 'Kharif plan'].forEach((t, i) => g.fillText('□ ' + t, 30, 160 + i * 34)); wb.texture.needsUpdate = true; }
  box(3.3, 1.4, 0.04, M.metal, cx - 6.4, 1.55, cz - 0.03, undefined, false); [-1.5, 1.5].forEach((d) => box(0.05, 1.5, 0.05, M.metal, cx - 6.4 + d, 0.75, cz - 0.03, undefined, false));
}
/** A boardroom on the top floor, beside the offices when there is room. */
function buildBoardroom(L) {
  const H = bounds.halfW, used = rooms.filter((r) => r.level === L);
  const right = used.length ? Math.max(...used.map((r) => r.x1)) : -H;
  const x0 = right + 1.5, x1 = Math.min(H - 1.0, x0 + 11), z1 = -2, z0 = -11.5;
  if (x1 - x0 < 9 || z0 < bounds.back + 0.5) return;
  const cx = (x0 + x1) / 2, cz = (z0 + z1) / 2, dx = cx;
  const tint = new THREE.Mesh(new THREE.PlaneGeometry(x1 - x0 - 0.2, z1 - z0 - 0.2), M.tint); tint.rotation.x = -Math.PI / 2; tint.position.set(cx, 0.045, cz); root().add(tint);
  glassWall(x0, z0, x1, z0); glassWall(x0, z0, x0, z1); glassWall(x1, z0, x1, z1); glassWall(x0, z1, dx - 1.2, z1); glassWall(dx + 1.2, z1, x1, z1);
  box(6.4, 0.08, 2.0, M.wood, cx, 0.76, cz - 0.6); box(5.6, 0.72, 0.6, M.deskLeg, cx, 0.36, cz - 0.6);
  for (let i = 0; i < 5; i++) { chair(cx - 2.6 + i * 1.3, cz - 2.05, 0); chair(cx - 2.6 + i * 1.3, cz + 0.85, Math.PI); }
  box(4.0, 2.2, 0.06, M.dark, cx, 1.7, z0 + 0.08, undefined, false); box(3.8, 2.0, 0.02, M.glow, cx, 1.7, z0 + 0.12, undefined, false);
  plant(x0 + 0.8, z0 + 0.8, 1.1); plant(x1 - 0.8, z0 + 0.8, 1.1);
  zoneTag('BOARDROOM', cx, 3.2, z0, 'room zone');
  mark('boardroom', dx, z1 + 1.2, L);
}
function buildBreakArea(L) {
  const H = bounds.halfW, Z1 = bounds.lounge0, z0 = 3.4, z1 = Z1 - 0.8, S = FLOOR_SPOTS[L] = FLOOR_SPOTS[L] || {};
  if (z1 - z0 < 5) return;
  const kx = -H + 0.85;
  box(0.95, 0.95, 6.4, M.wood, kx, 0.475, z0 + 3.4); box(1.05, 0.06, 6.5, M.deskTop, kx, 0.98, z0 + 3.4); // kitchenette
  box(0.9, 1.95, 0.8, M.white, kx, 0.975, z0 - 0.1); // fridge
  box(0.5, 0.56, 0.44, M.dark, kx, 1.32, z0 + 1.2); box(0.22, 0.08, 0.22, M.glow, kx + 0.18, 1.14, z0 + 1.2, undefined, false); // coffee machine
  cyl(0.17, 0.19, 0.38, M.metal, kx, 1.19, z0 + 2.6, 14); // kettle / tea
  box(0.6, 0.05, 0.45, M.metal, kx, 1.02, z0 + 4.2, undefined, false); // sink
  cyl(0.2, 0.2, 0.5, M.water, kx + 0.1, 1.27, z0 + 5.6, 14); // water dispenser
  S.coffee = { pos: [kx + 1.25, z0 + 1.2], face: -Math.PI / 2, label: 'Getting coffee', level: L };
  S.tea = { pos: [kx + 1.25, z0 + 2.6], face: -Math.PI / 2, label: 'Making tea', level: L };
  S.water = { pos: [kx + 1.25, z0 + 5.6], face: -Math.PI / 2, label: 'Getting water', level: L };
  mark('coffee' + L, kx + 1.3, z0 + 1.2, L);
  // Sofa corner around a low table.
  const sx = -H + 8.5, sz = z0 + 4.2;
  rug(6.2, 4.6, sx, sz, M.loungeFloor);
  box(3.6, 0.42, 0.9, M.loungeSofa, sx, 0.21, sz - 1.5); box(3.6, 0.7, 0.24, M.loungeSofa, sx, 0.6, sz - 1.95);
  box(0.9, 0.42, 2.4, M.loungeSofa, sx - 2.2, 0.21, sz); box(0.24, 0.7, 2.4, M.loungeSofa, sx - 2.62, 0.6, sz);
  box(1.6, 0.05, 0.9, M.deskTop, sx, 0.42, sz); box(1.3, 0.38, 0.6, M.deskLeg, sx, 0.2, sz);
  S.lounge = { seats: [-1.1, 0, 1.1].map((dx) => ({ pos: [sx + dx, sz - 1.42], face: 0, pose: 'sit', label: 'Taking a short break', level: L })), label: 'Taking a short break' };
  // A high table for quick chats, focus booths, a printer and plants.
  const hx = 0, hz = z0 + 3.0;
  cyl(0.55, 0.55, 0.05, M.deskTop, hx, 1.08, hz, 20); cyl(0.05, 0.05, 1.05, M.metal, hx, 0.53, hz, 8); cyl(0.32, 0.36, 0.03, M.metal, hx, 0.02, hz, 14);
  S.chat = { seats: [[-0.8, 0, Math.PI / 2], [0.8, 0, -Math.PI / 2]].map(([dx, dz, f]) => ({ pos: [hx + dx, hz + dz], face: f, label: 'Chatting by the high table', level: L })), label: 'Chatting by the high table' };
  for (let i = 0; i < 2; i++) {
    const bx0 = H - 7.6 + i * 3.4, bz0 = z0 + 0.4;
    glassWall(bx0, bz0, bx0 + 2.8, bz0); glassWall(bx0, bz0, bx0, bz0 + 2.6); glassWall(bx0 + 2.8, bz0, bx0 + 2.8, bz0 + 2.6); glassWall(bx0, bz0 + 2.6, bx0 + 0.7, bz0 + 2.6); glassWall(bx0 + 1.9, bz0 + 2.6, bx0 + 2.8, bz0 + 2.6);
    box(1.4, 0.05, 0.7, M.deskTop, bx0 + 1.4, 0.75, bz0 + 0.55); chair(bx0 + 1.4, bz0 + 1.4, Math.PI);
    zoneTag('FOCUS ' + (i + 1), bx0 + 1.4, 2.9, bz0, 'room zone');
  }
  box(0.95, 0.95, 0.75, M.white, H - 1.4, 0.48, z1 - 1.0); box(0.85, 0.12, 0.6, M.dark, H - 1.4, 1.0, z1 - 1.0); // printer
  // Restrooms block at the front corner.
  const rx = -H + 4.6, rz = z1 - 1.6;
  box(5.2, 2.9, 0.15, M.wall, rx, 1.45, rz - 1.4); box(0.15, 2.9, 2.9, M.wall, rx + 2.6, 1.45, rz);
  WALLS.push([rx - 2.6, rz - 1.4, rx + 2.6, rz - 1.4, L], [rx + 2.6, rz - 1.4, rx + 2.6, rz + 1.5, L]);
  box(0.8, 2.1, 0.06, M.wood, rx - 1.0, 1.05, rz - 1.32, undefined, false); box(0.8, 2.1, 0.06, M.wood, rx + 1.2, 1.05, rz - 1.32, undefined, false);
  const sign = panel(null, 2.6, 0.32, 512, rx + 0.1, 2.45, rz - 1.31); { const g = sign.ctx; g.fillStyle = '#0e1a30'; g.fillRect(0, 0, sign.W, sign.H); g.fillStyle = '#fff'; g.font = '700 40px system-ui, sans-serif'; g.textBaseline = 'middle'; g.fillText('Women        Men', 70, sign.H / 2); sign.texture.needsUpdate = true; }
  plant(-H + 2.0, z1 - 0.2, 1.1); plant(H - 3.2, z0 + 0.2, 1.0); plant(4.5, z1 - 0.4, 1.2);
}
function buildTerrace(tx) {
  const H = bounds.halfW, Z1 = bounds.lounge0, F = bounds.front, cz = (Z1 + F) / 2;
  box(H * 2, 0.24, F - Z1, M.slab, 0, -0.12, cz, undefined, false); box(H * 2 - 0.2, 0.03, F - Z1 - 0.2, M.deck, 0, 0.015, cz, undefined, false);
  // Glass railing on the open sides.
  [[-H, F, H, F], [-H, Z1, -H, F], [H, Z1, H, F]].forEach(([a, b, c2, d]) => { const len = Math.hypot(c2 - a, d - b); const m = box(len, 1.05, 0.04, M.doorGlass, (a + c2) / 2, 0.55, (b + d) / 2, undefined, false); m.rotation.y = -Math.atan2(d - b, c2 - a); box(len, 0.05, 0.08, M.metal, (a + c2) / 2, 1.08, (b + d) / 2, undefined, false).rotation.y = m.rotation.y; WALLS.push([a, b, c2, d, 1]); });
  for (let x = -H + 3; x < H - 2; x += 7) { box(2.4, 0.5, 0.7, M.wood, x, 0.25, F - 0.6); for (let i = -1; i <= 1; i++) { const b = new THREE.Mesh(new THREE.IcosahedronGeometry(0.32, 1), M.leaf); b.position.set(x + i * 0.7, 0.75, F - 0.6); root().add(b); } }
  [[tx - 4, cz], [tx + 4, cz], [tx + 12, cz]].forEach(([x, z]) => {
    cyl(0.04, 0.04, 2.3, M.metal, x, 1.15, z, 8); const um = new THREE.Mesh(new THREE.ConeGeometry(1.4, 0.5, 8), M.umbrella); um.position.set(x, 2.45, z); root().add(um);
    cyl(0.5, 0.5, 0.04, M.deskTop, x, 0.72, z, 18); cyl(0.04, 0.04, 0.7, M.metal, x, 0.36, z, 8);
    [0, Math.PI].forEach((a) => chair(x + Math.sin(a) * 0.9, z + Math.cos(a) * 0.9, a + Math.PI));
  });
  for (let x = -H + 1; x < H; x += 1.6) { const bulb = new THREE.Mesh(new THREE.SphereGeometry(0.05, 6, 6), M.warm); bulb.position.set(x, 2.6 + Math.sin(x) * 0.08, F - 0.3); root().add(bulb); }
  FLOOR_SPOTS[1] = FLOOR_SPOTS[1] || {};
  FLOOR_SPOTS[1].terrace = { pos: [tx + 3, cz + 1.2], via: [[tx, STREET], [tx, Z1 - 1.0], [tx, Z1 + 1.2]], face: 0, label: 'Fresh air on the terrace', level: 1 };
  zoneTag('TERRACE', tx, 2.6, cz, 'room zone');
  mark('terrace', tx + 2, cz, 1);
}

/** The core beside the building: a glass lift and a staircase on every floor. */
function buildCore() {
  const k = C(), H = bounds.halfW;
  CORE = { liftFront: [k.liftX, 1.35], k };
  for (let L = 0; L < LEVELS; L++) {
    buildLevel = L;
    // floor of the lobby (with holes for the lift and the stairs on upper floors)
    if (L === 0) box(7, 0.06, k.zf - k.zb, M.floorUp, H + 3.5, 0.0, (k.zf + k.zb) / 2, undefined, false);
    else {
      box(7, 0.26, k.zf - k.zTop, M.slab, H + 3.5, -0.13, (k.zf + k.zTop) / 2, undefined, false); box(7, 0.03, k.zf - k.zTop, M.floorUp, H + 3.5, 0.02, (k.zf + k.zTop) / 2, undefined, false);
      box(0.5, 0.26, k.zTop - k.zb, M.slab, H + 3.08, -0.13, (k.zTop + k.zb) / 2, undefined, false);
      box(2.4, 0.26, k.shaft[2] - k.zb, M.slab, H + 1.6, -0.13, (k.shaft[2] + k.zb) / 2, undefined, false);
    }
    // walls of the core
    box(7, 3.3, 0.2, M.wall, H + 3.5, 1.65, k.zb, undefined, false); WALLS.push([H, k.zb, H + 7, k.zb, L]);
    glassWall(H + 7, k.zb, H + 7, k.zf, 3.2); glassWall(H, k.zf, H + 7, k.zf, 3.2);
    box(0.2, 3.3, 0.2, M.metal, H + 7, 1.65, k.zf, undefined, false);
    // lift shaft (glass) with doors facing the lobby
    glassWall(k.shaft[0], k.shaft[2], k.shaft[0], k.shaft[3], 3.4); glassWall(k.shaft[1], k.shaft[2], k.shaft[1], k.shaft[3], 3.4); glassWall(k.shaft[0], k.shaft[2], k.shaft[1], k.shaft[2], 3.4);
    glassWall(k.shaft[0], k.shaft[3], k.liftX - 0.6, k.shaft[3], 3.4); glassWall(k.liftX + 0.6, k.shaft[3], k.shaft[1], k.shaft[3], 3.4);
    WALLS.push([k.liftX - 0.6, k.shaft[3], k.liftX + 0.6, k.shaft[3], L]); // the lift doors: you go in with the button
    const doors = [-1, 1].map((sd) => { const d = box(0.6, 2.4, 0.05, M.liftDoor, k.liftX + sd * 0.3, 1.2, k.shaft[3] + 0.02, undefined, false); d.userData.sd = sd; return d; });
    LIFT_DOORS[L] = doors;
    box(0.16, 0.26, 0.05, M.dark, k.liftX + 0.95, 1.2, k.shaft[3] + 0.04, undefined, false); box(0.07, 0.07, 0.02, M.glow, k.liftX + 0.95, 1.25, k.shaft[3] + 0.07, undefined, false); // call button
    const ind = panel(null, 0.6, 0.22, 256, k.liftX, 2.62, k.shaft[3] + 0.04); LIFT_SIGNS[L] = ind;
    mark('lift' + L, k.liftX, 1.35, L);
    // floor sign in the lobby
    const fs = panel(null, 2.2, 0.7, 512, H + 6.88, 2.2, 1.6, -Math.PI / 2); drawFloorSign(fs, L);
    plant(H + 6.3, 2.6, 1.0);
    box(0.5, 0.18, 0.05, M.exit, k.ax[0] + 0.9, 2.75, k.zTop + 0.05, undefined, false); // EXIT over the stairs
    cyl(0.11, 0.11, 0.42, M.red, H + 6.7, 0.21, -0.5, 12);
    // stairs to the next floor
    if (L < LEVELS - 1) buildStairs(k);
    // stair-well rails (all floors)
    WALLS.push([k.ax[0], k.zTop, k.ax[0], k.zBack, L], [k.bx[1], k.zTop, k.bx[1], k.zBack, L], [k.ax[0], k.zBack, k.bx[1], k.zBack, L], [k.ax[1], k.zTop, k.ax[1], k.zLand, L]);
    if (L === 0) WALLS.push(Object.assign([k.bx[0], k.zTop, k.bx[1], k.zTop, L], { entry: true }));
    if (L === LEVELS - 1) WALLS.push(Object.assign([k.ax[0], k.zTop, k.ax[1], k.zTop, L], { entry: true }));
    if (L === LEVELS - 1 && L > 0) { box(1.65, 1.0, 0.04, M.doorGlass, (k.ax[0] + k.ax[1]) / 2, 0.5, k.zTop, undefined, false); }
    if (L === 0 && LEVELS > 1) box(1.65, 1.0, 0.04, M.doorGlass, (k.bx[0] + k.bx[1]) / 2, 0.5, k.zTop, undefined, false);
  }
  buildLevel = 0;
  // The lift car, which rides between the floors.
  const car = new THREE.Group(); car.position.set(k.liftX, 0, (k.shaft[2] + k.shaft[3]) / 2); scene.add(car);
  box(2.3, 0.1, 2.7, M.metal, 0, 0.05, 0, car, false); box(2.3, 0.08, 2.7, M.metal, 0, 2.62, 0, car, false);
  box(2.0, 0.04, 2.4, M.glow, 0, 2.56, 0, car, false);
  box(0.05, 2.5, 2.7, M.doorGlass, -1.13, 1.3, 0, car, false); box(0.05, 2.5, 2.7, M.doorGlass, 1.13, 1.3, 0, car, false); box(2.3, 2.5, 0.05, M.doorGlass, 0, 1.3, -1.33, car, false);
  box(2.0, 0.04, 0.04, M.metal, 0, 0.95, -1.28, car, false);
  LIFT = { car, level: 0, y: 0, doors: 0 };
  drawLiftSigns();
}
const LIFT_DOORS = {}, LIFT_SIGNS = {};
function buildStairs(k) {
  const n = 15, rise = FH / 2 / n, run = (k.zTop - k.zLand) / n;
  for (let i = 0; i < n; i++) {
    box(1.6, 0.06, run + 0.02, M.step, (k.ax[0] + k.ax[1]) / 2, (i + 1) * rise - 0.03, k.zTop - (i + 0.5) * run, undefined, false); // flight up (towards the back)
    box(1.6, 0.06, run + 0.02, M.step, (k.bx[0] + k.bx[1]) / 2, FH / 2 + (i + 1) * rise - 0.03, k.zLand + (i + 0.5) * run, undefined, false); // second flight back to the front
  }
  box(k.bx[1] - k.ax[0], 0.12, k.zLand - k.zBack, M.step, (k.ax[0] + k.bx[1]) / 2, FH / 2 - 0.06, (k.zLand + k.zBack) / 2, undefined, false); // landing
  const len = Math.hypot(k.zTop - k.zLand, FH / 2), ang = Math.atan2(FH / 2, k.zTop - k.zLand);
  [[k.ax[0] + 0.03, FH / 4, 1], [k.ax[1], FH / 4, 1], [k.ax[1], FH * 0.75, -1], [k.bx[1] - 0.03, FH * 0.75, -1]].forEach(([x, y, dir]) => {
    const g = box(0.04, 1.0, len, M.doorGlass, x, y + 0.5, (k.zTop + k.zLand) / 2, undefined, false); g.rotation.x = dir * ang;
    const r = box(0.06, 0.05, len, M.metal, x, y + 1.0, (k.zTop + k.zLand) / 2, undefined, false); r.rotation.x = dir * ang;
  });
}
function drawFloorSign(p, L) {
  const g = p.ctx; g.fillStyle = '#0b1530'; g.fillRect(0, 0, p.W, p.H); g.fillStyle = accent(); g.fillRect(0, 0, 14, p.H);
  g.fillStyle = '#fff'; g.font = '800 64px system-ui, sans-serif'; g.textBaseline = 'middle'; g.fillText(L === 0 ? 'G' : String(L), 36, p.H / 2);
  g.font = '600 26px system-ui, sans-serif'; g.fillStyle = '#c8d6f5'; g.fillText(clip(g, floorName(L), p.W - 140), 120, p.H / 2);
  p.texture.needsUpdate = true;
}
function drawLiftSigns() {
  Object.keys(LIFT_SIGNS).forEach((L) => { const p = LIFT_SIGNS[L], g = p.ctx; g.fillStyle = '#05080f'; g.fillRect(0, 0, p.W, p.H); g.fillStyle = '#ffb04a'; g.font = '800 64px ui-monospace, monospace'; g.textAlign = 'center'; g.textBaseline = 'middle'; g.fillText(LIFT ? (LIFT.level === 0 ? 'G' : String(LIFT.level)) : 'G', p.W / 2, p.H / 2 + 4); p.texture.needsUpdate = true; });
}
function floorName(L) {
  const names = rooms.filter((r) => r.level === L).map((r) => r.o.name);
  if (L === 0) return names.length ? 'Lobby · ' + names.join(', ') : 'Lobby, lounge & cafeteria';
  return names.length ? names.join(', ') : (L === 1 ? 'Open floor & terrace' : 'Open floor');
}
function buildRoof() {
  const H = bounds.halfW, B = bounds.back, top = LEVELS * FH, front = LEVELS > 1 ? bounds.lounge0 : bounds.front, cz = (B + front) / 2;
  ROOF = new THREE.Group(); ROOF.position.y = top; scene.add(ROOF);
  const prev = curParent; curParent = ROOF;
  box(H * 2 + 0.6, 0.3, front - B + 0.6, M.slab, 0, 0.0, cz, undefined, false);
  box(H * 2 + 0.6, 0.6, 0.2, M.wall, 0, 0.45, B - 0.2, undefined, false); box(H * 2 + 0.6, 0.6, 0.2, M.wall, 0, 0.45, front + 0.2, undefined, false);
  box(0.2, 0.6, front - B + 0.6, M.wall, -H - 0.2, 0.45, cz, undefined, false); box(0.2, 0.6, front - B + 0.6, M.wall, H + 0.2, 0.45, cz, undefined, false);
  for (let i = 0; i < 4; i++) { box(1.6, 1.0, 1.2, M.white, -H + 4 + i * 2.4, 0.65, B + 2); cyl(0.4, 0.4, 0.1, M.dark, -H + 4 + i * 2.4, 1.2, B + 2, 16); } // AC units
  for (let r = 0; r < 3; r++) for (let c = 0; c < 6; c++) { const pnl = box(1.9, 0.05, 1.1, M.solar, 2 + c * 2.1, 0.55, B + 3 + r * 1.6, undefined, false); pnl.rotation.x = -0.35; }
  cyl(1.2, 1.2, 2.2, M.white, H - 3, 1.25, front - 3, 20); // water tank
  box(7.4, 3.6, 7.5, M.wall, H + 3.5, 1.8 - 0.15, (C().zf + C().zb) / 2, undefined, false); // lift machine room on the core
  curParent = prev;
}

/** Shows one floor (and the ones below it); upper floors are lifted off like a doll's house. 'all' = the whole building. */
function setView(v, quiet) {
  viewLevel = v;
  const top = v === 'all' ? LEVELS - 1 : v;
  FLOORG.forEach((g, i) => { g.visible = i <= top; });
  if (ROOF) ROOF.visible = v === 'all';
  if (LIFT) LIFT.car.visible = v === 'all' || LIFT.level <= top;
  document.querySelectorAll('.floor-bar [data-level]').forEach((b) => b.classList.toggle('on', b.dataset.level === String(v)));
  if (!quiet && !walk.on) resetView();
}
function startLevel() {
  if (LEVELS === 1) return 0;
  const count = new Array(LEVELS).fill(0);
  people.forEach((p) => { if (p.g.visible) count[p.level] += p.a.you ? 0.5 : 1; });
  let best = 0; count.forEach((n, i) => { if (n > count[best]) best = i; });
  return best;
}
function buildFloorBar() {
  const bar = el('div', 'floor-bar', stage);
  const add = (label, level, title) => { const b = el('button', 'floor-btn', bar, label); b.type = 'button'; b.dataset.level = String(level); b.title = title; b.addEventListener('click', () => { if (walk.on) toggleWalk(false); select(null); setView(level); }); return b; };
  if (DATA.canEdit && LEVELS < 6) { const p = el('button', 'floor-btn plus', bar, '+'); p.type = 'button'; p.title = 'Add a floor to the building'; p.addEventListener('click', () => changeFloors(LEVELS + 1)); }
  add('<svg viewBox="0 0 24 24" class="i"><path d="M4 21V7l8-4 8 4v14M9 21v-6h6v6M8 10h2M14 10h2"/></svg>', 'all', 'The whole building from outside');
  for (let L = LEVELS - 1; L >= 0; L--) add(`<b>${L === 0 ? 'G' : L}</b>`, L, (L === 0 ? 'Ground floor' : 'Floor ' + L) + ': ' + floorName(L));
  if (DATA.canEdit && LEVELS > 1) { const m = el('button', 'floor-btn minus', bar, '−'); m.type = 'button'; m.title = 'Remove the top floor'; m.addEventListener('click', () => { if (confirm('Remove floor ' + (LEVELS - 1) + '? Offices on it move to the floors below.')) changeFloors(LEVELS - 1); }); }
}
async function changeFloors(n) {
  if (!DATA.urls.floors) return;
  const res = await pilot.post(DATA.urls.floors, { floors: n }); const d = await res.json().catch(() => ({}));
  if (!res.ok) { pilot.toast(d.error || d.message || 'Could not change the floors.', true); return; }
  pilot.toast(n > LEVELS ? 'Floor added. Building it…' : 'Floor removed.'); setTimeout(() => location.reload(), 700);
}

// --- Mac computers: what each person is working on, live on their screen

const IMAC = [0x9fb8d6, 0xb7d6b0, 0xe8b9b0, 0xd9c3e8, 0xe9d7a6, 0xbfc5cc, 0x9ec9d9];
function makeScreen(w = 512, h = 320) {
  const canvas = document.createElement('canvas'); canvas.width = w; canvas.height = h;
  const tex = new THREE.CanvasTexture(canvas); tex.colorSpace = THREE.SRGBColorSpace; tex.anisotropy = 4;
  const mat = new THREE.MeshStandardMaterial({ map: tex, emissiveMap: tex, emissive: 0xffffff, emissiveIntensity: 0.7, roughness: 0.3 });
  mat.userData.mac = true;
  const scr = { canvas, ctx: canvas.getContext('2d'), tex, mat, key: '', t: 0 };
  mat.userData.scr = scr;
  return scr;
}
function macDesk(g, w, d, grand, index) {
  const scr = makeScreen();
  const shell = new THREE.MeshStandardMaterial({ color: IMAC[index % IMAC.length], roughness: 0.32, metalness: 0.35 });
  box(0.9, 0.6, 0.028, shell, 0, 1.3, 0.2, g); box(0.9, 0.12, 0.03, shell, 0, 0.94, 0.2, g); // the all-in-one: panel and chin
  box(0.86, 0.5, 0.004, M.white, 0, 1.32, 0.184, g, false); // white bezel
  const glass = new THREE.Mesh(new THREE.PlaneGeometry(0.8, 0.45), scr.mat); glass.position.set(0, 1.32, 0.181); glass.rotation.y = Math.PI; g.add(glass);
  const st = box(0.2, 0.34, 0.03, M.alu, 0, 1.0, 0.26, g); st.rotation.x = 0.18; box(0.22, 0.012, 0.2, M.alu, 0, 0.787, 0.3, g, false); // stand and foot
  box(0.42, 0.012, 0.13, M.alu, 0, 0.787, -0.22, g, false); box(0.39, 0.006, 0.1, M.white, 0, 0.796, -0.22, g, false); // keyboard
  box(0.06, 0.016, 0.11, M.white, 0.34, 0.789, -0.22, g, false); // mouse
  if (grand || index % 3 === 1) { // a laptop beside it
    const lx = grand ? 1.0 : -0.72;
    box(0.33, 0.014, 0.23, M.alu, lx, 0.787, -0.12, g, false);
    const lap = makeScreen(256, 160); drawLaptop(lap, index);
    const lid = new THREE.Group(); lid.position.set(lx, 0.795, -0.01); lid.rotation.x = 0.28; g.add(lid);
    box(0.33, 0.22, 0.008, M.alu, 0, 0.11, 0, lid, false);
    const ls = new THREE.Mesh(new THREE.PlaneGeometry(0.3, 0.19), lap.mat); ls.position.set(0, 0.11, -0.005); ls.rotation.y = Math.PI; lid.add(ls);
  }
  return scr;
}
function drawLaptop(scr, i) {
  const g = scr.ctx, W = scr.canvas.width, H = scr.canvas.height;
  const grd = g.createLinearGradient(0, 0, W, H); grd.addColorStop(0, '#1f3b73'); grd.addColorStop(1, '#3b1f5f'); g.fillStyle = grd; g.fillRect(0, 0, W, H);
  g.fillStyle = '#ffffffee'; roundRect(g, 14, 18, W - 28, H - 40, 8); g.fill();
  g.fillStyle = '#0e1a30'; g.font = '700 15px system-ui, sans-serif'; g.fillText(['Calendar', 'Mail', 'Sheets', 'Notes'][i % 4], 24, 38);
  for (let r = 0; r < 5; r++) { g.fillStyle = ['#cfe0ff', '#ffe2b8', '#d4f5df'][r % 3]; g.fillRect(24, 50 + r * 18, (W - 70) * (0.4 + ((r * 37 + i * 13) % 50) / 100), 10); }
  scr.tex.needsUpdate = true;
}
function macChrome(g, W, H, title) {
  const grd = g.createLinearGradient(0, 0, W, H); grd.addColorStop(0, '#2a4f8f'); grd.addColorStop(0.55, '#5a3f8f'); grd.addColorStop(1, '#c0587a'); g.fillStyle = grd; g.fillRect(0, 0, W, H);
  g.fillStyle = 'rgba(255,255,255,.72)'; g.fillRect(0, 0, W, 16);
  g.fillStyle = '#111'; g.font = '700 10px system-ui, sans-serif'; g.textBaseline = 'middle'; g.fillText('Pilot    File    Edit    View    Window    Help', 12, 8);
  const d = new Date(); g.textAlign = 'right'; g.fillText(d.toLocaleTimeString([], { hour: '2-digit', minute: '2-digit' }), W - 10, 8); g.textAlign = 'left';
  g.fillStyle = '#f7f8fb'; roundRect(g, 18, 26, W - 36, H - 70, 9); g.fill();
  g.fillStyle = '#e9edf4'; roundRect(g, 18, 26, W - 36, 24, 9); g.fill(); g.fillRect(18, 40, W - 36, 10);
  ['#ff5f57', '#febc2e', '#28c840'].forEach((c, i) => { g.fillStyle = c; g.beginPath(); g.arc(32 + i * 14, 38, 4.5, 0, Math.PI * 2); g.fill(); });
  g.fillStyle = '#3a4456'; g.font = '600 11px system-ui, sans-serif'; g.textAlign = 'center'; g.fillText(title, W / 2, 38); g.textAlign = 'left';
  g.fillStyle = 'rgba(255,255,255,.35)'; roundRect(g, W / 2 - 110, H - 36, 220, 28, 9); g.fill(); // dock
  ['#3b82f6', '#22c55e', '#f59e0b', '#ef4444', '#a855f7', '#06b6d4', '#64748b'].forEach((c, i) => { g.fillStyle = c; roundRect(g, W / 2 - 100 + i * 29, H - 32, 22, 20, 5); g.fill(); });
}
/** Draws what this person is doing right now on their Mac. */
function drawScreen(seat, force) {
  const scr = seat.scr, p = seat.person; if (!scr || !p) return;
  const g = scr.ctx, W = scr.canvas.width, H = scr.canvas.height, s = stateOf(p.a);
  const away = s === 'away' || s === 'off' || p.at || (p.mode !== 'sit' && p.mode !== 'attend');
  const typed = Math.floor(clock.elapsedTime * 7);
  const mineG = (board.guests || []).filter((x) => x.agent === p.a.id);
  const key = [away, s, p.a.status, p.a.queued, (board.guests || []).length, mineG.map((x) => x.id + ':' + x.last_in_id + ':' + x.last_out_id).join(','), s === 'busy' ? typed : Math.floor(Date.now() / 60000)].join('|');
  if (!force && key === scr.key) return;
  scr.key = key;
  if (away) { // lock screen
    const grd = g.createLinearGradient(0, 0, W, H); grd.addColorStop(0, '#0f1f3d'); grd.addColorStop(1, '#2b1d4d'); g.fillStyle = grd; g.fillRect(0, 0, W, H);
    g.fillStyle = '#fff'; g.textAlign = 'center'; g.font = '200 64px system-ui, sans-serif'; g.fillText(new Date().toLocaleTimeString([], { hour: '2-digit', minute: '2-digit' }), W / 2, H / 2 - 10);
    g.font = '500 16px system-ui, sans-serif'; g.fillStyle = '#c8d6f5'; g.fillText(p.a.name + (s === 'off' ? ' · off duty' : ' · away'), W / 2, H / 2 + 34); g.textAlign = 'left';
    scr.tex.needsUpdate = true; return;
  }
  const job = p.a.job || '', chatJob = ['sales', 'support', 'reception', 'orders', 'followup'].includes(job) || (p.a.type === 'human' && !job);
  if (s === 'busy' && !(chatJob && /chat|repl|message|answer/i.test(p.a.status || ''))) { // working on a task
    macChrome(g, W, H, 'Pilot — Tasks');
    g.fillStyle = '#0e1a30'; g.font = '700 16px system-ui, sans-serif'; g.fillText(clip(g, p.a.status || 'Working', W - 80), 34, 72);
    g.fillStyle = '#64748b'; g.font = '500 11px system-ui, sans-serif'; g.fillText('In progress · ' + (p.a.queued ? p.a.queued + ' more waiting' : 'nothing else waiting'), 34, 90);
    const lines = 9, shown = typed % (lines * 14);
    for (let i = 0; i < lines; i++) { const full = 0.35 + ((i * 37) % 55) / 100, wd = Math.max(0, Math.min(full, (shown - i * 14) / 14 * full)); g.fillStyle = i % 4 === 0 ? '#cfe0ff' : '#e3e7ef'; g.fillRect(34, 104 + i * 14, (W - 90) * wd, 7); }
    if (typed % 2) { g.fillStyle = '#2563eb'; g.fillRect(34 + (W - 90) * 0.5, 104 + Math.min(lines - 1, Math.floor(shown / 14)) * 14 - 2, 2, 11); }
  } else if (chatJob) { // the chats screen
    macChrome(g, W, H, 'Pilot — Chats');
    // This employee's own chats first; the one sitting across the desk is open on the screen.
    const across = seat.visitors && seat.visitors.find((v) => v.by) ? seat.visitors.find((v) => v.by).by.who : null;
    const all = board.guests || [];
    const list = [...(across ? [across] : []), ...mineG.filter((x) => !across || x.id !== across.id), ...all.filter((x) => x.agent !== p.a.id)].slice(0, 7);
    g.fillStyle = '#eef2f7'; g.fillRect(18, 50, 150, H - 94);
    list.forEach((x, i) => { g.fillStyle = x.waiting ? '#f59e0b' : '#22c55e'; g.beginPath(); g.arc(34, 66 + i * 26, 7, 0, Math.PI * 2); g.fill(); g.fillStyle = '#0e1a30'; g.font = '600 10.5px system-ui, sans-serif'; g.fillText(clip(g, x.name, 110), 48, 64 + i * 26); g.fillStyle = '#64748b'; g.font = '400 9px system-ui, sans-serif'; g.fillText(clip(g, x.why || '', 110), 48, 75 + i * 26); });
    if (!list.length) { g.fillStyle = '#64748b'; g.font = '500 11px system-ui, sans-serif'; g.fillText('No chats right now', 30, 70); }
    const cur = across || mineG[0] || list[0];
    g.fillStyle = '#0e1a30'; g.font = '700 12px system-ui, sans-serif'; g.fillText(cur ? cur.name : 'Chats', 182, 66);
    if (cur && cur.stage) { g.fillStyle = '#64748b'; g.font = '500 9.5px system-ui, sans-serif'; g.fillText(clip(g, cur.stage, 120), W - 150, 66); }
    const talk = cur ? (cur.turn === 'customer' ? [['out', cur.last_out], ['in', cur.last_in]] : [['in', cur.last_in], ['out', cur.last_out]]).filter((x) => x[1]) : [['in', 'Hello']];
    (talk.length ? talk : [['in', cur ? cur.why : 'Hello']]).forEach(([d, t], i) => {
      const out = d === 'out', bw = Math.min(200, 30 + String(t || '').length * 5.2), x = out ? W - 30 - bw : 182;
      g.fillStyle = out ? '#d9fdd3' : '#ffffff'; roundRect(g, x, 80 + i * 34, bw, 24, 7); g.fill(); g.fillStyle = '#0e1a30'; g.font = '400 10px system-ui, sans-serif'; g.fillText(clip(g, t || '', bw - 14), x + 7, 92 + i * 34);
    });
    if ((s === 'busy' || (cur && cur.turn === 'customer')) && typed % 2) { g.fillStyle = '#64748b'; g.font = 'italic 10px system-ui, sans-serif'; g.fillText(p.a.name + ' is typing…', 182, H - 52); }
  } else { // today's numbers
    macChrome(g, W, H, 'Pilot — Today');
    const b = board || {}, cells = [['Leads', b.leads], ['Sales', b.sales], ['Chats waiting', b.waiting], ['To ship', b.to_ship]];
    cells.forEach(([l, v], i) => { const x = 34 + (i % 2) * ((W - 70) / 2), y = 62 + Math.floor(i / 2) * 60; g.fillStyle = '#eef2f7'; roundRect(g, x, y, (W - 90) / 2, 50, 8); g.fill(); g.fillStyle = '#64748b'; g.font = '500 10px system-ui, sans-serif'; g.fillText(l, x + 10, y + 16); g.fillStyle = '#0e1a30'; g.font = '800 20px system-ui, sans-serif'; g.fillText(String(v ?? 0), x + 10, y + 38); });
  }
  scr.tex.needsUpdate = true;
}
let screenT = 0;
function tickScreens(dt) {
  if ((screenT += dt) < 0.5) return; screenT = 0;
  rooms.forEach((r) => { if (viewLevel !== 'all' && r.level !== viewLevel) return; r.seats.forEach((s) => drawScreen(s)); });
  if (walk.talk && walk.talkEl && !walk.talkEl.hidden) {
    const sc = walk.talk.slot && walk.talk.slot.scr, cv = walk.talkEl.querySelector('.talk-screen');
    if (cv) { cv.hidden = !sc; if (sc) cv.getContext('2d').drawImage(sc.canvas, 0, 0, cv.width, cv.height); }
  }
}

// --- manners: people stop, stand and ask if you need anything

function greeting(q) {
  const h = new Date().getHours(), part = h < 12 ? 'Good morning' : h < 17 ? 'Good afternoon' : 'Good evening';
  const me = firstName(walk.p && walk.p.a ? walk.p.a.name : '');
  const who = me && me !== 'You' ? ', ' + me : '';
  if (q.a.reception) return part + who + '! Shall I tell you who is waiting?';
  if (stateOf(q.a) === 'busy') return part + who + '! I am on: ' + String(q.a.status || 'a task').slice(0, 60) + '. Do you need anything?';
  return part + who + '! Do you need anything?';
}
function startAttend(q) {
  q.attending = { wasSeated: q.mode === 'sit' && !q.at, at: q.at };
  if (q.mode === 'walk') { q.path = []; q.next = null; q.transfer = null; }
  if (q.mode === 'sit' && !q.at && q.slot && q.slot.seat) { // stands up beside the chair
    const s = q.slot.seat, side = q.slot.aisle !== undefined && q.slot.aisle < s[0] ? -1 : 1;
    q.g.position.set(s[0] + side * 0.62, 0, s[1] + 0.15);
  }
  q.mode = 'attend'; q.doing = ''; pose(q, 'stand');
  const hi = greeting(q); say(q, hi, 7); if (play.on) speak(hi, q);
}
function endAttend(q) {
  const was = q.attending; q.attending = null;
  if (!was) return;
  q.mode = 'stand'; q.at = was.at || null;
  if (q.goal === 'call') return;
  say(q, 'Okay, I will be at my desk.', 3);
  go(q, null, '');
}
let mannersT = 0;
function tickManners(dt) {
  if (!walk.on || !walk.p || walk.ride || walk.drive) return;
  const P = walk.p.g.position, lvl = walk.stair !== null ? -1 : walk.level;
  people.forEach((q) => {
    if (q === walk.p || q.player || !q.g.visible) return;
    const d = q.level === lvl ? Math.hypot(q.g.position.x - P.x, q.g.position.z - P.z) : 99;
    if (q.attending) {
      if (d > 3.8 && walk.talk !== q) endAttend(q);
      else if (q.mode === 'attend') turnTo(q, Math.atan2(P.x - q.g.position.x, P.z - q.g.position.z), dt);
      return;
    }
    if (d < 2.3 && q.goal !== 'call' && q.mode !== 'sofa' && !q.transfer) startAttend(q);
  });
  if ((mannersT += dt) < 1) return; mannersT = 0;
  if (lvl === 0) guests.forEach((g) => { // clients say hello when you come by
    if (g.state !== 'seated' && g.state !== 'queue') return;
    const pos = guestPos(g), d = Math.hypot(pos.x - P.x, pos.z - P.z);
    if (d < 2.0 && (!g.helloAt || clock.elapsedTime - g.helloAt > 40)) {
      g.helloAt = clock.elapsedTime;
      g.sayText = 'Hello! ' + (g.who.waiting ? "I'm waiting to talk to someone" + (g.who.why ? ': ' + g.who.why : '.') : g.who.with ? g.who.with + ' is helping me.' : 'Your team is helping me on WhatsApp.');
      g.sayText = g.sayText.slice(0, 120); g.sayUntil = clock.elapsedTime + 7;
    }
  });
}

// --- easy walking: paths around walls, "Go to", lift rides, stairs

const GRIDS = {};
function walkable(x, z, level) {
  const H = bounds.halfW, k = C();
  if (level === 0) return true;
  const inBuilding = x > -H && x < H && z > bounds.back && z < bounds.lounge0;
  const inCore = x > k.x0 - 0.1 && x < k.x1 && z > k.zb && z < k.zf;
  const onTerrace = level === 1 && x > -H && x < H && z >= bounds.lounge0 - 0.1 && z < bounds.front;
  return inBuilding || inCore || onTerrace;
}
function inWell(x, z) { const k = C(); return { A: x > k.ax[0] && x < k.ax[1] && z > k.zLand && z < k.zTop, B: x > k.bx[0] && x < k.bx[1] && z > k.zLand && z < k.zTop, land: x > k.ax[0] && x < k.bx[1] && z >= k.zBack && z <= k.zLand }; }
function stairHeight(x, z) {
  const k = C(), w = inWell(x, z);
  if (w.A) return (k.zTop - z) / (k.zTop - k.zLand) * FH / 2;
  if (w.land) return FH / 2;
  if (w.B) return FH / 2 + (z - k.zLand) / (k.zTop - k.zLand) * FH / 2;
  return null;
}
function gridFor(level) {
  if (GRIDS[level]) return GRIDS[level];
  const H = bounds.halfW, cell = 0.5, x0 = -H - 15, z0 = bounds.back - 7, x1 = H + 12, z1 = bounds.front + 25;
  const w = Math.ceil((x1 - x0) / cell), h = Math.ceil((z1 - z0) / cell), block = new Uint8Array(w * h);
  const walls = WALLS.filter((s) => (s[4] || 0) === level || s[4] === -1);
  const doors = DOORS.filter((d) => (d.level || 0) === level && d.locked);
  for (let j = 0; j < h; j++) for (let i = 0; i < w; i++) {
    const x = x0 + (i + 0.5) * cell, z = z0 + (j + 0.5) * cell;
    let b = !walkable(x, z, level);
    const wl = inWell(x, z); if (wl.A || wl.B || wl.land) b = true; // the stairs are walked by hand
    if (!b) for (const s of walls) if (dist2seg(x, z, s) < 0.34) { b = true; break; }
    if (!b) for (const d of doors) if (dist2seg(x, z, d.seg) < 0.34) { b = true; break; }
    block[j * w + i] = b ? 1 : 0;
  }
  return (GRIDS[level] = { x0, z0, w, h, cell, block });
}
function findPath(level, from, to) {
  const G = gridFor(level), { x0, z0, w, h, cell, block } = G;
  const idx = (x, z) => { const i = Math.floor((x - x0) / cell), j = Math.floor((z - z0) / cell); return i < 0 || j < 0 || i >= w || j >= h ? -1 : j * w + i; };
  const near = (n) => { if (n >= 0 && !block[n]) return n; const ci = n % w, cj = Math.floor(n / w); for (let r = 1; r < 8; r++) for (let dj = -r; dj <= r; dj++) for (let di = -r; di <= r; di++) { const i = ci + di, j = cj + dj; if (i >= 0 && j >= 0 && i < w && j < h && !block[j * w + i]) return j * w + i; } return -1; };
  const s = near(idx(from[0], from[1])), t = near(idx(to[0], to[1]));
  if (s < 0 || t < 0) return null;
  const g = new Float32Array(w * h).fill(Infinity), came = new Int32Array(w * h).fill(-1), open = [s]; g[s] = 0;
  const hx = (n) => { const dx = Math.abs(n % w - t % w), dz = Math.abs(Math.floor(n / w) - Math.floor(t / w)); return Math.max(dx, dz) + 0.414 * Math.min(dx, dz); };
  const f = new Float32Array(w * h).fill(Infinity); f[s] = hx(s);
  const closed = new Uint8Array(w * h); let guard = 0;
  while (open.length && guard++ < 60000) {
    let bi = 0; for (let i = 1; i < open.length; i++) if (f[open[i]] < f[open[bi]]) bi = i;
    const n = open[bi]; open[bi] = open[open.length - 1]; open.pop();
    if (n === t) break;
    closed[n] = 1;
    const ci = n % w, cj = Math.floor(n / w);
    for (let dj = -1; dj <= 1; dj++) for (let di = -1; di <= 1; di++) {
      if (!di && !dj) continue;
      const i = ci + di, j = cj + dj; if (i < 0 || j < 0 || i >= w || j >= h) continue;
      const m = j * w + i; if (block[m] || closed[m]) continue;
      if (di && dj && (block[cj * w + i] || block[j * w + ci])) continue;
      const ng = g[n] + (di && dj ? 1.414 : 1);
      if (ng < g[m]) { g[m] = ng; f[m] = ng + hx(m); came[m] = n; if (!open.includes(m)) open.push(m); }
    }
  }
  if (came[t] < 0 && s !== t) return null;
  const cells = []; for (let n = t; n >= 0 && n !== s; n = came[n]) cells.push(n); cells.reverse();
  const pts = cells.map((n) => [x0 + (n % w + 0.5) * cell, z0 + (Math.floor(n / w) + 0.5) * cell]);
  // Keep only the corners: straight lines wherever nothing is in the way.
  const clear = (a, b) => { const L = Math.hypot(b[0] - a[0], b[1] - a[1]), n = Math.ceil(L / 0.25); for (let i = 1; i < n; i++) { const x = a[0] + (b[0] - a[0]) * i / n, z = a[1] + (b[1] - a[1]) * i / n; const k = idx(x, z); if (k < 0 || block[k]) return false; } return true; };
  const out = []; let cur = from;
  for (let i = 0; i < pts.length; i++) { if (i === pts.length - 1 || !clear(cur, pts[i + 1])) { out.push(pts[i]); cur = pts[i]; } }
  out.push(to);
  return out;
}
/** Walk to a place, on this floor or another one (through the lift). */
function goTo(dest) {
  if (!walk.on || !walk.p || walk.ride) return;
  walk.info && (walk.infoEl.hidden = true);
  const p = walk.p.g.position, lvl = walk.stair !== null ? Math.round(p.y / FH) : walk.level;
  const level = dest.level || 0;
  if (level !== lvl) {
    const liftP = [C().liftX, 1.35], path = findPath(lvl, [p.x, p.z], liftP);
    if (!path) { pilot.toast('Cannot find a way there from here.', true); return; }
    walk.waypoints = path; walk.after = () => rideLift(level, () => { const pp = walk.p.g.position; const p2 = findPath(level, [pp.x, pp.z], dest.pos); if (p2) { walk.waypoints = p2; walk.after = dest.then || null; } });
  } else {
    const path = findPath(level, [p.x, p.z], dest.pos);
    if (!path) { pilot.toast('Cannot find a way there from here.', true); return; }
    walk.waypoints = path; walk.after = dest.then || null;
  }
  walk.target = null;
}
function walkClick() {
  if (!walk.p || walk.ride) return;
  const lvl = walk.stair !== null ? null : walk.level; if (lvl === null) return;
  const hitP = ray.intersectObjects([...people.values()].filter((q) => q.g.visible && q.level === lvl && !q.player).map((q) => q.g), true)[0];
  if (hitP) { let o = hitP.object; while (o && !o.userData.agentId) o = o.parent; const q = o && people.get(o.userData.agentId); if (q) { goTo({ pos: [q.g.position.x + 0.9, q.g.position.z + 0.9], level: lvl, then: () => openTalk(q) }); return; } }
  const pt = new THREE.Vector3();
  if (ray.ray.intersectPlane(new THREE.Plane(new THREE.Vector3(0, 1, 0), -lvl * FH), pt)) goTo({ pos: [pt.x, pt.z], level: lvl });
}
function rideLift(to, done) {
  const k = C();
  walk.ride = { to, t: 0, phase: 'in', done, from: walk.level };
  walk.waypoints = null; walk.target = null;
  closeTalk();
}
function tickLift(dt) {
  if (!LIFT) return;
  const r = walk.ride, k = C();
  let open = 0;
  if (r) {
    r.t += dt;
    const p = walk.p, b0x = p.g.position.x, b0z = p.g.position.z;
    queueMicrotask(() => { const ddx = p.g.position.x - b0x, ddz = p.g.position.z - b0z; if (ddx || ddz) { camera.position.x += ddx; camera.position.z += ddz; controls.target.x += ddx; controls.target.z += ddz; } });
    if (r.phase === 'in') {
      open = 1;
      if (r.t < 0.05 && !r.called) { r.called = true; LIFT.level = r.from; LIFT.y = r.from * FH; play2('ding', 0.7); }
      const tgt = [k.liftX, (k.shaft[2] + k.shaft[3]) / 2];
      if (stepAlong(p, [tgt], dt, 2.4) || r.t > 1.4) { p.g.position.x = tgt[0]; p.g.position.z = tgt[1]; turnTo(p, 0, 1); r.phase = 'close'; r.t = 0; }
    } else if (r.phase === 'close') { if (!r.closing) { r.closing = true; play2('door', 0.8); } open = Math.max(0, 1 - r.t / 0.6); if (r.t > 0.7) { r.phase = 'move'; r.t = 0; r.y0 = LIFT.y; liftMotor(true); } }
    else if (r.phase === 'move') {
      const dur = 0.8 + Math.abs(r.to - r.from) * 0.9, u = Math.min(1, r.t / dur), e = u < 0.5 ? 2 * u * u : 1 - Math.pow(-2 * u + 2, 2) / 2;
      const y = r.y0 + (r.to * FH - r.y0) * e, dy = y - LIFT.y; LIFT.y = y;
      p.g.position.y = y; camera.position.y += dy; controls.target.y += dy; if (flyTo) { flyTo.pos.y += dy; flyTo.target.y += dy; }
      const lv = Math.round(y / FH); if (lv !== LIFT.level) { LIFT.level = lv; drawLiftSigns(); if (viewLevel !== 'all') setView(Math.max(lv, Math.min(r.to, lv)), true); }
      if (u >= 1) { LIFT.level = r.to; walk.level = r.to; setView(r.to, true); drawLiftSigns(); r.phase = 'open'; r.t = 0; liftMotor(false); play2('ding'); setTimeout(() => play2('door', 0.8), 250); }
    } else if (r.phase === 'open') {
      open = Math.min(1, r.t / 0.6);
      if (r.t > 0.6) { const out = [k.liftX, 1.5]; if (stepAlong(p, [out], dt, 2.4)) { walk.ride = null; if (r.done) r.done(); } }
    }
  }
  LIFT.car.position.y = LIFT.y;
  LIFT.car.visible = viewLevel === 'all' || LIFT.level <= (viewLevel === 'all' ? LEVELS : viewLevel);
  Object.keys(LIFT_DOORS).forEach((L) => { const o = Number(L) === LIFT.level ? open : 0; LIFT_DOORS[L].forEach((d) => { d.position.x = k.liftX + d.userData.sd * (0.3 + o * 0.55); }); });
}
function showLiftPanel() {
  const n = walk.infoEl; n.hidden = false; closeTalk();
  n.querySelector('b').textContent = 'Lift'; n.querySelector('small').textContent = 'Choose a floor';
  const log = n.querySelector('.talk-log'); log.innerHTML = '';
  for (let L = LEVELS - 1; L >= 0; L--) {
    const b = el('button', 'talk-line info lift-btn' + (L === walk.level ? ' here' : ''), log, `<b>${L === 0 ? 'G' : L}</b><span>${esc(floorName(L))}${L === walk.level ? ' · you are here' : ''}</span>`);
    b.type = 'button'; b.disabled = L === walk.level;
    b.addEventListener('click', () => { n.hidden = true; rideLift(L, null); });
  }
}
function goToMenu() {
  const n = walk.infoEl; n.hidden = false; closeTalk();
  n.querySelector('b').textContent = 'Go to'; n.querySelector('small').textContent = 'Walks you there, through doors and the lift';
  const log = n.querySelector('.talk-log'); log.innerHTML = '';
  const item = (label, sub, dest) => { const b = el('button', 'talk-line info', log, `<b>${esc(label)}</b><span>${esc(sub)}</span>`); b.type = 'button'; b.addEventListener('click', () => { n.hidden = true; goTo(dest); }); };
  const me = walk.p;
  if (me.slot && me.slot.seat && !me.ghost) item('My desk', me.homeLevel ? 'Floor ' + me.homeLevel : 'Ground floor', { pos: [me.slot.seat[0] - 0.9, me.slot.seat[1]], level: me.homeLevel, then: () => { sitAtDesk(); } });
  const P = [['Reception', 'reception'], ['Client lounge', 'bar'], ['Cafeteria', 'cafe'], ['Data center', 'dcdoor'], ['Meeting room', 'meeting'], ['Notice board', 'notices'], ['Terrace', 'terrace'], ['My car', 'car'], ['Main entrance', 'entranceIn'], ['Boardroom', 'boardroom']];
  P.forEach(([label, key]) => { const m = MARKS[key]; if (m) item(label, (m.level || 0) ? 'Floor ' + m.level : 'Ground floor', { pos: m, level: m.level || 0 }); });
  people.forEach((q) => { if (q !== me && q.g.visible) item(q.a.name, (q.a.title || '') + ' · ' + (q.level ? 'floor ' + q.level : 'ground floor'), { pos: [q.g.position.x + 0.9, q.g.position.z + 0.9], level: q.level, then: () => openTalk(q) }); });
}

// ---------------------------------------------------------------- v11.6: play mode — the office full screen, worked like a game

const play = { on: false, el: null, map: null, win: null, frame: null, quests: null, mapT: 0, lastGuests: null, lastReports: null };
function initPlay() {
  const btn = $('play-mode'); if (!btn) return;
  const hud = play.el = el('div', 'play-hud', stage, `
    <div class="ph-me"><span class="ph-orb"></span><div><b class="ph-name"></b><small class="ph-where"></small></div><span class="ph-clock"></span></div>
    <div class="ph-quests"><b>Today</b><div class="ph-list"></div></div>
    <div class="ph-map"><canvas width="220" height="170"></canvas><small>Click the map to walk there</small></div>
    <div class="ph-bar"></div>
    <div class="ph-feed" aria-live="polite"></div>
    <div class="ph-win" hidden><div class="ph-win-h"><b></b><a class="ph-open" target="_top">Open full page ↗</a><button type="button" class="ph-x" aria-label="Close">×</button></div><iframe title="Work window"></iframe></div>
    <div class="ph-pause" hidden><div class="ph-pause-card"><h2>Paused</h2><button type="button" class="btn primary" data-p="resume">Resume</button><button type="button" class="btn" data-p="walk">Stop walking, keep full screen</button><button type="button" class="btn" data-p="exit">Exit play mode</button><p class="muted small">Keys: W A S D walk · Shift run · E talk / use · G go to · V voice task · Shift+D discussion · 1–7 open work · Tab today's list · M map · Esc pause</p></div></div>`);
  hud.hidden = true;
  play.map = hud.querySelector('.ph-map canvas'); play.win = hud.querySelector('.ph-win'); play.frame = hud.querySelector('iframe'); play.quests = hud.querySelector('.ph-list');
  const me0 = [...people.values()].find((q) => q.a.you);
  hud.querySelector('.ph-orb').textContent = ((me0 && me0.a.name) || 'Y')[0]; hud.querySelector('.ph-orb').style.setProperty('--c', (me0 && me0.a.color) || '#54c8ff');
  hud.querySelector('.ph-name').textContent = (me0 && me0.a.name) || 'You';
  const bar = hud.querySelector('.ph-bar');
  const U = DATA.urls || {};
  const slots = [
    ['Chats', U.inbox, 'M4 5h16v11H8l-4 4z'], ['Tasks', U.tasks, 'M9 6h11M9 12h11M9 18h11M4 6h.01M4 12h.01M4 18h.01'], ['Approvals', U.approvals, 'M12 3l7 3v6c0 4-3 7-7 9-4-2-7-5-7-9V6z'],
    ['Leads', U.leads, 'M16 11a4 4 0 1 0-8 0M4 21a8 8 0 0 1 16 0'], ['Orders', U.orders, 'M3 7l9-4 9 4-9 4zM3 7v10l9 4 9-4V7'], ['Data room', U.dataroom, 'M5 4h14v16H5zM9 8h6M9 12h6'], ['Reports', U.reports, 'M5 20V10M12 20V4M19 20v-7'],
  ].filter((s) => s[1]);
  slots.forEach(([label, url, d], i) => { const b = el('button', 'ph-slot', bar, `<svg viewBox="0 0 24 24" class="i"><path d="${d}"/></svg><span>${label}</span><kbd>${i + 1}</kbd>`); b.type = 'button'; b.addEventListener('click', () => openWin(label, url)); });
  const extra = [['Voice task', 'V', (e) => voiceTask(e.currentTarget)], ['Discuss', 'D', () => openDiscussion()], ['Go to', 'G', () => goToMenu()], ['Floors', '', () => showLiftPanelAnywhere()], ['Away', '', () => presence(DATA.away ? 'in' : 'away')]];
  extra.forEach(([label, k, fn]) => { const b = el('button', 'ph-slot alt', bar, `<span>${label}</span>${k ? '<kbd>' + k + '</kbd>' : ''}`); b.type = 'button'; b.dataset.k = label; b.addEventListener('click', fn); });
  play.voiceBtn = bar.querySelector('[data-k="Voice task"]');
  play.slots = slots;
  hud.querySelector('.ph-x').addEventListener('click', closeWin);
  hud.querySelector('.ph-pause').addEventListener('click', (e) => { const b = e.target.closest('[data-p]'); if (!b) return; hud.querySelector('.ph-pause').hidden = true; if (b.dataset.p === 'walk') toggleWalk(false); if (b.dataset.p === 'exit') setPlay(false); });
  play.map.addEventListener('click', mapClick);
  btn.addEventListener('click', () => setPlay(!play.on));
  document.addEventListener('fullscreenchange', () => { if (play.on && !document.fullscreenElement && !play.leaving) setPlay(false); });
  window.addEventListener('keydown', (e) => {
    if (!play.on) { if ((e.key === 'p' || e.key === 'P') && !typing() && !document.querySelector('dialog[open]') && document.body.dataset.page === 'office') { setPlay(true); e.preventDefault(); } return; }
    if (typing()) return;
    if (e.key === 'Escape') {
      e.stopImmediatePropagation(); e.preventDefault();
      if (!play.win.hidden) closeWin(); else if (walk.clientEl && !walk.clientEl.hidden) closeClient(); else if (walk.discEl && !walk.discEl.hidden && !walk.disc) walk.discEl.hidden = true; else if (walk.talkEl && !walk.talkEl.hidden) closeTalk(); else if (walk.infoEl && !walk.infoEl.hidden) walk.infoEl.hidden = true; else if (walk.padEl && !walk.padEl.hidden) walk.padEl.hidden = true;
      else { const ps = hud.querySelector('.ph-pause'); ps.hidden = !ps.hidden; }
      return;
    }
    const n = Number(e.key); if (n >= 1 && n <= play.slots.length) { openWin(play.slots[n - 1][0], play.slots[n - 1][1]); e.preventDefault(); return; }
    if (e.key === 'Tab') { hud.classList.toggle('no-quests'); e.preventDefault(); }
    if (e.key === 'v' || e.key === 'V') { voiceTask(play.voiceBtn); e.preventDefault(); }
    if ((e.key === 'd' || e.key === 'D') && e.shiftKey) { walk.keys.clear(); openDiscussion(); e.preventDefault(); return; }
    if (e.key === 'm' || e.key === 'M') hud.classList.toggle('no-map');
  }, true);
  document.addEventListener('pilot:reports', (e) => { if (!play.on) return; const list = e.detail || []; const ids = new Set(list.map((r) => r.id)); if (play.lastReports) list.filter((r) => !play.lastReports.has(r.id)).forEach((r) => feed('📋 ' + (r.who || 'Someone') + ': ' + r.title)); play.lastReports = ids; });
}
async function showTeamReports() {
  if (!DATA.urls.teamReports) return;
  try {
    const d = await (await pilot.get(DATA.urls.teamReports)).json();
    showInfo('Reports from your team', 'Newest first', (d.reports || []).slice(0, 20).map((r) => ({ a: (r.who || 'Someone') + ' · ' + r.ago + ' ago', b: r.title + (r.summary ? '\n' + r.summary.slice(0, 160) : ''), url: r.url, tone: r.kind === 'failed' ? 'warn' : '' })));
  } catch (e) { /* offline */ }
}
function setPlay(on) {
  play.on = on; play.el.hidden = !on; stage.classList.toggle('playing', on); $('play-mode').classList.toggle('on', on);
  if (on) {
    play.leaving = false;
    if (!document.fullscreenElement && stage.requestFullscreen) stage.requestFullscreen().catch(() => {});
    if (!walk.on) toggleWalk(true);
    if (!sound.on && soundStart()) { const sb = $('sound-toggle'); if (sb) { sb.classList.add('on'); sb.setAttribute('aria-pressed', 'true'); } }
    updateQuests(); feed('Welcome to the office. Press Esc for the menu.');
    play.lastGuests = new Set(guests.keys());
  } else {
    play.leaving = true; closeWin();
    if (document.fullscreenElement) document.exitFullscreen().catch(() => {});
    if (walk.on) toggleWalk(false);
  }
  setTimeout(() => { resize(); }, 200);
}
function openWin(title, url) {
  if (!url) return;
  play.win.hidden = false; play.win.querySelector('b').textContent = title; play.win.querySelector('.ph-open').href = url;
  const u = url + (url.includes('?') ? '&' : '?') + 'embed=1';
  if (play.frame.dataset.src !== u) { play.frame.src = u; play.frame.dataset.src = u; }
  walk.keys.clear();
}
function closeWin() { if (play.win) play.win.hidden = true; }
function feed(text) {
  const f = play.el.querySelector('.ph-feed'); const n = el('div', 'ph-note', f, esc(text));
  setTimeout(() => n.classList.add('out'), 6000); setTimeout(() => n.remove(), 6800);
  while (f.children.length > 4) f.firstChild.remove();
}
function showLiftPanelAnywhere() { if (!walk.on) toggleWalk(true); if (walk.near && /lift/i.test(walk.near.label)) showLiftPanel(); else goTo({ pos: [C().liftX, 1.5], level: walk.level, then: showLiftPanel }); }
function updateQuests() {
  const b = board || {}, list = [];
  const waiting = [...guests.values()].filter((g) => g.who.waiting && g.state !== 'leaving').length;
  if (waiting) list.push(['👥', waiting + ' client' + (waiting > 1 ? 's' : '') + ' waiting for a person', () => goTo({ pos: MARKS.bar || [0, bounds.lounge0 + 3], level: 0 })]);
  if (lastApprovals) list.push(['✅', lastApprovals + ' approval' + (lastApprovals > 1 ? 's' : '') + ' to decide', () => openWin('Approvals', DATA.urls.approvals)]);
  const unread = document.getElementById('rep-n'); if (unread && !unread.hidden) list.push(['📋', unread.textContent + ' new report(s) from the team', showTeamReports]);
  if (b.to_ship) list.push(['📦', b.to_ship + ' order(s) to ship', () => openWin('Orders', DATA.urls.orders)]);
  if (b.awaiting_payment) list.push(['💰', b.awaiting_payment + ' awaiting payment', () => openWin('Orders', DATA.urls.orders)]);
  const busy = [...people.values()].filter((q) => q.a.live && !q.a.you).length;
  list.push(['💼', busy ? busy + ' working right now' : 'Team is free: give someone a task', () => goToMenu()]);
  list.push(['📈', 'Today: ' + (b.leads || 0) + ' leads · ' + (b.sales || 0) + ' sales · ' + money(b.revenue || 0), () => openWin('Reports', DATA.urls.reports)]);
  play.quests.innerHTML = '';
  list.forEach(([ic, t, fn]) => { const q = el('button', 'ph-q', play.quests, `<i>${ic}</i><span>${esc(t)}</span>`); q.type = 'button'; q.addEventListener('click', fn); });
}
function tickPlay(dt) {
  if (!play.on) return;
  if ((play.mapT += dt) > 0.25) { play.mapT = 0; drawMap(); }
  const lvl = walk.viewOf();
  play.el.querySelector('.ph-where').textContent = (walk.stair !== null ? 'On the stairs' : lvl === 0 ? 'Ground floor' : 'Floor ' + lvl) + (walk.near ? ' · ' + walk.near.label : '');
  play.el.querySelector('.ph-clock').textContent = new Date().toLocaleTimeString([], { hour: '2-digit', minute: '2-digit' });
  play.el.querySelector('[data-k="Away"] span').textContent = DATA.away ? "I'm back" : "I'm leaving";
}
function onPlayPulse() {
  if (!play.on) return;
  updateQuests();
  const now = new Set(guests.keys());
  if (play.lastGuests) { guests.forEach((g, id) => { if (!play.lastGuests.has(id)) feed('🚶 ' + g.who.name + ' walked in' + (g.who.waiting ? ' and is waiting for a person' : '')); }); play.lastGuests.forEach((id) => { if (!now.has(id)) feed('👋 A client left after their chat'); }); }
  play.lastGuests = now;
}
/** Top-down map of the floor you are on: walls, rooms, people, guests and you. */
function mapBox() { const H = bounds.halfW; return { x0: -H - 2, x1: H + 8, z0: bounds.back - 1, z1: (walk.level === 0 ? bounds.front + 14 : bounds.front + 1) }; }
function drawMap() {
  const c = play.map, g = c.getContext('2d'), W = c.width, Hh = c.height, B = mapBox(), lvl = walk.stair !== null ? walk.stair : walk.level;
  const sx = W / (B.x1 - B.x0), sz = Hh / (B.z1 - B.z0), s = Math.min(sx, sz), ox = (W - (B.x1 - B.x0) * s) / 2, oz = (Hh - (B.z1 - B.z0) * s) / 2;
  const X = (x) => ox + (x - B.x0) * s, Z = (z) => oz + (z - B.z0) * s;
  play.mapXf = { X, Z, s, ox, oz, B };
  g.clearRect(0, 0, W, Hh); g.fillStyle = 'rgba(8,14,30,.82)'; g.fillRect(0, 0, W, Hh);
  g.fillStyle = 'rgba(120,150,210,.12)'; g.fillRect(X(-bounds.halfW), Z(bounds.back), bounds.halfW * 2 * s, ((lvl ? bounds.lounge0 : bounds.front) - bounds.back) * s);
  rooms.filter((r) => r.level === lvl).forEach((r) => { g.fillStyle = r.o.color + '33'; g.fillRect(X(r.x0), Z(r.z0), (r.x1 - r.x0) * s, (r.z1 - r.z0) * s); });
  g.strokeStyle = 'rgba(160,190,255,.55)'; g.lineWidth = 1;
  WALLS.forEach((w) => { if ((w[4] || 0) !== lvl) return; g.beginPath(); g.moveTo(X(w[0]), Z(w[1])); g.lineTo(X(w[2]), Z(w[3])); g.stroke(); });
  people.forEach((q) => { if (q.player || !q.g.visible || q.level !== lvl) return; g.fillStyle = q.a.color || '#54c8ff'; g.beginPath(); g.arc(X(q.g.position.x), Z(q.g.position.z), 3, 0, Math.PI * 2); g.fill(); });
  if (lvl === 0) guests.forEach((q) => { const p = guestPos(q); g.fillStyle = q.who.waiting ? '#ffb95e' : '#9aa7bd'; g.fillRect(X(p.x) - 1.5, Z(p.z) - 1.5, 3, 3); });
  const k = C(); g.fillStyle = '#8fe6ff'; g.font = '700 9px system-ui'; g.fillText('LIFT', X(k.liftX) - 9, Z(-1)); 
  if (walk.p) { const p = walk.p.g.position, a = walk.p.g.rotation.y; g.save(); g.translate(X(p.x), Z(p.z)); g.rotate(-a); g.fillStyle = '#ffffff'; g.beginPath(); g.moveTo(0, 6); g.lineTo(-4, -4); g.lineTo(4, -4); g.closePath(); g.fill(); g.restore(); }
  g.fillStyle = '#c8d6f5'; g.font = '700 10px system-ui'; g.fillText(lvl === 0 ? 'GROUND FLOOR' : 'FLOOR ' + lvl, 8, 14);
}
function mapClick(e) {
  if (!play.mapXf || !walk.on) return;
  const r = play.map.getBoundingClientRect(), { s, ox, oz, B } = play.mapXf;
  const px = (e.clientX - r.left) * (play.map.width / r.width), pz = (e.clientY - r.top) * (play.map.height / r.height);
  goTo({ pos: [B.x0 + (px - ox) / s, B.z0 + (pz - oz) / s], level: walk.stair !== null ? walk.stair : walk.level });
}

// ---------------------------------------------------------------- v11.7: sounds of the office, coffee breaks, clients, voice and discussions

// --- sounds: lift, doors, steps, coffee, tea, phones, calls, chatter, typing near you
const near = (x, z, level) => { if (!walk.on || !walk.p) return 0.55; const P = walk.p.g.position; if ((level || 0) !== walk.level) return 0.12; const d = Math.hypot(x - P.x, z - P.z); return Math.max(0.05, 1 - d / 16); };
function noiseBurst(dur, f0, f1, vol, type = 'bandpass', when = 0) {
  if (!sound.on || !sound.ctx) return; const c = sound.ctx, t = c.currentTime + when;
  const src = c.createBufferSource(); src.buffer = sound.noise; src.loop = true;
  const f = c.createBiquadFilter(); f.type = type; f.Q.value = 1.2; f.frequency.setValueAtTime(f0, t); f.frequency.exponentialRampToValueAtTime(Math.max(40, f1), t + dur);
  const g = c.createGain(); g.gain.setValueAtTime(0.0001, t); g.gain.exponentialRampToValueAtTime(vol, t + Math.min(0.08, dur / 3)); g.gain.exponentialRampToValueAtTime(0.0001, t + dur);
  src.connect(f); f.connect(g); g.connect(sound.master); src.start(t, Math.random()); src.stop(t + dur + 0.05);
}
const SFX = {
  ding(v = 1) { blip(1046, 0.6, 'sine', 0.11 * v); blip(784, 0.9, 'sine', 0.1 * v, 0.28); },
  door(v = 1) { noiseBurst(0.7, 2200, 500, 0.06 * v); },
  step(v = 1) { noiseBurst(0.09, 380, 120, 0.09 * v, 'lowpass'); },
  coffee(v = 1) { noiseBurst(0.6, 600, 900, 0.05 * v); for (let i = 0; i < 9; i++) blip(90 + Math.random() * 60, 0.16, 'sine', 0.05 * v, 0.6 + i * 0.22); noiseBurst(1.4, 3000, 2400, 0.035 * v, 'highpass', 2.6); },
  pour(v = 1) { noiseBurst(2.2, 500, 1800, 0.05 * v); },
  cup(v = 1) { blip(2600, 0.12, 'triangle', 0.05 * v); blip(3900, 0.09, 'sine', 0.03 * v, 0.03); },
  ring(v = 1) { for (let r = 0; r < 2; r++) for (let i = 0; i < 10; i++) { blip(440, 0.05, 'square', 0.025 * v, r * 1.2 + i * 0.05); blip(480, 0.05, 'square', 0.02 * v, r * 1.2 + i * 0.05 + 0.025); } },
  call(v = 1) { [523, 659, 784, 1046].forEach((f, i) => blip(f, 0.3, 'sine', 0.08 * v, i * 0.12)); },
  pop(v = 1) { blip(660, 0.12, 'sine', 0.07 * v); blip(990, 0.12, 'sine', 0.05 * v, 0.06); },
};
function play2(kind, v = 1) { if (sound.on && sound.ctx && SFX[kind]) SFX[kind](v); }
let liftHum = null;
function liftMotor(on) {
  if (!sound.on || !sound.ctx) return;
  if (on && !liftHum) { const c = sound.ctx, o = c.createOscillator(), g = c.createGain(); o.type = 'sawtooth'; o.frequency.value = 58; const f = c.createBiquadFilter(); f.type = 'lowpass'; f.frequency.value = 220; g.gain.value = 0.0001; g.gain.exponentialRampToValueAtTime(0.05, c.currentTime + 0.4); o.connect(f); f.connect(g); g.connect(sound.master); o.start(); liftHum = { o, g }; }
  if (!on && liftHum) { const c = sound.ctx; liftHum.g.gain.exponentialRampToValueAtTime(0.0001, c.currentTime + 0.3); liftHum.o.stop(c.currentTime + 0.35); liftHum = null; }
}
let chatter = null, stepT = 0;
function tickSounds(dt) {
  if (!sound.on || !sound.ctx) return;
  // Voices in the lounge, louder with more clients and when you are close.
  const seated = [...guests.values()].filter((g) => g.state === 'seated').length;
  if (!chatter && seated) {
    const c = sound.ctx, src = c.createBufferSource(); src.buffer = sound.noise; src.loop = true;
    const bp = c.createBiquadFilter(); bp.type = 'bandpass'; bp.frequency.value = 700; bp.Q.value = 0.9;
    const g = c.createGain(); g.gain.value = 0; const lfo = c.createOscillator(), lg = c.createGain(); lfo.frequency.value = 3.1; lg.gain.value = 0.012; lfo.connect(lg); lg.connect(g.gain);
    src.connect(bp); bp.connect(g); g.connect(sound.master); src.start(); lfo.start(); chatter = { g };
  }
  if (chatter) { const b = MARKS.bar || [0, 0]; const target = seated ? Math.min(0.05, 0.008 + seated * 0.0015) * near(b[0] + 6, b[1], 0) : 0; chatter.g.gain.value += (target - chatter.g.gain.value) * Math.min(1, dt * 2); }
  // Footsteps
  if (walk.on && walk.moving && !walk.ride) { stepT -= dt; if (stepT <= 0) { stepT = walk.keys.has('shift') ? 0.27 : 0.42; play2('step', 0.8); } }
  // Doors
  DOORS.forEach((d) => { const was = d.wasOpen || 0; if (d.open > 0.15 && was <= 0.15) play2('door', near((d.seg[0] + d.seg[2]) / 2, d.seg[1], d.level)); d.wasOpen = d.open; });
}
// Typing is louder near the person typing (walk mode).
function typingNear() {
  if (!walk.on || !walk.p) return 1;
  let best = 0; people.forEach((p) => { if (p.mode === 'sit' && stateOf(p.a) === 'busy' && p.level === walk.level) best = Math.max(best, near(p.g.position.x, p.g.position.z, p.level)); });
  return best;
}

// --- coffee and tea: a real break, then the cup goes down
function startDrink(label, kind = 'coffee', at) {
  const p = walk.p; if (!p) return;
  dropCup(true);
  walk.target = null; walk.waypoints = null;
  play2(kind === 'tea' ? 'pour' : 'coffee', at ? near(at[0], at[1], walk.level) : 1);
  walk.brewing = { t: kind === 'tea' ? 2.2 : 3.6, label, kind };
  say(p, kind === 'tea' ? 'Making a tea…' : 'Making a coffee…', 3.5);
}
function giveCup(label, kind = 'coffee') {
  const p = walk.p; dropCup(true);
  const cup = new THREE.Group(); cyl(0.05, 0.042, 0.11, M.white, 0, 0, 0, 10, cup); cyl(0.046, 0.046, 0.01, kind === 'tea' ? M.tea : M.cookie, 0, 0.05, 0, 10, cup);
  cup.position.set(0, -0.3, 0.06); p.armR.fore.add(cup);
  walk.cup = cup; walk.drink = { left: 25, sip: 3, label: label || (kind === 'tea' ? 'Tea' : 'Coffee'), kind };
  play2('cup');
  if (play.on) feed('☕ ' + walk.drink.label + ' in hand. Walk around; it is done in 25 seconds, or press E to finish.'); else pilot.toast('☕ ' + walk.drink.label + '. Enjoy!');
}
function dropCup(quiet) {
  if (walk.cup && walk.cup.parent) walk.cup.parent.remove(walk.cup);
  if (walk.cup && !quiet) { play2('cup'); if (walk.p) say(walk.p, 'That was good.', 2.5); }
  walk.cup = null; walk.drink = null;
}
function tickDrink(dt) {
  if (walk.brewing) { walk.brewing.t -= dt; if (walk.brewing.t <= 0) { const b = walk.brewing; walk.brewing = null; giveCup(b.label, b.kind); } return; }
  const d = walk.drink, p = walk.p; if (!d || !p) return;
  d.left -= dt; d.sip -= dt;
  if (d.sip < 0) { d.sipping = 1.1; d.sip = 4 + Math.random() * 2; }
  if (d.sipping > 0) { d.sipping -= dt; p.armR.upper.rotation.x = -1.1; p.armR.fore.rotation.x = -1.9; p.head.rotation.x = -0.15; }
  else if (!walk.moving) { p.armR.upper.rotation.x = -0.3; p.armR.fore.rotation.x = -1.35; p.head.rotation.x = 0; }
  if (d.left <= 0) dropCup();
}

// --- a work window inside the office (also outside play mode)
function workWin() {
  if (play.win2) return play.win2;
  const w = el('div', 'ph-win solo', stage, '<div class="ph-win-h"><b></b><a class="ph-open" target="_top">Open full page ↗</a><button type="button" class="ph-x" aria-label="Close">×</button></div><iframe title="Work window"></iframe>');
  w.hidden = true; w.querySelector('.ph-x').addEventListener('click', () => { w.hidden = true; });
  play.win2 = w; return w;
}

// --- clients: talk to them in the office, reply, hand them to the team, or close the chat and see them out
function buildClientPanel() {
  const c = walk.clientEl = el('div', 'talk-panel client-panel', stage, `
    <div class="talk-h"><span class="talk-orb"></span><div class="talk-who"><b></b><small></small></div><button type="button" class="talk-x" aria-label="Close">×</button></div>
    <div class="talk-log" aria-live="polite"></div>
    <div class="talk-quick"><button type="button" data-a="ai">Give to the AI team</button><button type="button" data-a="open">Open in Chats</button><button type="button" data-a="close" class="danger">Close chat · see them out</button></div>
    <form class="talk-form"><button type="button" class="btn icon mic" title="Speak" aria-label="Speak">🎤</button><input type="text" maxlength="2000" placeholder="Reply to the client on WhatsApp…" aria-label="Reply"><button class="btn primary">Send</button></form>`);
  c.hidden = true;
  c.querySelector('.talk-x').addEventListener('click', closeClient);
  c.querySelector('form').addEventListener('submit', (e) => { e.preventDefault(); const i = c.querySelector('input'); const v = i.value.trim(); if (v) { i.value = ''; clientSend(v); } });
  c.querySelector('.mic').addEventListener('click', (e) => listen(e.currentTarget, c.querySelector('input'), (t) => clientSend(t)));
  c.querySelector('.talk-quick').addEventListener('click', async (e) => {
    const b = e.target.closest('button[data-a]'); const g = walk.client; if (!b || !g) return;
    if (b.dataset.a === 'open') { openWindow('Chats', DATA.urls.inbox + '?c=' + g.who.chat); return; }
    if (b.dataset.a === 'ai') { const r = await pilot.post(DATA.urls.inbox.replace(/\/inbox$/, '') + '/inbox/' + g.who.chat + '/mode', { mode: 'ai' }); clientLine('Office', r.ok ? 'The AI team is looking after ' + firstName(g.who.name) + ' again.' : 'Could not hand over.', 'dim'); g.who.waiting = false; g.tag.classList.remove('waiting'); return; }
    if (b.dataset.a === 'close') {
      const r = await pilot.post(DATA.urls.chatAction.replace('__ID__', g.who.chat), { action: 'close' }); const d = await r.json().catch(() => ({}));
      if (!r.ok) { clientLine('Office', d.message || 'Could not close the chat.', 'err'); return; }
      g.sayText = 'Thank you! Bye.'; g.sayUntil = clock.elapsedTime + 4;
      closeClient(); walkOut(g); play2('pop');
      if (play.on) feed('👋 ' + g.who.name + ' is leaving. Chat closed.'); else pilot.toast('Chat with ' + g.who.name + ' closed.');
    }
  });
}
function clientLine(who, text, cls) { const log = walk.clientEl.querySelector('.talk-log'); el('div', 'talk-line ' + (cls || ''), log, `<b>${esc(who)}</b><span>${esc(text)}</span>`); log.scrollTop = log.scrollHeight; }
async function openClient(g) {
  closeTalk(); walk.infoEl && (walk.infoEl.hidden = true);
  walk.client = g; const c = walk.clientEl; c.hidden = false;
  c.querySelector('.talk-orb').textContent = (g.who.name || '?').replace('+', '')[0]; c.querySelector('.talk-orb').style.setProperty('--c', g.who.waiting ? '#ffb95e' : '#9fb8d6');
  c.querySelector('.talk-who b').textContent = g.who.name;
  c.querySelector('.talk-who small').textContent = (g.who.waiting ? 'Waiting for a person' : g.who.with ? 'With ' + g.who.with : 'With the AI team') + (g.who.since ? ' · ' + g.who.since : '');
  const log = c.querySelector('.talk-log'); log.innerHTML = '<div class="talk-line dim"><span>Loading the chat…</span></div>';
  g.sayText = g.who.waiting ? 'Hello! Can you help me?' : 'Hello!'; g.sayUntil = clock.elapsedTime + 4;
  try {
    const d = await (await pilot.get(DATA.urls.chat.replace('__ID__', g.who.chat) + '?read=0')).json();
    log.innerHTML = '';
    (d.messages || []).slice(-10).forEach((m) => clientLine(m.dir === 'in' ? g.who.name : (m.who || 'Team'), m.body || m.label || '[file]', m.dir === 'in' ? 'them' : 'me'));
    if (!(d.messages || []).length) clientLine('Office', 'No messages yet.', 'dim');
  } catch (e) { log.innerHTML = ''; clientLine('Office', 'Could not load the chat.', 'err'); }
}
async function clientSend(text) {
  const g = walk.client; if (!g) return;
  clientLine('You', text, 'me');
  const r = await pilot.post(DATA.urls.send.replace('__ID__', g.who.chat), { text }); const d = await r.json().catch(() => ({}));
  if (!r.ok) { clientLine('Office', d.message || d.error || 'Could not send.', 'err'); return; }
  play2('pop'); g.sayText = '👍'; g.sayUntil = clock.elapsedTime + 3;
  clientLine('Office', 'Sent on WhatsApp. You are now handling this chat.', 'dim');
}
function closeClient() { walk.client = null; if (walk.clientEl) walk.clientEl.hidden = true; if (document.activeElement && walk.clientEl && walk.clientEl.contains(document.activeElement)) document.activeElement.blur(); }
function openWindow(title, url) {
  if (play.on && play.win) { openWin(title, url); return; }
  const w = workWin(); w.hidden = false; w.querySelector('b').textContent = title; w.querySelector('.ph-open').href = url;
  const f = w.querySelector('iframe'), u = url + (url.includes('?') ? '&' : '?') + 'embed=1'; if (f.dataset.src !== u) { f.src = u; f.dataset.src = u; }
  walk.keys.clear();
}

// --- voice: speak to people, hear them answer
const Rec = /Electron/.test(navigator.userAgent) ? null : (window.SpeechRecognition || window.webkitSpeechRecognition); // the desktop app records and uses the AI key instead
let nativeSpeech = !!Rec;
let listening = null;
function listen(btn, input, done) {
  if (listening) { listening.stop(); return; }
  if (nativeSpeech) {
    const r = new Rec(); r.lang = (navigator.language || 'en-IN'); r.interimResults = true; r.continuous = false;
    let finalText = '';
    r.onresult = (e) => { let t = ''; for (const res of e.results) { t += res[0].transcript; if (res.isFinal) finalText = t; } if (input) input.value = t; };
    r.onerror = (e) => { if (e.error === 'network' || e.error === 'service-not-allowed' || e.error === 'language-not-supported') { nativeSpeech = false; finalText = ''; if (input) input.value = ''; pilot.toast('Switching to recorded voice. Tap the microphone again.'); return; } pilot.toast(e.error === 'not-allowed' ? 'Allow the microphone for Pilot to speak to your team.' : 'Could not hear you (' + e.error + ').', true); };
    r.onend = () => { btn.classList.remove('on'); listening = null; const t = (finalText || (input && input.value) || '').trim(); if (t) { if (input) input.value = ''; done(t); } };
    btn.classList.add('on'); play2('pop'); listening = r; r.start(); return;
  }
  if (!navigator.mediaDevices || !window.MediaRecorder) { pilot.toast('This browser cannot record your voice.', true); return; }
  navigator.mediaDevices.getUserMedia({ audio: true }).then((stream) => {
    const rec = new MediaRecorder(stream), parts = [];
    rec.ondataavailable = (e) => parts.push(e.data);
    rec.onstop = async () => {
      stream.getTracks().forEach((t) => t.stop()); btn.classList.remove('on'); listening = null;
      const fd = new FormData(); fd.append('audio', new Blob(parts, { type: rec.mimeType || 'audio/webm' }), 'voice.webm');
      const res = await fetch(DATA.urls.transcribe, { method: 'POST', body: fd, headers: { 'X-CSRF-TOKEN': document.querySelector('meta[name=csrf-token]').content, Accept: 'application/json' } });
      const d = await res.json().catch(() => ({}));
      if (!res.ok || !d.text) { pilot.toast(d.error || 'Could not turn your voice into text.', true); return; }
      done(d.text);
    };
    btn.classList.add('on'); play2('pop'); rec.start(); listening = rec;
    setTimeout(() => { if (listening === rec && rec.state === 'recording') rec.stop(); }, 30000);
  }).catch(() => pilot.toast('Allow the microphone for Pilot to speak to your team.', true));
}
const voiceOn = () => { try { return localStorage.getItem('pilot-voice') !== '0'; } catch (e) { return true; } };
function speak(text, who) {
  if (!voiceOn() || !window.speechSynthesis || !text) return;
  const u = new SpeechSynthesisUtterance(String(text).replace(/[*_#`]/g, '').slice(0, 400));
  const voices = speechSynthesis.getVoices().filter((v) => /^en|^hi/i.test(v.lang));
  if (voices.length && who) { const fem = lookOf(Number.isInteger(who.a && who.a.look) ? who.a.look : 0).fem; const pool = voices.filter((v) => (/female|woman|samantha|victoria|karen|moira|tessa|veena|zira|heera|lekha/i.test(v.name)) === !!fem); const list = pool.length ? pool : voices; u.voice = list[((who.a && who.a.id) || 0) % list.length]; }
  u.rate = 1.03; u.pitch = 1;
  speechSynthesis.cancel(); speechSynthesis.speak(u);
}

// --- voice tasks: say it, the right person gets it
async function voiceTask(btn) {
  listen(btn, null, async (text) => {
    feed('🎤 You: ' + text);
    const res = await pilot.post(document.body.dataset.command, { text }); const d = await res.json().catch(() => ({}));
    if (!res.ok) { feed('⚠️ ' + (d.error || d.message || 'Could not give the task.')); return; }
    feed('✅ ' + d.text); speak(d.text); play2('pop');
    if (d.presence && window.pilot.presence) window.pilot.presence(d.presence);
  });
}

// --- discussions: a round table with several employees
function buildDiscussion() {
  const dEl = walk.discEl = el('div', 'talk-panel disc-panel', stage, `
    <div class="talk-h"><span class="talk-orb">💬</span><div class="talk-who"><b>Discussion</b><small>Talk with several people at once</small></div><button type="button" class="talk-x" aria-label="Close">×</button></div>
    <div class="disc-setup"><input type="text" class="disc-topic" maxlength="200" placeholder="Topic, e.g. Plan for Kharif season"><div class="disc-people"></div><button type="button" class="btn primary disc-start">Start in the meeting room</button></div>
    <div class="talk-log" aria-live="polite" hidden></div>
    <form class="talk-form" hidden><button type="button" class="btn icon mic" title="Speak" aria-label="Speak">🎤</button><input type="text" maxlength="2000" placeholder="Say something to everyone…"><button class="btn primary">Send</button></form>
    <div class="talk-quick disc-end" hidden><button type="button" data-a="wrap">Wrap up · minutes & tasks</button><button type="button" data-a="end">End without minutes</button></div>`);
  dEl.hidden = true;
  const ppl = dEl.querySelector('.disc-people');
  people.forEach((q) => { if (q.a.you) return; const l = el('label', 'chip disc-p', ppl, `<input type="checkbox" value="${q.a.id}"> ${esc(q.a.name)}`); l.title = q.a.title || ''; });
  dEl.querySelector('.talk-x').addEventListener('click', () => endDiscussion(false));
  dEl.querySelector('.disc-start').addEventListener('click', startDiscussion);
  dEl.querySelector('form').addEventListener('submit', (e) => { e.preventDefault(); const i = dEl.querySelector('form input'); const v = i.value.trim(); if (v) { i.value = ''; discussSend(v); } });
  dEl.querySelector('.mic').addEventListener('click', (e) => listen(e.currentTarget, dEl.querySelector('form input'), (t) => discussSend(t)));
  dEl.querySelector('.disc-end').addEventListener('click', (e) => { const b = e.target.closest('button[data-a]'); if (b) endDiscussion(b.dataset.a === 'wrap'); });
}
function openDiscussion() { closeTalk(); closeClient(); const d = walk.discEl; d.hidden = false; if (!walk.disc) { d.querySelector('.disc-setup').hidden = false; d.querySelector('.talk-log').hidden = true; d.querySelector('form').hidden = true; d.querySelector('.disc-end').hidden = true; } }
async function startDiscussion() {
  const d = walk.discEl, ids = [...d.querySelectorAll('.disc-people input:checked')].map((i) => Number(i.value));
  if (!ids.length) { pilot.toast('Choose who joins the discussion.', true); return; }
  const topic = d.querySelector('.disc-topic').value.trim() || 'Team discussion';
  walk.disc = { ids, topic, transcript: [] };
  d.querySelector('.disc-setup').hidden = true; d.querySelector('.talk-log').hidden = false; d.querySelector('form').hidden = false; d.querySelector('.disc-end').hidden = false;
  d.querySelector('.talk-who b').textContent = topic; d.querySelector('.talk-who small').textContent = ids.map((id) => people.get(id) && people.get(id).a.name).filter(Boolean).join(', ');
  discLine('Office', 'Everyone is coming to the meeting room.', 'dim');
  play2('call');
  if (DATA.urls.call) await pilot.post(DATA.urls.call, { type: 'meeting', ids, topic, minutes: 30 });
  if (walk.on && MARKS.meeting) goTo({ pos: MARKS.meeting, level: MARKS.meeting.level || 0 });
}
function discLine(who, text, cls, link) { const log = walk.discEl.querySelector('.talk-log'); const n = el('div', 'talk-line ' + (cls || ''), log, `<b>${esc(who)}</b><span>${esc(text)}</span>`); if (link) { const a = el('a', 'talk-link', n, esc(link.text)); a.href = link.url; a.target = '_blank'; } log.scrollTop = log.scrollHeight; }
async function discussSend(text) {
  const D = walk.disc; if (!D) return;
  const me = (walk.p && walk.p.a && walk.p.a.name) || 'Director';
  discLine('You', text, 'me'); D.transcript.push({ who: me, text });
  const res = await pilot.post(DATA.urls.discuss, { ids: D.ids, topic: D.topic, text, transcript: D.transcript.slice(-30, -1) }); const d = await res.json().catch(() => ({}));
  if (!res.ok) { discLine('Office', d.message || 'No answer right now.', 'err'); return; }
  for (const r of d.replies || []) {
    await new Promise((ok) => setTimeout(ok, 700));
    const q = people.get(r.agent_id);
    discLine(r.name, r.reply, 'them', r.task ? { text: 'Task: ' + r.task.title + ' →', url: r.task.url } : null);
    D.transcript.push({ who: r.name, text: r.reply });
    if (q) say(q, r.reply, 8);
    speak(r.reply, q);
    await new Promise((ok) => setTimeout(ok, Math.min(6000, 900 + r.reply.length * 45)));
  }
  if ((d.people || []).length) discLine('Office', d.people.join(', ') + ' will read this later (people, not AI).', 'dim');
}
async function endDiscussion(wrap) {
  const D = walk.disc, d = walk.discEl;
  if (!D) { d.hidden = true; return; }
  if (wrap) {
    discLine('Office', 'Writing the minutes…', 'dim');
    const res = await pilot.post(DATA.urls.discuss, { ids: D.ids, topic: D.topic, transcript: D.transcript.slice(-60), wrap: true }); const out = await res.json().catch(() => ({}));
    if (res.ok) {
      discLine('Minutes', out.summary || '', 'them', out.doc ? { text: 'Saved in the Data room →', url: out.doc } : null);
      (out.tasks || []).forEach((t) => discLine('Task', t.who + ': ' + t.title, 'dim', { text: 'Open →', url: t.url }));
      speak('Meeting closed. ' + ((out.tasks || []).length ? (out.tasks.length + ' tasks were given.') : ''));
    }
  }
  walk.disc = null;
  const t = document.querySelector('meta[name=csrf-token]').content;
  fetch(DATA.urls.call.replace(/\/call$/, '/call/end'), { method: 'POST', headers: { 'X-CSRF-TOKEN': t, Accept: 'application/json' } }).catch(() => {});
  d.querySelector('.disc-end').hidden = true; d.querySelector('form').hidden = true;
  if (!wrap) d.hidden = true;
}

// Start last, once everything above is defined.
try {
  init();
} catch (err) {
  console.warn('[Pilot] 3D office failed to start', err);
  canvas.hidden = true;
  $('stage-fallback').hidden = false;
}
