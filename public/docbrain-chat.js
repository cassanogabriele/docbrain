'use strict';

/* =====================================================================
 * DocBrain — assistant de tchat conversationnel multi-tours.
 *
 * - Barre latérale gauche persistante (style Gemini / ChatGPT) :
 *   « + Nouveau tchat », liste des conversations en base, surbrillance
 *   de la conversation active, suppression au survol (avec confirmation),
 *   bouton burger d'ouverture/fermeture + drawer mobile.
 * - Persistance PostgreSQL côté serveur (/api/chats) : conversations +
 *   messages + sources. Multi-tours assuré côté serveur.
 * - localStorage : UNIQUEMENT `current_session_id`.
 * - Rendu IDE (highlight.js + numéros de ligne + bouton Copier) pour TOUS
 *   les blocs de code, dans les messages assistant ET utilisateur.
 * - Sources pgvector (top_k=3) affichées sous la réponse.
 * ===================================================================== */

const CHAT_INPUT   = document.getElementById('chat-input');
const SEND_BTN     = document.getElementById('send-btn');
const CHAT_THREAD  = document.getElementById('chat-thread');
const WELCOME      = document.getElementById('welcome');
const MODE_SELECT  = document.getElementById('mode-select');
const LOADING      = document.getElementById('loading');
const LOADING_TIME = document.getElementById('loading-time');
const LOADING_LABEL= document.getElementById('loading-label');
const ERROR_AREA   = document.getElementById('error-area');
const NEW_CHAT_BTN = document.getElementById('new-chat-btn');

/* ------------------------- Barre latérale ------------------------- */
const SIDEBAR          = document.getElementById('sidebar');
const SIDEBAR_TOGGLE   = document.getElementById('sidebar-toggle');
const SIDEBAR_CLOSE    = document.getElementById('sidebar-close');
const SIDEBAR_BACKDROP = document.getElementById('sidebar-backdrop');
const SIDEBAR_LIST     = document.getElementById('sidebar-list');
const SIDEBAR_EMPTY    = document.getElementById('sidebar-empty');
const BODY             = document.body;
const LOGOUT_BTN       = document.getElementById('logout-btn');
const USER_NAME        = document.getElementById('user-name');

const CURRENT_SESSION_KEY = 'current_session_id';
const GUEST_TOKEN_KEY = 'guest_token';
const LEGACY_KEYS = ['docbrain-conversations', 'docbrain-chat-current', 'docbrain-search-history'];

/* Nombre max de messages de l'échange courant transmis dans `history`. */
const MAX_HISTORY_SENT = 10;

/* Conversation courante (mémoire seulement) : [{role, content, sources?}] */
let conversation = [];
let currentSessionId = null;   // id numérique (string) en base, ou null
let sending = false;
let isAuthenticated = false;      // utilisateur connecté ? (historique persistant)

/* ------------------------------------------------------------------ */
/* localStorage : UNIQUEMENT current_session_id                        */
/* ------------------------------------------------------------------ */
function readCurrentSessionId() {
  try { return localStorage.getItem(CURRENT_SESSION_KEY); } catch (_) { return null; }
}
function setCurrentSessionId(id) {
  currentSessionId = id == null ? null : String(id);
  try {
    if (currentSessionId == null) localStorage.removeItem(CURRENT_SESSION_KEY);
    else localStorage.setItem(CURRENT_SESSION_KEY, currentSessionId);
  } catch (_) {}
  // nettoyage des anciennes clés localStorage (conversations non persistées ici)
  for (const k of LEGACY_KEYS) { try { localStorage.removeItem(k); } catch (_) {} }
  try { sessionStorage.removeItem(CURRENT_SESSION_KEY); } catch (_) {}
}
function clearCurrentSessionId() { setCurrentSessionId(null); }

/* ------------------------------------------------------------------ */
/* Mode invité : guest_token UUID (localStorage + header X-Guest-Token */
/* + cookie HttpOnly posée par le serveur).                            */
/* ------------------------------------------------------------------ */
function uuidv4() {
  if (window.crypto && typeof window.crypto.randomUUID === 'function') return window.crypto.randomUUID();
  return 'xxxxxxxx-xxxx-4xxx-yxxx-xxxxxxxxxxxx'.replace(/[xy]/g, (c) => {
    const r = (window.crypto ? window.crypto.getRandomValues(new Uint8Array(1))[0] : Math.floor(Math.random() * 256)) & 15;
    const v = c === 'x' ? r : (r & 0x3) | 0x8;
    return v.toString(16);
  });
}
function getGuestToken() {
  let t = null;
  try { t = localStorage.getItem(GUEST_TOKEN_KEY); } catch (_) {}
  if (!t) {
    t = uuidv4();
    try { localStorage.setItem(GUEST_TOKEN_KEY, t); } catch (_) {}
  }
  return t;
}
function guestHeaders(extra = {}) {
  return Object.assign({ 'Accept': 'application/json', 'X-Guest-Token': getGuestToken() }, extra);
}

/* ------------------------------------------------------------------ */
/* API historique                                                      */
/* ------------------------------------------------------------------ */
async function apiListChats(archived = false) {
  const res = await fetch('/api/chats?archived=' + (archived ? '1' : '0'), { headers: guestHeaders() });
  const payload = await res.json().catch(() => null);
  if (!res.ok || !payload || payload.success === false) throw new Error('list chats failed');
  return Array.isArray(payload.chats) ? payload.chats
    : (Array.isArray(payload.conversations) ? payload.conversations : []);
}
async function apiGetChat(id) {
  const res = await fetch('/api/chats/' + encodeURIComponent(id), { headers: guestHeaders() });
  if (res.status === 404) return null;
  const payload = await res.json().catch(() => null);
  if (!res.ok || !payload || payload.success === false) throw new Error('get chat failed');
  return payload;
}
async function apiPatchChat(id, body) {
  const res = await fetch('/api/chats/' + encodeURIComponent(id), {
    method: 'PATCH',
    headers: guestHeaders({ 'Content-Type': 'application/json' }),
    body: JSON.stringify(body || {}),
  });
  const payload = await res.json().catch(() => null);
  return { ok: res.ok, payload };
}

async function apiDeleteChat(id) {
  const res = await fetch('/api/chats/' + encodeURIComponent(id), { method: 'DELETE', headers: guestHeaders() });
  return res.ok;
}

/* ------------------------------------------------------------------ */
/* Scroll automatique vers le bas                                      */
/* ------------------------------------------------------------------ */
function scrollToBottom() {
  if (!CHAT_THREAD) return;
  const go = () => { CHAT_THREAD.scrollTop = CHAT_THREAD.scrollHeight; };
  requestAnimationFrame(() => { go(); requestAnimationFrame(go); });
  setTimeout(go, 60);
  setTimeout(go, 200);
}
function isNearBottom() {
  if (!CHAT_THREAD) return true;
  return CHAT_THREAD.scrollHeight - CHAT_THREAD.scrollTop - CHAT_THREAD.clientHeight < 160;
}
function maybeScroll(force) { if (force || isNearBottom()) scrollToBottom(); }

/* ------------------------------------------------------------------ */
/* État vide / fil                                                     */
/* ------------------------------------------------------------------ */
function setWelcomeVisible(visible) {
  if (WELCOME) WELCOME.hidden = !visible;
  if (CHAT_THREAD) CHAT_THREAD.classList.toggle('is-empty', visible);
}

/* ------------------------------------------------------------------ */
/* Rendu Markdown + IDE (coloration, numéros de ligne, Copier)         */
/* ------------------------------------------------------------------ */
function escapeHtml(text) {
  return String(text ?? '').replace(/[&<>"']/g, (c) => ({
    '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;'
  })[c]);
}

function renderMarkdown(text) {
  const src = stripTextFences(text);
  // marked.parse génère du HTML : il est OBLIGATOIREMENT nettoyé par DOMPurify
  // avant injection (anti-XSS). Si l'un des deux libs manque, on utilise le
  // rendu de secours qui échappe tout le contenu.
  if (typeof window.marked?.parse === 'function' && typeof window.DOMPurify?.sanitize === 'function') {
    try {
      const raw = window.marked.parse(src, { gfm: true, breaks: false });
      return window.DOMPurify.sanitize(raw, { USE_PROFILES: { html: true } });
    } catch (_) { /* fallback sûr ci-dessous */ }
  }
  return renderMarkdownFallback(src);
}

function stripTextFences(text) {
  return String(text || '').replace(/```(?:markdown|md|text)[^\n]*\n([\s\S]*?)\n?```/gi, (_m, body) => body);
}

function renderMarkdownFallback(src) {
  const parts = [];
  let textLines = [];
  let inCode = false, codeLang = '', codeLines = [];

  const flushText = () => {
    const txt = textLines.join('\n').trim();
    if (txt) parts.push(txt.split(/\n{2,}/).map((p) => `<p>${escapeHtml(p.trim())}</p>`).join(''));
    textLines = [];
  };
  const flushCode = () => {
    if (codeLines.length) {
      parts.push('<pre><code' + (codeLang ? ` class="language-${escapeHtml(codeLang)}"` : '') + '>' +
        escapeHtml(codeLines.join('\n')) + '</code></pre>');
      codeLines = [];
    }
  };

  for (const line of src.split(/\r?\n/)) {
    const fence = line.match(/^```([\w+#./:-]*)\s*$/);
    if (inCode ? /^```\s*$/.test(line) : fence) {
      if (inCode) { flushCode(); inCode = false; codeLang = ''; }
      else { flushText(); inCode = true; codeLang = fence[1] || ''; }
      continue;
    }
    if (inCode) codeLines.push(line); else textLines.push(line);
  }
  if (inCode) flushCode(); else flushText();
  return parts.join('');
}

function detectLanguage(codeEl) {
  const cls = String(codeEl?.className || '');
  const m = cls.match(/language-([\w+#./:-]+)/);
  if (m && m[1] !== 'hljs') return m[1];
  const tokens = cls.split(/\s+/).filter((t) => t && t !== 'hljs');
  return tokens[0] || 'code';
}

function copyToClipboard(text) {
  if (navigator.clipboard && typeof navigator.clipboard.writeText === 'function') {
    return navigator.clipboard.writeText(text).then(() => true).catch(() => false);
  }
  return new Promise((resolve) => {
    const area = document.createElement('textarea');
    area.value = text;
    area.setAttribute('readonly', '');
    area.style.position = 'fixed';
    area.style.opacity = '0';
    document.body.appendChild(area);
    area.select();
    const ok = document.execCommand('copy');
    document.body.removeChild(area);
    resolve(ok);
  });
}

const LANG_LABELS = {
  js: 'JavaScript', javascript: 'JavaScript', jsx: 'JavaScript', mjs: 'JavaScript', cjs: 'JavaScript',
  ts: 'TypeScript', typescript: 'TypeScript', tsx: 'TypeScript',
  sh: 'BASH', shell: 'BASH', bash: 'BASH', zsh: 'BASH', shellscript: 'BASH',
  php: 'PHP', sql: 'SQL', json: 'JSON', jsonc: 'JSON',
  yaml: 'YAML', yml: 'YAML',
  html: 'HTML', xml: 'XML', svg: 'SVG',
  css: 'CSS', scss: 'SCSS', sass: 'Sass', less: 'Less',
  py: 'Python', python: 'Python',
  md: 'Markdown', markdown: 'Markdown',
  c: 'C', 'c++': 'C++', cpp: 'C++', 'c#': 'C#', csharp: 'C#',
  java: 'Java', kotlin: 'Kotlin', swift: 'Swift', go: 'Go', rust: 'Rust', ruby: 'Ruby',
  txt: 'Text', text: 'Text', plain: 'Text'
};
function displayLang(lang) {
  const raw = String(lang || '').trim();
  return LANG_LABELS[raw.toLowerCase()] || (raw || 'CODE');
}

function looksLikeCodeWhole(text) {
  const t = String(text || '').trim();
  if (t === '' || t.includes('```')) return false;
  const lines = t.split(/\r?\n/);
  if (/^(débugge|debugge|corrige|analyse|explique|adapte|pourquoi|comment|what|why|please|stp|peux-tu|peux tu|aide)/i.test(t)) return false;
  let codeSignals = 0;
  for (const line of lines) {
    if (/[;{}]\s*$/.test(line) || /^\s{2,}\S/.test(line)) codeSignals++;
    if (/(=>|->|::|<\?php|\bfunction\b|\bclass\b|\bdef\b|\bnamespace\b|\buse\s|\bimport\b|\bSELECT\b|\bFROM\b|\bWHERE\b|\bINSERT\b|\bUPDATE\b|\bDELETE\b)/i.test(line)) codeSignals++;
  }
  if (/^#{1,6}\s|^[-*>]\s/m.test(t)) return false;
  return codeSignals >= 1 && codeSignals >= Math.ceil(lines.length / 2);
}

function renderUserMarkdown(content) {
  const text = String(content || '');
  if (!text.includes('```') && looksLikeCodeWhole(text)) {
    return renderMarkdown('```\n' + text + '\n```');
  }
  return renderMarkdown(text);
}

function renderAnswer(container, html) {
  // 1) injecter le HTML ; ne jamais laisser l'écran vide
  try { container.innerHTML = html; }
  catch (e) { console.error('[DocBrain] injection HTML échouée', e); return; }

  // 2) rendu IDE/code (coloration + numéros + Copier). Si ça échoue, le HTML brut reste.
  try {
    container.querySelectorAll('pre').forEach((pre) => {
      // Idempotence : ne jamais ré-envelopper un bloc déjà traité (pas de
      // double bouton « Copier le code » si le même conteneur est re-rendu).
      if (pre.closest('.docb-code-block') || pre.dataset.docbEnhanced === '1') return;
      pre.dataset.docbEnhanced = '1';
      pre.classList.add('docb-code');

      let codeEl = pre.querySelector('code');
      if (!codeEl) {
        codeEl = document.createElement('code');
        codeEl.textContent = pre.textContent;
        pre.textContent = '';
        pre.appendChild(codeEl);
      }

      const lang = detectLanguage(codeEl);
      const rawCode = (codeEl.textContent || '').replace(/\s+$/, '');
      codeEl.textContent = rawCode;

      codeEl.classList.add('hljs');
      if (lang && lang !== 'code' && !codeEl.classList.contains('language-' + lang)) {
        codeEl.classList.add('language-' + lang);
      }

      if (typeof window.hljs?.highlightElement === 'function') {
        try { window.hljs.highlightElement(codeEl); } catch (_) {}
      }

      const lineCount = rawCode === '' ? 1 : rawCode.split('\n').length;

      const block = document.createElement('div');
      block.className = 'docb-code-block';

      const banner = document.createElement('div');
      banner.className = 'docb-code-banner';

      const langLabel = document.createElement('span');
      langLabel.className = 'docb-code-lang';
      langLabel.textContent = displayLang(lang);

      const bannerRight = document.createElement('div');
      bannerRight.className = 'docb-code-banner-right';

      const linesLabel = document.createElement('span');
      linesLabel.className = 'docb-code-lines';
      linesLabel.textContent = lineCount === 1 ? '1 ligne' : lineCount + ' lignes';

      const copyBtn = document.createElement('button');
      copyBtn.type = 'button';
      copyBtn.className = 'docb-copy';
      copyBtn.textContent = 'Copier le code';
      copyBtn.setAttribute('aria-label', 'Copier ce bloc de code');
      copyBtn.addEventListener('click', async () => {
        const ok = await copyToClipboard(codeEl.textContent ?? '');
        copyBtn.classList.toggle('is-copied', ok);
        copyBtn.classList.toggle('is-error', !ok);
        copyBtn.textContent = ok ? 'Copié !' : 'Échec de copie';
        setTimeout(() => { copyBtn.classList.remove('is-copied', 'is-error'); copyBtn.textContent = 'Copier le code'; }, 1800);
      });

      bannerRight.append(linesLabel, copyBtn);
      banner.append(langLabel, bannerRight);

      const body = document.createElement('div');
      body.className = 'docb-code-body';

      const gutter = document.createElement('div');
      gutter.className = 'docb-line-numbers';
      gutter.setAttribute('aria-hidden', 'true');
      for (let i = 1; i <= lineCount; i++) { const num = document.createElement('span'); num.textContent = String(i); gutter.appendChild(num); }

      pre.replaceWith(block);
      block.append(banner, body);
      body.append(gutter, pre);
    });
  } catch (e) {
    console.error('[DocBrain] rendu IDE/code échoué', e);   // le HTML brut reste affiché
  }

  if (typeof window.tailwind?.refresh === 'function') { try { window.tailwind.refresh(); } catch (_) {} }
}

/* ------------------------------------------------------------------ */
/* Sources pgvector                                                    */
/* ------------------------------------------------------------------ */
function safeJson(text) { try { const v = JSON.parse(text); return v && typeof v === 'object' ? v : null; } catch { return null; } }
function isHttpUrl(v) { return typeof v === 'string' && /^https?:\/\//i.test(v.trim()); }
function extractSourceUrl(s) {
  if (!s || typeof s !== 'object') return null;
  const direct = s.url ?? s.source_url ?? s.link;
  if (isHttpUrl(direct)) return direct.trim();
  const meta = s.metadata;
  if (meta) {
    const m = typeof meta === 'string' ? safeJson(meta) : meta;
    if (m && typeof m === 'object') {
      const v = m.source_url ?? m.url ?? m.link;
      if (isHttpUrl(v)) return v.trim();
    }
  }
  return null;
}
function extractSourceTitle(s) {
  if (!s || typeof s !== 'object') return null;
  const direct = s.title ?? s.name ?? s.page_title ?? s.label;
  if (typeof direct === 'string' && direct.trim() !== '') return direct.trim();
  const meta = s.metadata;
  if (meta) {
    const m = typeof meta === 'string' ? safeJson(meta) : meta;
    if (m && typeof m === 'object') {
      const v = m.title ?? m.name ?? m.page_title;
      if (typeof v === 'string' && v.trim() !== '') return v.trim();
    }
  }
  return null;
}
function normalizeSources(sources) {
  if (!Array.isArray(sources)) return [];
  const num = (v) => (Number.isFinite(Number(v)) ? Number(v) : null);
  return sources.map((s) => {
    if (typeof s === 'string') return { content: s, title: null };
    if (s && typeof s === 'object') {
      return {
        content: s.content ?? s.text ?? JSON.stringify(s),
        excerpt: (typeof s.excerpt === 'string' && s.excerpt.trim() !== '') ? s.excerpt : null,
        distance: num(s.distance),
        similarity: num(s.similarity ?? s.score),
        score: num(s.score),
        chunks: num(s.chunks ?? s.chunk_count),
        source: s.source ?? null,
        url: extractSourceUrl(s),
        title: extractSourceTitle(s),
        category: (typeof s.category === 'string' && s.category.trim() !== '') ? s.category.trim() : null
      };
    }
    return { content: String(s), title: null };
  });
}
function extractHost(url) { try { return new URL(String(url)).host; } catch (_) { return ''; } }
function computeScore(src) {
  const clampPct = (v) => Math.max(0, Math.min(100, Math.round(v * 100)));
  const sim = Number(src?.similarity);
  if (src?.similarity !== null && src?.similarity !== undefined && Number.isFinite(sim)) return clampPct(sim);
  const score = Number(src?.score);
  if (src?.score !== null && src?.score !== undefined && Number.isFinite(score)) return clampPct(score);
  const d = Number(src?.distance);
  if (src?.distance !== null && src?.distance !== undefined && Number.isFinite(d)) return clampPct(1 - d);
  return null;
}
function sourceBadgeText(src) {
  const score = computeScore(src);
  if (score !== null) return `Score de similarité : ${score}%`;
  const chunks = Number(src?.chunks);
  if (Number.isFinite(chunks) && chunks > 0) return chunks === 1 ? '1 chunk' : `${chunks} chunks`;
  return 'Sans score';
}
function sourceScoreClass(src) {
  const score = computeScore(src);
  if (score === null) return 'docb-source-badge--muted';
  if (score >= 80) return 'docb-score--green';
  if (score >= 65) return 'docb-score--blue';
  return 'docb-source-badge--muted';
}
const EXTERNAL_LINK_ICON = '<svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M18 13v6a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V8a2 2 0 0 1-2-2h6"/><polyline points="15 3 21 3 21 9"/><line x1="10" y1="14" x2="21" y2="3"/></svg>';
const NOT_IN_BASE_MARKER = "n'est pas présente dans la base docbrain";
function isFallbackAnswer(answer) {
  const norm = String(answer || '').trim().replace(/[.\s]+$/, '').toLowerCase();
  return norm.includes(NOT_IN_BASE_MARKER);
}

function renderSourcesInto(grid, sources, opts = {}) {
  try {
    return renderSourcesIntoInner(grid, sources, opts);
  } catch (e) {
    console.error('[DocBrain] rendu des sources échoué', e);
    try { grid.innerHTML = ''; } catch (_) {}
    return false;
  }
}

function renderSourcesIntoInner(grid, sources, opts = {}) {
  grid.innerHTML = '';
  const items = normalizeSources(sources);
  const fallback = !!opts.fallback;

  if (items.length === 0) return false;

  items.forEach((src, i) => {
    const url = String(src.url || '').trim();
    const host = extractHost(url);

    const card = document.createElement('div');
    card.className = 'docb-source-card';

    const head = document.createElement('div');
    head.className = 'docb-source-head';
    const titleWrap = document.createElement('div');
    titleWrap.className = 'docb-source-titlewrap';
    const title = document.createElement('span');
    title.className = 'docb-source-title';
    title.textContent = (src.title && String(src.title).trim()) || host || url || `Source ${i + 1}`;
    title.title = title.textContent;
    titleWrap.appendChild(title);
    if (src.category) {
      const cat = document.createElement('span');
      cat.className = 'docb-source-category';
      cat.textContent = String(src.category);
      titleWrap.appendChild(cat);
    }
    const badgeEl = document.createElement('span');
    badgeEl.className = 'docb-source-badge ' + sourceScoreClass(src);
    badgeEl.textContent = sourceBadgeText(src);
    head.append(titleWrap, badgeEl);
    card.append(head);

    if (url) {
      const link = document.createElement('a');
      link.className = 'docb-source-url';
      link.href = url; link.target = '_blank'; link.rel = 'noopener noreferrer'; link.title = url;
      link.innerHTML = EXTERNAL_LINK_ICON;
      link.appendChild(document.createTextNode(url));
      card.append(link);
    }

    const content = String(src.excerpt || src.content || '').trim();
    if (content) {
      const preview = document.createElement('div');
      preview.className = 'docb-source-preview';
      const label = document.createElement('div');
      label.className = 'docb-source-preview-label';
      label.textContent = 'Extrait pertinent';
      const body = document.createElement('div');
      body.className = 'docb-source-content';
      body.textContent = content;
      preview.append(label, body);
      card.append(preview);
    }

    grid.appendChild(card);
  });
  if (typeof window.tailwind?.refresh === 'function') { try { window.tailwind.refresh(); } catch (_) {} }
  return true;
}

/* ------------------------------------------------------------------ */
/* Messages                                                            */
/* ------------------------------------------------------------------ */
const COPY_ICON = '<svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="9" y="9" width="13" height="13" rx="2"/><path d="M5 15H4a2 2 0 0 1-2-2V4a2 2 0 0 1 2-2h9a2 2 0 0 1 2 2v1"/></svg>';

const DOWNLOAD_ICON = '<svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/><path d="M7 10l5 5 5-5M12 15V3"/></svg>';

/** Télécharge un texte en fichier .md */
function downloadMarkdown(text, filename) {
  try {
    const blob = new Blob([String(text ?? '')], { type: 'text/markdown;charset=utf-8' });
    const url = URL.createObjectURL(blob);
    const a = document.createElement('a');
    a.href = url; a.download = filename || 'docbrain.md';
    document.body.appendChild(a); a.click(); document.body.removeChild(a);
    setTimeout(() => URL.revokeObjectURL(url), 1500);
  } catch (_) {}
}

function buildMessageEl(role, content, opts = {}) {
  const wrap = document.createElement('article');
  wrap.className = 'docb-msg docb-msg--' + (role === 'user' ? 'user' : 'assistant');

  const avatar = document.createElement('div');
  avatar.className = 'docb-msg-avatar';
  avatar.setAttribute('aria-hidden', 'true');
  avatar.textContent = role === 'user' ? 'Vous' : 'IA';

  const body = document.createElement('div');
  body.className = 'docb-msg-body';

  const meta = document.createElement('div');
  meta.className = 'docb-msg-meta';
  const name = document.createElement('span');
  name.className = 'docb-msg-name';
  name.textContent = role === 'user' ? 'Vous' : 'DocBrain';
  meta.appendChild(name);

  const contentEl = document.createElement('div');
  contentEl.className = 'docb-msg-content docb-answer';

  body.append(meta, contentEl);
  wrap.append(avatar, body);

  renderAnswer(contentEl, role === 'user' ? renderUserMarkdown(content || '') : renderMarkdown(content || ''));

  if (role === 'assistant') {
    const sourcesRaw = opts.sources || [];
    const section = document.createElement('section');
    section.className = 'docb-msg-sources';
    const title = document.createElement('h3');
    title.className = 'docb-section-title';
    title.textContent = 'Sources utilisées';
    const grid = document.createElement('div');
    grid.className = 'docb-sources';
    section.append(title, grid);
    const shown = renderSourcesInto(grid, sourcesRaw, { fallback: isFallbackAnswer(content) });
    if (shown) body.appendChild(section);
  }

  const actions = document.createElement('div');
  actions.className = 'docb-msg-actions';
  const copyMsgBtn = document.createElement('button');
  copyMsgBtn.type = 'button';
  copyMsgBtn.className = 'docb-msg-copy';
  copyMsgBtn.innerHTML = COPY_ICON + '<span>Copier</span>';
  copyMsgBtn.addEventListener('click', async () => {
    const ok = await copyToClipboard(content || '');
    copyMsgBtn.classList.toggle('is-copied', ok);
    const label = copyMsgBtn.querySelector('span');
    if (label) label.textContent = ok ? 'Copié !' : 'Échec';
    setTimeout(() => { copyMsgBtn.classList.remove('is-copied'); if (label) label.textContent = 'Copier'; }, 1800);
  });
  actions.appendChild(copyMsgBtn);
  if (role === 'assistant') {
    const mdBtn = document.createElement('button');
    mdBtn.type = 'button';
    mdBtn.className = 'docb-msg-copy docb-download-md';
    mdBtn.innerHTML = DOWNLOAD_ICON + '<span>.md</span>';
    mdBtn.setAttribute('aria-label', 'Télécharger en Markdown');
    mdBtn.title = 'Télécharger .md';
    mdBtn.addEventListener('click', () => downloadMarkdown(content || '', 'docbrain-' + Date.now() + '.md'));
    actions.appendChild(mdBtn);
  }
  body.appendChild(actions);

  return wrap;
}

function appendMessage(role, content, opts = {}) {
  setWelcomeVisible(false);
  let el;
  try {
    el = buildMessageEl(role, content, opts);
  } catch (e) {
    console.error('[DocBrain] rendu message échoué, affichage brut', e);
    el = buildPlainMessageEl(role, content, opts);   // au moins le texte brut
  }
  CHAT_THREAD.appendChild(el);
  scrollToBottom();
  return el;
}

/** Bulle minimale : texte brut (data.answer) sans Markdown/IDE. */
function buildPlainMessageEl(role, content, opts = {}) {
  const wrap = document.createElement('article');
  wrap.className = 'docb-msg docb-msg--' + (role === 'user' ? 'user' : 'assistant');
  const avatar = document.createElement('div');
  avatar.className = 'docb-msg-avatar'; avatar.setAttribute('aria-hidden', 'true');
  avatar.textContent = role === 'user' ? 'Vous' : 'IA';
  const body = document.createElement('div'); body.className = 'docb-msg-body';
  const meta = document.createElement('div'); meta.className = 'docb-msg-meta';
  const name = document.createElement('span'); name.className = 'docb-msg-name';
  name.textContent = role === 'user' ? 'Vous' : 'DocBrain'; meta.appendChild(name);
  const contentEl = document.createElement('div');
  contentEl.className = 'docb-msg-content docb-answer';
  contentEl.textContent = String(content ?? '');           // brut, non HTML
  body.append(meta, contentEl); wrap.append(avatar, body);
  return wrap;
}

/* message d'erreur clair DANS le fil de discussion */
function appendErrorMessage(text) {
  setWelcomeVisible(false);
  const el = document.createElement('article');
  el.className = 'docb-msg docb-msg--assistant docb-msg--error';
  el.innerHTML =
    '<div class="docb-msg-avatar" aria-hidden="true">IA</div>' +
    '<div class="docb-msg-body"><div class="docb-msg-meta"><span class="docb-msg-name">DocBrain</span></div>' +
    '<div class="docb-msg-content docb-answer docb-error-msg"></div></div>';
  const target = el.querySelector('.docb-error-msg');
  if (target) target.textContent = '⚠️ ' + String(text || 'Une erreur est survenue.');
  CHAT_THREAD.appendChild(el);
  scrollToBottom();
  return el;
}

function appendTyping() {
  const el = document.createElement('article');
  el.className = 'docb-msg docb-msg--assistant docb-msg--typing';
  el.innerHTML =
    '<div class="docb-msg-avatar" aria-hidden="true">IA</div>' +
    '<div class="docb-msg-body"><div class="docb-msg-meta"><span class="docb-msg-name">DocBrain</span></div>' +
    '<div class="docb-typing-label" style="color:var(--muted);font-size:.82rem;margin-bottom:.25rem">DocBrain réfléchit...</div>' +
    '<div class="docb-typing"><span></span><span></span><span></span></div></div>';
  CHAT_THREAD.appendChild(el);
  scrollToBottom();
  return el;
}

function renderConversation() {
  CHAT_THREAD.querySelectorAll('.docb-msg').forEach((n) => n.remove());
  if (conversation.length === 0) {
    setWelcomeVisible(true);
  } else {
    setWelcomeVisible(false);
    conversation.forEach((m) => {
      let el;
      try { el = buildMessageEl(m.role, m.content, { sources: m.sources || [] }); }
      catch (e) { console.error('[DocBrain] rendu historique échoué', e); el = buildPlainMessageEl(m.role, m.content); }
      CHAT_THREAD.appendChild(el);
    });
  }
  scrollToBottom();
}

/* ------------------------------------------------------------------ */
/* Chargement + erreurs                                                */
/* ------------------------------------------------------------------ */
let loadingTimer = null;
let loadingStartedAt = 0;
function updateLoadingTime() {
  if (!LOADING_TIME) return;
  const elapsed = Math.max(0, Math.floor((Date.now() - loadingStartedAt) / 1000));
  LOADING_TIME.textContent = `${elapsed} s`;
}
function showLoading() {
  if (LOADING_LABEL) LOADING_LABEL.textContent = 'DocBrain réfléchit...';
  LOADING.classList.add('visible');
  SEND_BTN.disabled = true;
  loadingStartedAt = Date.now();
  updateLoadingTime();
  if (loadingTimer) clearInterval(loadingTimer);
  loadingTimer = setInterval(updateLoadingTime, 250);
}
function hideLoading() {
  LOADING.classList.remove('visible');
  SEND_BTN.disabled = false;
  if (loadingTimer) { clearInterval(loadingTimer); loadingTimer = null; }
}
function showError(text) {
  ERROR_AREA.textContent = text;
  ERROR_AREA.classList.remove('docb-error', 'hidden');
  ERROR_AREA.classList.add('visible');
  scrollToBottom();
}
function hideError() { ERROR_AREA.classList.remove('visible'); ERROR_AREA.classList.add('docb-error', 'hidden'); }
function escapeHTML(str) {
  return String(str).replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;').replace(/'/g, '&#39;');
}

/* ------------------------------------------------------------------ */
/* Barre latérale : liste des conversations                            */
/* ------------------------------------------------------------------ */
const EDIT_ICON = '<svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 20h9"/><path d="M16.5 3.5a2.12 2.12 0 0 1 3 3L7 19l-4 1 1-4 12.5-12.5z"/></svg>';
const ARCHIVE_ICON = '<svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="3" y="4" width="18" height="4" rx="1"/><path d="M5 8v11a1 1 0 0 0 1 1h12a1 1 0 0 0 1-1V8"/><path d="M10 12h4"/></svg>';
const UNARCHIVE_ICON = '<svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="3" y="4" width="18" height="4" rx="1"/><path d="M5 8v11a1 1 0 0 0 1 1h12a1 1 0 0 0 1-1V8"/><path d="M12 15v-4M9.5 12.5L12 10l2.5 2.5"/></svg>';
const TRASH_ICON = '<svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M3 6h18"/><path d="M8 6V4a2 2 0 0 1 2-2h4a2 2 0 0 1 2 2v2"/><path d="M19 6l-1 14a2 2 0 0 1-2 2H8a2 2 0 0 1-2-2L5 6"/><path d="M10 11v6M14 11v6"/></svg>';
const EXPORT_MD_ICON = '<svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/><path d="M14 2v6h6"/><path d="M12 18v-6"/><path d="m9 15 3 3 3-3"/></svg>';
const EXPORT_PDF_ICON = '<svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M6 9V2h12v7"/><path d="M6 18H4a2 2 0 0 1-2-2v-5a2 2 0 0 1 2-2h16a2 2 0 0 1 2 2v5a2 2 0 0 1-2 2h-2"/><path d="M6 14h12v8H6z"/></svg>';

function chatTitle(c) {
  const t = (c && (c.title || '')).trim();
  return t || 'Conversation';
}

async function apiMe() {
  try {
    const res = await fetch('/api/me', { headers: guestHeaders() });
    const payload = await res.json().catch(() => null);
    return { authenticated: !!(payload && payload.authenticated) && !!(payload && payload.user), user: payload && payload.user ? payload.user : null };
  } catch (_) { return { authenticated: false, user: null }; }
}

/* Conversation en cours avant redirection vers /login ou /register. */
const PENDING_IMPORT_KEY = 'pending_import';
function stashForImport() {
  if (!conversation || conversation.length === 0) return;
  const pending = {
    title: null,
    messages: conversation.map((m) => ({ role: m.role === 'assistant' ? 'assistant' : 'user', content: m.content, sources: m.sources || [] })),
  };
  const json = JSON.stringify(pending);
  try { localStorage.setItem(PENDING_IMPORT_KEY, json); } catch (_) {}
  try { sessionStorage.setItem(PENDING_IMPORT_KEY, json); } catch (_) {}
}
function clearPendingImport() {
  try { localStorage.removeItem(PENDING_IMPORT_KEY); } catch (_) {}
  try { sessionStorage.removeItem(PENDING_IMPORT_KEY); } catch (_) {}
}

/* À la connexion, importer la conversation en cours (POST /api/chats/import). */
async function tryImportPending() {
  if (!isAuthenticated) return;
  let raw = null;
  try { raw = localStorage.getItem(PENDING_IMPORT_KEY) || sessionStorage.getItem(PENDING_IMPORT_KEY); } catch (_) {}
  if (!raw) return;
  let pending = null;
  try { pending = JSON.parse(raw); } catch (_) {}
  clearPendingImport();
  if (!pending || !Array.isArray(pending.messages) || pending.messages.length === 0) return;
  try {
    const res = await fetch('/api/chats/import', {
      method: 'POST',
      headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-Guest-Token': getGuestToken() },
      body: JSON.stringify({ messages: pending.messages, title: pending.title || null }),
    });
    const payload = await res.json().catch(() => null);
    if (payload && payload.success && payload.session_id != null) {
      setCurrentSessionId(String(payload.session_id));
    }
  } catch (_) {}
}

async function renderSidebar() {
  if (!SIDEBAR_LIST) return;
  const guestMsg = document.getElementById('sidebar-guest-msg');
  const sectionTitle = document.getElementById('sidebar-section-title');

  // MODE INVITÉ : pas d'historique en base ; message + boutons d'auth.
  if (!isAuthenticated) {
    if (guestMsg) guestMsg.hidden = false;
    if (SIDEBAR_LIST) SIDEBAR_LIST.innerHTML = '';
    if (SIDEBAR_EMPTY) SIDEBAR_EMPTY.hidden = true;
    if (sectionTitle) sectionTitle.hidden = true;
    const arch = document.getElementById('archived-section');
    if (arch) arch.hidden = true;
    return;
  }

  if (guestMsg) guestMsg.hidden = true;
  if (sectionTitle) sectionTitle.hidden = false;

  let chats = [];
  try { chats = await apiListChats(false); } catch (_) { chats = []; }   // actifs

  SIDEBAR_LIST.innerHTML = '';
  if (SIDEBAR_EMPTY) SIDEBAR_EMPTY.hidden = chats.length > 0;
  chats.forEach((conv) => SIDEBAR_LIST.appendChild(chatRow(conv, false)));

  await renderArchived();
}

function slugifyFilename(s) {
  return String(s || 'conversation')
    .normalize('NFD').replace(/[\u0300-\u036f]/g, '')
    .replace(/[^a-zA-Z0-9-_]+/g, '-').replace(/^-+|-+$/g, '').slice(0, 60) || 'conversation';
}

function buildConversationMarkdown(session, messages) {
  const title = (session && session.title) ? String(session.title) : 'Conversation DocBrain';
  const date = (session && (session.updated_at || session.created_at)) ? String(session.updated_at || session.created_at) : new Date().toISOString();
  const lines = [];
  lines.push(`# ${title}`);
  lines.push('');
  lines.push(`- Exporté le : ${new Date().toLocaleString('fr-FR')}`);
  lines.push(`- Date conversation : ${date}`);
  lines.push(`- Messages : ${messages.length}`);
  lines.push('');
  lines.push('---');
  lines.push('');
  messages.forEach((m, idx) => {
    const role = m.role === 'assistant' ? 'Assistant DocBrain' : 'Utilisateur';
    lines.push(`## ${idx + 1}. ${role}`);
    lines.push('');
    lines.push(String(m.content || '').trim());
    lines.push('');
    const sources = Array.isArray(m.sources_json) ? m.sources_json : (Array.isArray(m.sources) ? m.sources : []);
    if (m.role === 'assistant' && sources.length > 0) {
      lines.push('### Sources');
      sources.forEach((s, i) => {
        const label = s.title || s.source || s.url || `Source ${i + 1}`;
        const url = s.url || s.source_url || '';
        const sim = (typeof s.similarity === 'number') ? ` (similarité: ${Math.round(s.similarity * 100)}%)` : '';
        lines.push(`- ${label}${url ? ` — ${url}` : ''}${sim}`);
      });
      lines.push('');
    }
  });
  return lines.join('\n');
}

function downloadBlob(filename, content, mimeType) {
  const blob = new Blob([content], { type: mimeType });
  const url = URL.createObjectURL(blob);
  const a = document.createElement('a');
  a.href = url;
  a.download = filename;
  document.body.appendChild(a);
  a.click();
  a.remove();
  setTimeout(() => URL.revokeObjectURL(url), 0);
}

async function exportConversation(id, format) {
  if (!isAuthenticated) {
    showError('Connectez-vous pour exporter une conversation.');
    return;
  }
  try {
    const data = await apiGetChat(id);
    if (!data) { showError('Conversation introuvable ou inaccessible.'); return; }
    const session = data.session || { title: 'Conversation', id: id };
    const messages = Array.isArray(data.messages) ? data.messages : [];
    const base = `${slugifyFilename(session.title || 'conversation')}-${id}`;
    const md = buildConversationMarkdown(session, messages);

    if (format === 'pdf') {
      const html = `<!doctype html><html lang="fr"><head><meta charset="utf-8">
<title>${escapeHTML(session.title || 'Conversation DocBrain')}</title>
<style>
  body{font-family:Inter,Arial,sans-serif;max-width:900px;margin:24px auto;padding:0 16px;color:#111;line-height:1.55}
  h1{font-size:24px;margin-bottom:4px} h2{font-size:16px;margin-top:22px;border-bottom:1px solid #ddd;padding-bottom:4px}
  h3{font-size:13px;margin:10px 0 4px;color:#444}
  pre{background:#f6f8fa;border:1px solid #e5e7eb;padding:12px;border-radius:8px;white-space:pre-wrap;word-break:break-word}
  code{font-family:ui-monospace,monospace;font-size:12px}
  .meta{color:#555;font-size:12px;margin-bottom:16px}
  .msg{margin:10px 0}
  .sources{font-size:12px;color:#333}
  .sources li{margin:2px 0}
  @media print{body{margin:0;max-width:none}}
</style></head><body>
<h1>${escapeHTML(session.title || 'Conversation DocBrain')}</h1>
<div class="meta">Exporté le ${escapeHTML(new Date().toLocaleString('fr-FR'))} — ${messages.length} message(s)</div>
${messages.map((m, idx) => {
  const role = m.role === 'assistant' ? 'Assistant DocBrain' : 'Utilisateur';
  const content = escapeHTML(String(m.content || '')).replace(/\n/g, '<br>');
  const sources = Array.isArray(m.sources_json) ? m.sources_json : (Array.isArray(m.sources) ? m.sources : []);
  const sourcesHtml = (m.role === 'assistant' && sources.length)
    ? `<div class="sources"><h3>Sources</h3><ul>${sources.map((s) => {
        const label = escapeHTML(String(s.title || s.source || s.url || 'Source'));
        const url = s.url || s.source_url;
        const sim = (typeof s.similarity === 'number') ? ` (${Math.round(s.similarity * 100)}%)` : '';
        return `<li>${url ? `<a href="${escapeHTML(String(url))}">${label}</a>` : label}${sim}</li>`;
      }).join('')}</ul></div>` : '';
  return `<div class="msg"><h2>${idx + 1}. ${role}</h2><div>${content}</div>${sourcesHtml}</div>`;
}).join('')}
<script>window.onload=function(){window.print();};</script>
</body></html>`;
      const w = window.open('', '_blank');
      if (!w) { showError('Popup bloquée : autorisez les popups pour exporter en PDF.'); return; }
      w.document.open();
      w.document.write(html);
      w.document.close();
      return;
    }

    downloadBlob(`${base}.md`, md, 'text/markdown;charset=utf-8');
  } catch (e) {
    console.error('exportConversation', e);
    showError('Impossible d\'exporter la conversation (accès refusé ou erreur).');
  }
}

/** Construit une ligne de conversation avec actions au survol : renommer / archiver|désarchiver / exporter / supprimer. */
function chatRow(conv, archived) {
  const id = String(conv.id);
  const title = chatTitle(conv);
  const li = document.createElement('li');
  li.className = 'docb-sidebar-item-row' + (id === String(currentSessionId) ? ' is-active' : '');
  li.setAttribute('data-id', id);
  li.dataset.archived = archived ? '1' : '0';

  const btn = document.createElement('button');
  btn.type = 'button';
  btn.className = 'docb-sidebar-item docb-chat-title';
  btn.textContent = title;
  btn.title = title;
  btn.addEventListener('click', () => { openChat(id); closeSidebarOnMobile(); });

  const actions = document.createElement('div');
  actions.className = 'docb-sidebar-actions';

  const renameBtn = document.createElement('button');
  renameBtn.type = 'button'; renameBtn.className = 'docb-sidebar-act docb-sidebar-rename';
  renameBtn.setAttribute('aria-label', 'Renommer'); renameBtn.title = 'Renommer'; renameBtn.innerHTML = EDIT_ICON;
  renameBtn.addEventListener('click', (e) => { e.stopPropagation(); startRename(li, id, title); });

  let archBtn;
  if (archived) {
    archBtn = document.createElement('button');
    archBtn.type = 'button'; archBtn.className = 'docb-sidebar-act docb-sidebar-unarchive';
    archBtn.setAttribute('aria-label', 'Désarchiver'); archBtn.title = 'Désarchiver'; archBtn.innerHTML = UNARCHIVE_ICON;
    archBtn.addEventListener('click', (e) => { e.stopPropagation(); unarchiveChat(id); });
  } else {
    archBtn = document.createElement('button');
    archBtn.type = 'button'; archBtn.className = 'docb-sidebar-act docb-sidebar-archive';
    archBtn.setAttribute('aria-label', 'Archiver'); archBtn.title = 'Archiver'; archBtn.innerHTML = ARCHIVE_ICON;
    archBtn.addEventListener('click', (e) => { e.stopPropagation(); archiveChat(id); });
  }

  const exportMd = document.createElement('button');
  exportMd.type = 'button'; exportMd.className = 'docb-sidebar-act docb-sidebar-export-md';
  exportMd.setAttribute('aria-label', 'Exporter en Markdown'); exportMd.title = 'Exporter en Markdown (.md)';
  exportMd.innerHTML = EXPORT_MD_ICON;
  exportMd.addEventListener('click', (e) => { e.stopPropagation(); exportConversation(id, 'md'); });

  const exportPdf = document.createElement('button');
  exportPdf.type = 'button'; exportPdf.className = 'docb-sidebar-act docb-sidebar-export-pdf';
  exportPdf.setAttribute('aria-label', 'Exporter en PDF'); exportPdf.title = 'Exporter en PDF';
  exportPdf.innerHTML = EXPORT_PDF_ICON;
  exportPdf.addEventListener('click', (e) => { e.stopPropagation(); exportConversation(id, 'pdf'); });

  const del = document.createElement('button');
  del.type = 'button'; del.className = 'docb-sidebar-act docb-sidebar-del';
  del.setAttribute('aria-label', 'Supprimer'); del.title = 'Supprimer'; del.innerHTML = TRASH_ICON;
  del.addEventListener('click', (e) => { e.stopPropagation(); deleteChat(id, title); });

  actions.append(renameBtn, archBtn, exportMd, exportPdf, del);
  li.append(btn, actions);
  return li;
}

/* ---------------- Renommer inline ---------------- */
function startRename(li, id, currentTitle) {
  const titleBtn = li.querySelector('.docb-chat-title');
  if (!titleBtn) return;
  const input = document.createElement('input');
  input.type = 'text';
  input.className = 'docb-sidebar-rename-input';
  input.value = currentTitle;
  input.maxLength = 120;
  let done = false;

  const cancel = () => { if (done) return; done = true; renderSidebar(); };
  const save = async () => {
    if (done) return; done = true;
    const newTitle = input.value.trim();
    if (newTitle === '' || newTitle === currentTitle) { renderSidebar(); return; }
    try { await apiPatchChat(id, { title: newTitle.slice(0, 120) }); } catch (_) {}
    renderSidebar();
  };

  input.addEventListener('keydown', (e) => {
    if (e.key === 'Enter') { e.preventDefault(); save(); }
    else if (e.key === 'Escape') { e.preventDefault(); cancel(); }
  });
  input.addEventListener('blur', save);
  input.addEventListener('click', (e) => e.stopPropagation());

  titleBtn.replaceWith(input);
  input.focus(); input.select();
}

/* ---------------- Archiver / désarchiver ---------------- */
async function archiveChat(id) {
  try { await apiPatchChat(id, { is_archived: true }); } catch (_) {}
  // si le tchat archivé est actuellement ouvert, basculer sur l'accueil
  if (String(id) === String(currentSessionId)) newConversation();
  renderSidebar();
}
async function unarchiveChat(id) {
  try { await apiPatchChat(id, { is_archived: false }); } catch (_) {}
  renderSidebar();
}

/* ---------------- Section repliable « Tchats archivés » ---------------- */
let archivedOpenState = false;
async function renderArchived() {
  const section = document.getElementById('archived-section');
  const listEl = document.getElementById('archived-list');
  const countEl = document.getElementById('archived-count');
  if (!section || !listEl) return;

  let chats = [];
  try { chats = await apiListChats(true); } catch (_) { chats = []; }   // archivés

  if (countEl) countEl.textContent = String(chats.length);
  section.hidden = false;

  const body = document.getElementById('archived-body');
  if (body) body.hidden = !archivedOpenState;

  listEl.innerHTML = '';
  chats.forEach((conv) => listEl.appendChild(chatRow(conv, true)));
}

async function openChat(id) {
  if (!isAuthenticated) return;
  hideError();
  let data = null;
  try { data = await apiGetChat(id); } catch (_) { data = null; }
  if (!data) {
    // conversation disparue : retour accueil
    clearCurrentSessionId();
    conversation = [];
    renderConversation();
    renderSidebar();
    return;
  }
  const session = data.session || {};
  currentSessionId = String(session.id != null ? session.id : id);
  try { localStorage.setItem(CURRENT_SESSION_KEY, currentSessionId); } catch (_) {}

  conversation = (data.messages || []).map((m) => ({
    role: m.role === 'assistant' ? 'assistant' : 'user',
    content: m.content,
    sources: m.sources_json || m.sources || [],
  }));

  renderConversation();
  renderSidebar();
}

async function deleteChat(id, title) {
  const ok = window.confirm(`Supprimer la conversation « ${title} » ?`);
  if (!ok) return;
  try {
    const success = await apiDeleteChat(id);
    if (!success) return;
  } catch (_) { return; }

  if (String(id) === String(currentSessionId)) {
    clearCurrentSessionId();
    conversation = [];
    renderConversation();
  }
  renderSidebar();
}

/* ------------------------------------------------------------------ */
/* Nouvelle conversation                                               */
/* ------------------------------------------------------------------ */
function newConversation() {
  conversation = [];
  clearCurrentSessionId();
  hideError();
  renderConversation();
  setWelcomeVisible(true);
  scrollToBottom();
  if (CHAT_INPUT) { CHAT_INPUT.value = ''; autoResize(); CHAT_INPUT.focus(); }
  renderSidebar();
}

/* ------------------------------------------------------------------ */
/* Ouverture / fermeture barre latérale                                */
/* ------------------------------------------------------------------ */
function isMobileLayout() { return window.matchMedia('(max-width: 900px)').matches; }
function openSidebar() {
  if (!SIDEBAR) return;
  SIDEBAR.classList.add('is-open');
  BODY.classList.remove('sidebar-collapsed');
  if (SIDEBAR_BACKDROP) SIDEBAR_BACKDROP.hidden = false;
  if (SIDEBAR_TOGGLE) SIDEBAR_TOGGLE.setAttribute('aria-expanded', 'true');
}
function closeSidebar() {
  if (!SIDEBAR) return;
  SIDEBAR.classList.remove('is-open');
  if (SIDEBAR_BACKDROP) SIDEBAR_BACKDROP.hidden = true;
  if (!isMobileLayout()) BODY.classList.add('sidebar-collapsed');
  if (SIDEBAR_TOGGLE) SIDEBAR_TOGGLE.setAttribute('aria-expanded', 'false');
}
function toggleSidebar() {
  // mobile : drawer ; desktop : repli/dépli
  if (isMobileLayout()) {
    if (SIDEBAR && SIDEBAR.classList.contains('is-open')) closeSidebar(); else openSidebar();
  } else {
    if (BODY.classList.contains('sidebar-collapsed')) openSidebar(); else closeSidebar();
  }
}
function closeSidebarOnMobile() {
  if (isMobileLayout()) closeSidebar();
}

if (SIDEBAR_TOGGLE) SIDEBAR_TOGGLE.addEventListener('click', toggleSidebar);
if (SIDEBAR_CLOSE) SIDEBAR_CLOSE.addEventListener('click', closeSidebar);
if (SIDEBAR_BACKDROP) SIDEBAR_BACKDROP.addEventListener('click', closeSidebar);
if (NEW_CHAT_BTN) NEW_CHAT_BTN.addEventListener('click', () => { newConversation(); closeSidebarOnMobile(); });

/* Section repliable « Tchats archivés » */
const ARCHIVED_TOGGLE = document.getElementById('archived-toggle');
if (ARCHIVED_TOGGLE) ARCHIVED_TOGGLE.addEventListener('click', () => {
  archivedOpenState = !archivedOpenState;
  const body = document.getElementById('archived-body');
  if (body) body.hidden = !archivedOpenState;
  ARCHIVED_TOGGLE.setAttribute('aria-expanded', archivedOpenState ? 'true' : 'false');
});

/* ------------------------------------------------------------------ */
/* Utilisateur connecté + déconnexion                                  */
/* ------------------------------------------------------------------ */
let currentUser = null;

async function loadUser() {
  try {
    const res = await fetch('/api/me', { headers: guestHeaders() });
    const payload = await res.json().catch(() => null);
    const user = payload && payload.user ? payload.user : null;
    currentUser = user;
    setSidebarUser(!!(payload && payload.authenticated) && !!user, user);
  } catch (_) {
    currentUser = null;
    setSidebarUser(false, null);
  }
  await tryImportPending();
  renderSidebar();
}

/** Bas de barre latérale : invité -> Se connecter/Créer un compte ; connecté -> pseudo + Déconnexion. */
function setSidebarUser(isAuth, user) {
  isAuthenticated = !!isAuth;
  const logoutBtn = document.getElementById('logout-btn');
  const authActions = document.getElementById('auth-actions');
  const nameEl = document.getElementById('user-name');

  if (isAuthenticated) {
    if (nameEl) nameEl.textContent = user ? (user.username || user.email || 'Utilisateur') : 'Utilisateur';
    if (logoutBtn) logoutBtn.hidden = false;
    if (authActions) authActions.hidden = true;
  } else {
    if (nameEl) nameEl.textContent = 'Invité';
    if (logoutBtn) logoutBtn.hidden = true;
    if (authActions) authActions.hidden = false;
  }
}

async function logout() {
  try { await fetch('/logout', { method: 'POST', headers: { 'Accept': 'application/json' } }); } catch (_) {}
  clearCurrentSessionId();
  conversation = [];
  isAuthenticated = false;
  // repasse en mode invité sur `/`, sans blocage
  window.location.href = '/';
}

if (LOGOUT_BTN) LOGOUT_BTN.addEventListener('click', logout);

/* Ne pas perdre la conversation en cours en allant se connecter / s'inscrire. */
const AUTH_LOGIN = document.getElementById('auth-login');
const AUTH_REGISTER = document.getElementById('auth-register');
if (AUTH_LOGIN) AUTH_LOGIN.addEventListener('click', stashForImport);
if (AUTH_REGISTER) AUTH_REGISTER.addEventListener('click', stashForImport);

/* ------------------------------------------------------------------ */
/* Envoi d'un message -> POST /api/chat (multi-tours + persistance DB) */
/* ------------------------------------------------------------------ */
function extractError(payload, res) {
  const parts = [];
  if (payload && typeof payload.error === 'string' && payload.error) parts.push(payload.error);
  else if (payload && payload.error) parts.push(JSON.stringify(payload.error));
  if (payload && typeof payload.message === 'string' && payload.message) parts.push(payload.message);
  if (payload && payload.details) parts.push('Détails : ' + (typeof payload.details === 'string' ? payload.details : JSON.stringify(payload.details)));
  const base = parts.join(' — ');
  const status = res ? res.status : 0;
  if (base && status) return `${base} (HTTP ${status})`;
  if (base) return base;
  if (status) return `Le serveur a répondu HTTP ${status} sans message d'erreur explicite.`;
  return `Erreur réseau lors de l'appel à /api/chat.`;
}

async function sendMessage() {
  if (sending) return;
  const raw = CHAT_INPUT.value;
  const message = raw.trim();
  if (message === '') return;

  sending = true;
  hideError();

  appendMessage('user', message);
  conversation.push({ role: 'user', content: message });

  // reset textarea
  CHAT_INPUT.value = '';
  autoResize();

  // multi-tours : derniers messages de l'échange courant (mémoire front-end)
  const history = conversation
    .slice(0, -1)
    .slice(-(typeof MAX_HISTORY_SENT !== 'undefined' ? MAX_HISTORY_SENT : 10))
    .map((m) => ({ role: m.role === 'assistant' ? 'assistant' : 'user', content: m.content }));

  const mode = MODE_SELECT ? MODE_SELECT.value : 'auto';
  const typingEl = appendTyping();
  showLoading();
  scrollToBottom();

  try {
    let res;
    try {
      res = await fetch('/api/chat', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-Guest-Token': getGuestToken() },
        body: JSON.stringify({
          message,
          mode,
          // multi-tours du tchat EN COURS : derniers messages transmis (même en invité)
          history,
          // session persistante uniquement si connecté
          session_id: isAuthenticated ? currentSessionId : null,
          conversation_id: isAuthenticated ? currentSessionId : null,
        })
      });
    } catch (networkErr) {
      throw new Error(`Erreur réseau lors de l'appel à /api/chat. ${networkErr?.message ?? ''}`.trim());
    }

    let payload = null;
    try { payload = await res.json(); } catch (_) { payload = null; }

    if (payload && payload.success === false) throw new Error(extractError(payload, res));
    if (!res.ok) throw new Error(extractError(payload, res));

    const answer = payload && typeof payload.answer === 'string' ? payload.answer
      : (payload && payload.data && typeof payload.data.answer === 'string' ? payload.data.answer : null);
    if (!answer) throw new Error(extractError({ ...(payload || {}), error: 'Réponse vide du serveur.' }, res));

    const sources = (payload && Array.isArray(payload.sources)) ? payload.sources
      : (payload && payload.data && Array.isArray(payload.data.sources) ? payload.data.sources
        : (payload && payload.source ? [payload.source] : []));

    // id de session renvoyé par le serveur uniquement si connecté (persistance DB)
    const sid = payload.session_id ?? payload.conversation_id
      ?? (payload.data && (payload.data.session_id ?? payload.data.conversation_id)) ?? null;
    if (isAuthenticated && sid != null && String(sid) !== '') setCurrentSessionId(String(sid));

    typingEl.remove();
    appendMessage('assistant', answer, { sources });
    conversation.push({ role: 'assistant', content: answer, sources });
    scrollToBottom();

    if (isAuthenticated) renderSidebar();
  } catch (err) {
    typingEl.remove();
    const msg = err && err.message ? err.message : String(err);
    appendErrorMessage(msg);          // dans le fil de discussion
    showError(msg);                   // + bandeau
  } finally {
    hideLoading();
    sending = false;
    scrollToBottom();
    CHAT_INPUT.focus();
  }
}

/* ------------------------------------------------------------------ */
/* Textarea auto-extensible + clavier                                  */
/* ------------------------------------------------------------------ */
const TEXTAREA_MAX_HEIGHT = 260;
function autoResize() {
  if (!CHAT_INPUT) return;
  CHAT_INPUT.style.height = 'auto';
  const h = Math.min(CHAT_INPUT.scrollHeight, TEXTAREA_MAX_HEIGHT);
  CHAT_INPUT.style.height = h + 'px';
  CHAT_INPUT.style.overflowY = CHAT_INPUT.scrollHeight > TEXTAREA_MAX_HEIGHT ? 'auto' : 'hidden';
}

if (CHAT_INPUT) {
  CHAT_INPUT.addEventListener('input', () => { autoResize(); maybeScroll(); });
  CHAT_INPUT.addEventListener('keydown', (e) => {
    if (e.key === 'Enter' && !e.shiftKey && !e.isComposing) { e.preventDefault(); sendMessage(); }
  });
  CHAT_INPUT.addEventListener('paste', () => setTimeout(autoResize, 0));
}
if (SEND_BTN) SEND_BTN.addEventListener('click', sendMessage);

/* suggestions cliquables */
document.querySelectorAll('[data-suggestion]').forEach((chip) => {
  chip.addEventListener('click', () => {
    const s = chip.getAttribute('data-suggestion') || '';
    if (/débugger un snippet/i.test(s)) {
      CHAT_INPUT.value = 'Débugge ce snippet et propose le correctif complet. Voici le code :\n\n```\n\n```';
      autoResize(); CHAT_INPUT.focus();
      return;
    }
    CHAT_INPUT.value = s;
    autoResize();
    CHAT_INPUT.focus();
    sendMessage();
  });
});

/* ------------------------------------------------------------------ */
/* Raccourcis globaux                                                  */
/* ------------------------------------------------------------------ */
function isTypingInField(target) {
  if (!target) return false;
  const tag = (target.tagName || '').toUpperCase();
  return tag === 'INPUT' || tag === 'TEXTAREA' || tag === 'SELECT' || target.isContentEditable;
}
document.addEventListener('keydown', (e) => {
  const key = (e.key || '').toLowerCase();
  if ((e.ctrlKey || e.metaKey) && key === 'k') { e.preventDefault(); CHAT_INPUT.focus(); CHAT_INPUT.select?.(); return; }
  if (e.key === '/' && !isTypingInField(e.target) && !e.ctrlKey && !e.metaKey && !e.altKey) { e.preventDefault(); CHAT_INPUT.focus(); return; }
  if (e.key === 'Escape' && SIDEBAR && SIDEBAR.classList.contains('is-open')) closeSidebar();
});
if (CHAT_INPUT) {
  CHAT_INPUT.addEventListener('keydown', (e) => {
    if ((e.ctrlKey || e.metaKey) && e.key === 'Enter') { e.preventDefault(); sendMessage(); }
  });
}

/* ------------------------------------------------------------------ */
/* Init : restaurer la dernière conversation active (base de données)  */
/* ------------------------------------------------------------------ */
async function restoreCurrentConversation() {
  // MODE INVITÉ : rien en base ; écran d'accueil.
  if (!isAuthenticated) {
    conversation = [];
    renderConversation();
    setWelcomeVisible(true);
    renderSidebar();
    return;
  }

  const savedId = readCurrentSessionId();
  if (savedId) {
    try {
      const data = await apiGetChat(savedId);
      if (data) {
        const session = data.session || {};
        currentSessionId = String(session.id != null ? session.id : savedId);
        conversation = (data.messages || []).map((m) => ({
          role: m.role === 'assistant' ? 'assistant' : 'user',
          content: m.content,
          sources: m.sources_json || m.sources || [],
        }));
        try { localStorage.setItem(CURRENT_SESSION_KEY, currentSessionId); } catch (_) {}
        renderConversation();
        renderSidebar();
        return;
      }
    } catch (_) {}
    clearCurrentSessionId();
  }
  conversation = [];
  renderConversation();
  setWelcomeVisible(true);
  renderSidebar();
}

async function refreshAdminUI() {
  const btn = document.getElementById('admin-dashboard-btn');
  if (!btn) return;
  const hide = () => { btn.hidden = true; btn.setAttribute('aria-hidden', 'true'); btn.style.display = 'none'; };
  const show = () => { btn.hidden = false; btn.removeAttribute('aria-hidden'); btn.style.display = ''; };
  hide();

  // Afficher si le compte utilisateur connecté possède ROLE_ADMIN
  try {
    const roles = currentUser && Array.isArray(currentUser.roles) ? currentUser.roles : [];
    if (roles.includes('ROLE_ADMIN')) return show();
  } catch (_) {}

  // Ou si une session admin (AdminAuth) est active
  try {
    const res = await fetch('/admin/session', { headers: { 'Accept': 'application/json' }, credentials: 'same-origin' });
    if (res.ok) {
      const data = await res.json();
      if (data && (data.admin === true || data.authenticated === true || data.role === 'ROLE_ADMIN')) {
        return show();
      }
    }
  } catch (_) {
    /* pas admin / endpoint indisponible => bouton masqué */
  }
  hide();
}

async function init() {
  await loadUser();
  await refreshAdminUI();
  await restoreCurrentConversation();
  autoResize();
  if (CHAT_INPUT) CHAT_INPUT.focus();
}

init();
