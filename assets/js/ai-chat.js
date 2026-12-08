/* OEC Theme — ai-chat.js */
(function () {
  'use strict';

  const cfg            = window.oecAiChat || {};
  const endpoint       = cfg.endpoint || '';
  const streamEndpoint = cfg.streamEndpoint || '';
  const clickEndpoint  = cfg.clickEndpoint || '';
  // Página desde donde se chatea: { mode: 'formacion', id } · { mode: 'tematica', tematica } · { mode: 'live' } · { mode: 'campana' } · { mode: 'catalogo' }.
  // El servidor cambia el rol del asistente según esto (vendedor de la formación / de la temática / catálogo).
  const pageContext    = cfg.context || { mode: 'catalogo' };
  // Enlaces que la IA escribe con una clave en vez de la URL: [Inscribirme](INSCRIPCION), [Escribinos por WhatsApp](WHATSAPP)
  const chatLinks      = cfg.links || {};

  // Página de cada mensaje del historial: el servidor le pasa a la IA solo los de la página actual
  // (los de otra ficha hablan de otra formación) y sabe qué fichas se miraron antes.
  const ctxKey = pageContext.mode === 'formacion' ? 'formacion:' + pageContext.id
               : pageContext.mode === 'tematica'  ? 'tematica:' + pageContext.tematica
               : pageContext.mode === 'live'      ? 'live'
               : pageContext.mode === 'campana'   ? 'campana'
               : 'catalogo';

  // Rótulo "Hablando sobre: …" del historial: al cambiar de página en medio de una
  // conversación no se sabía a qué formación correspondía cada pregunta.
  // Si el HTML viene de caché y todavía no trae el título, sale del <h1> o del <title> de la página.
  function pageTitle() {
    if (pageContext.mode === 'catalogo') return '';
    if (cfg.contextTitle) return cfg.contextTitle;
    const h1 = document.querySelector('h1');
    return ((h1 && h1.textContent) || document.title.split(' | ')[0] || '').trim() || 'esta página';
  }
  const pageTopic = { k: ctxKey, get t() { return pageTitle(); }, u: location.pathname };
  let lastTopicKey = 'catalogo';
  function markTopic(topic) {
    const key = (topic && topic.k) || 'catalogo';
    if (key === lastTopicKey) return;
    lastTopicKey = key;
    const list = document.getElementById('oec-overlay-messages');
    if (!list) return;
    const row = document.createElement('div');
    row.className = 'oec-msg-topic';
    // Base en línea: con el HTML cacheado puede llegar este JS antes que el CSS nuevo
    row.style.cssText = 'font-size:.75rem;font-weight:600;color:rgba(255,255,255,.7)';
    row.appendChild(document.createTextNode('Hablando sobre: '));
    if (topic && topic.t) {
      const a = document.createElement('a');
      a.href = topic.u || '#';
      a.textContent = topic.t;
      a.style.cssText = 'color:#fff;text-decoration:underline';
      row.appendChild(a);
    } else {
      row.appendChild(document.createTextNode('todo el catálogo'));
    }
    list.appendChild(row);
  }

  // Parámetros de la PRIMERA visita (utm_*, fbclid, gclid, affcod…): se guardan 30 días
  // para que lleguen al checkout aunque la persona después navegue a páginas sin ellos.
  // Los propios del sitio (país, moneda, búsqueda, paginado) no cuentan.
  const FIRST_KEY = 'oec_first_touch';
  const SITE_PARAMS = ['country', 'currency', 'conversacion', 'q', 's', 'p', 'page', 'paged', 'oec_pg', 'preview', 'page_id', 'oecp'];

  // Marca de la persona (Lead Journey, src/person-link.js): los enlaces de nuestros emails y mensajes traen
  // ?oecp=… Se guarda 90 días y se saca de la URL (no viaja al checkout ni se comparte al copiar el enlace).
  // El chat la manda con cada mensaje: así su conversación queda unida a la persona. No trae datos personales.
  const PERSON_KEY = 'oec_person';
  (function rememberPerson() {
    try {
      const q = new URLSearchParams(location.search);
      const t = q.get('oecp');
      if (!t) return;
      if (/^[0-9a-z]{1,10}\.[0-9a-z]{1,10}\.[A-Za-z0-9_-]{16}$/.test(t)) localStorage.setItem(PERSON_KEY, JSON.stringify({ t, ts: Date.now() }));
      q.delete('oecp');
      const rest = q.toString();
      history.replaceState(history.state, '', location.pathname + (rest ? '?' + rest : '') + location.hash);
    } catch (_) {}
  })();
  function personMark() {
    try {
      const s = JSON.parse(localStorage.getItem(PERSON_KEY) || 'null');
      return s && s.t && Date.now() - (s.ts || 0) < 90 * 864e5 ? s.t : '';
    } catch (_) { return ''; }
  }
  function pageParams() {
    const out = [];
    new URLSearchParams(location.search).forEach((v, k) => { if (v !== '' && SITE_PARAMS.indexOf(k) === -1) out.push([k, v]); });
    return out;
  }
  function firstTouch() {
    try {
      const s = JSON.parse(localStorage.getItem(FIRST_KEY) || 'null');
      return s && Date.now() - (s.ts || 0) < 30 * 864e5 && Array.isArray(s.params) ? s.params : [];
    } catch (_) { return []; }
  }
  (function rememberFirstTouch() {
    const now = pageParams();
    if (now.length && !firstTouch().length) {
      try { localStorage.setItem(FIRST_KEY, JSON.stringify({ ts: Date.now(), params: now })); } catch (_) {}
    }
  })();

  // Inscripción: el checkout recibe todo lo que traiga la URL de esta página, lo de la
  // primera visita que no esté en ella, y el código de afiliado que guarda la ficha.
  function enrollLink() {
    if (!chatLinks.INSCRIPCION) return '';
    try {
      const u = new URL(chatLinks.INSCRIPCION, location.href);
      // La campaña vigente (assets/js/campaign-links.js) manda sobre la primera visita.
      // Si hay campaña, la primera visita no se suma (las UTM no se mezclan).
      const campaign = window.oecCampaign ? Object.entries(window.oecCampaign.get()) : [];
      pageParams().concat(campaign.length ? campaign : firstTouch()).forEach(([k, v]) => { if (!u.searchParams.has(k)) u.searchParams.set(k, v); });
      if (!u.searchParams.has('affcod')) {
        const s = JSON.parse(localStorage.getItem('AffiliateCode') || 'null');
        if (s && s.value && (!s.expiry || Date.now() < s.expiry)) u.searchParams.set('affcod', s.value);
      }
      return u.toString();
    } catch (_) { return chatLinks.INSCRIPCION; }
  }

  // WhatsApp: el mensaje le da contexto al asesor (dónde estaba, qué preguntó) y un
  // enlace a la conversación completa, que se lee sin entrar a WordPress.
  let lastQuestion = '';
  function whatsappLink() {
    // Pase por Lead Journey: abre el WhatsApp de la bandeja con un código unido a esta conversación.
    if (cfg.waHandoff && cid) {
      const f = pageContext && pageContext.id && /^t-[A-Za-z0-9]{14}$/.test(pageContext.id) ? '&f=' + encodeURIComponent(pageContext.id) : '';
      return cfg.waHandoff + '?cid=' + encodeURIComponent(cid) + f;
    }
    if (!cfg.waNumber) return chatLinks.WHATSAPP || '';
    const lines = ['Hola! Vengo del chat de ' + (cfg.siteName || 'la web') + '.'];
    const t = pageTopic && pageTopic.k !== 'catalogo' ? pageTopic.t : '';
    if (t) lines.push('Estaba viendo: ' + t + '.');
    const q = String(lastQuestion || '').replace(/\s+/g, ' ').trim();
    if (q) lines.push('Mi consulta: ' + (q.length > 220 ? q.slice(0, 217) + '…' : q));
    if (cfg.convUrl && cid) lines.push('', 'Conversación con el asistente: ' + cfg.convUrl + encodeURIComponent(cid));
    // encodeURIComponent deja sin codificar ( ) ! ' *: un ")" en el texto (el nombre del
    // sitio es "… (G-SE)") cortaba el enlace markdown y el resto quedaba como texto.
    const enc = s => encodeURIComponent(s).replace(/[!'()*]/g, c => '%' + c.charCodeAt(0).toString(16).toUpperCase());
    return 'https://wa.me/' + cfg.waNumber + '?text=' + enc(lines.join('\n'));
  }

  // Fuera de Argentina, Uruguay y Paraguay el chat tutea (inc/ai-chat.php, uses_vos()),
  // pero a la IA se le escapa alguna forma de vos ("¿querés…?", "para vos"): se cambian
  // las más comunes. Solo formas que no existen en el tuteo.
  const VOS_TU = {
    'querés': 'quieres', 'podés': 'puedes', 'tenés': 'tienes', 'sabés': 'sabes', 'buscás': 'buscas',
    'necesitás': 'necesitas', 'preferís': 'prefieres', 'prescribís': 'prescribes', 'trabajás': 'trabajas',
    'entrenás': 'entrenas', 'contás': 'cuentas', 'pensás': 'piensas', 'decís': 'dices', 'venís': 'vienes',
    'hacés': 'haces', 'dedicás': 'dedicas', 'elegís': 'eliges', 'pagás': 'pagas', 'empezás': 'empiezas',
    'cursás': 'cursas', 'sos': 'eres', 'tocá': 'toca', 'mirá': 'mira',
    'fijate': 'fíjate', 'contame': 'cuéntame', 'contanos': 'cuéntanos', 'decime': 'dime', 'decinos': 'dinos',
    'avisame': 'avísame', 'pasame': 'pásame', 'escribime': 'escríbeme', 'escribinos': 'escríbenos',
    'inscribite': 'inscríbete', 'animate': 'anímate', 'probá': 'prueba', 'aprovechá': 'aprovecha',
    'consultá': 'consulta', 'revisá': 'revisa', 'dejá': 'deja', 'ingresá': 'ingresa', 'entrá': 'entra',
    'hacé': 'haz', 'completá': 'completa', 'cargá': 'carga', 'seleccioná': 'selecciona',
  };
  const VOS_RE = new RegExp('(?<![\\p{L}])(' + Object.keys(VOS_TU).join('|') + '|(?:para|con|a|de|sin) vos)(?![\\p{L}])', 'giu');
  function toTuteo(text) {
    if (!country || ['AR', 'UY', 'PY'].includes(country.toUpperCase())) return text;
    return text.replace(VOS_RE, (w) => {
      const lw = w.toLowerCase();
      const tu = lw === 'con vos' ? 'contigo' : lw.endsWith(' vos') ? lw.replace(/vos$/, 'ti') : VOS_TU[lw];
      return w[0] !== lw[0] ? tu[0].toUpperCase() + tu.slice(1) : tu;
    });
  }

  // Cambia cada clave por su URL real; si esta página no la tiene, deja solo el texto.
  function resolveLinks(text) {
    return toTuteo(String(text))
      // A veces la IA escribe una dirección de WhatsApp inventada ("https://wa.me/") en vez
      // de la clave: cualquier enlace a WhatsApp pasa a ser el oficial del sitio.
      .replace(/\[([^\]\n]+)\]\((?:https?:\/\/)?(?:wa\.me|(?:[a-z]+\.)?whatsapp\.com)[^)\s]*\)/gi, '[$1](WHATSAPP)')
      .replace(/\[([^\]\n]+)\]\(REGION\)/g, (_, label) => window.oecRegion ? '[' + label + '](#oec-region)' : label)
      .replace(/\[([^\]\n]+)\]\((WHATSAPP|INSCRIPCION)\)/g,
        (_, label, key) => {
          const url = key === 'INSCRIPCION' ? enrollLink() : whatsappLink();
          return url ? '[' + label + '](' + url + ')' : label;
        });
  }
  const botName        = 'Asistente OEC';

  let country  = '';
  let currency = '';
  let history  = [];
  let mentionedFormationIds = []; // últimos 5 IDs vistos, para persistir contexto sin saturar
  let busy     = false;
  let overlayOpen = false;
  let locationFetched = false;

  /* ── Conversación guardada en el navegador ───────────────── */
  // Se mantiene entre páginas (localStorage) y se borra sola tras STORE_TTL
  // sin actividad. cid = ID anónimo de la conversación (para el registro).
  const STORE_KEY = 'oec_ai_chat';
  const STORE_TTL = 2 * 60 * 60 * 1000;
  const STORE_MAX = 40;   // mensajes guardados (el contexto de la IA ya va recortado)
  let cid = '';
  let saved = [];         // [{u: texto}] o [{a: texto con |||, f: tarjetas}]

  function newCid() {
    // Al azar y largo: con este identificador se abre la conversación completa
    // (enlace del mensaje de WhatsApp), así que no tiene que poder adivinarse.
    if (window.crypto && crypto.randomUUID) return crypto.randomUUID();
    if (window.crypto && crypto.getRandomValues) {
      return Array.from(crypto.getRandomValues(new Uint8Array(16)), b => b.toString(16).padStart(2, '0')).join('');
    }
    return Date.now().toString(36) + '-' + Math.random().toString(36).slice(2, 12) + Math.random().toString(36).slice(2, 12);
  }

  function loadConversation() {
    let s = null;
    try { s = JSON.parse(localStorage.getItem(STORE_KEY) || 'null'); } catch (_) {}
    if (s && Date.now() - (s.updated || 0) < STORE_TTL) {
      cid     = s.cid || newCid();
      saved   = Array.isArray(s.log) ? s.log : [];
      history = Array.isArray(s.history) ? s.history : [];
      // Las tarjetas mostradas son contexto de la página donde salieron: en otra, confunden
      mentionedFormationIds = Array.isArray(s.mentioned) && (s.mentionedCtx || 'catalogo') === ctxKey ? s.mentioned : [];
    } else {
      cid = newCid();
      try { localStorage.removeItem(STORE_KEY); } catch (_) {}
    }
  }

  function saveConversation() {
    saved = saved.slice(-STORE_MAX);
    try {
      localStorage.setItem(STORE_KEY, JSON.stringify({
        cid, updated: Date.now(), log: saved, history, mentioned: mentionedFormationIds, mentionedCtx: ctxKey,
      }));
    } catch (_) {}
    updateEntryPoints();
  }

  function hasConversation() { return saved.length > 0; }

  function resetConversation() {
    cid = newCid();
    saved = [];
    history = [];
    mentionedFormationIds = [];
    lastTopicKey = 'catalogo';
    try { localStorage.removeItem(STORE_KEY); } catch (_) {}
    const list = document.getElementById('oec-overlay-messages');
    if (list) list.innerHTML = '';
    updateEntryPoints();
    document.getElementById('oec-overlay-input')?.focus();
  }

  // Con una conversación en curso: el campo del header invita a seguirla
  // (Enter con el campo vacío la reabre) y el chat muestra "Nueva conversación".
  function updateEntryPoints() {
    const has = hasConversation();
    ['oec-ai-header', 'oec-ai-mobile'].forEach(p => {
      const input = document.getElementById(p + '-input');
      const btn   = document.getElementById(p + '-send');
      if (!input) return;
      if (!input.dataset.placeholder) input.dataset.placeholder = input.placeholder;
      // En una ficha o landing el campo ya dice sobre qué responde: ese texto se queda
      input.placeholder = (has && pageContext.mode === 'catalogo') ? 'Continuá tu conversación…' : input.dataset.placeholder;
      if (btn) btn.disabled = !input.value.trim() && !has;
    });
    const nb = document.getElementById('oec-overlay-new');
    if (nb) nb.hidden = !has;
  }

  /* ── Clics en tarjetas → registro (no frena la navegación) ── */
  function trackClick(id) {
    if (!clickEndpoint || !id || !navigator.sendBeacon) return;
    try {
      // text/plain: el registro de Lead Journey está en otro dominio y así no hace falta preflight.
      navigator.sendBeacon(clickEndpoint, new Blob([JSON.stringify({ cid, id })], { type: 'text/plain' }));
    } catch (_) {}
  }

  /* ── Helpers ─────────────────────────────────────────────── */
  function escAttr(s) {
    return String(s).replace(/&/g,'&amp;').replace(/"/g,'&quot;').replace(/</g,'&lt;');
  }
  function escText(s) {
    return String(s).replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;');
  }
  // Enlace a la sección de artículos de este mismo sitio (/es/articulos/?q=…)
  function isArticlesUrl(url) {
    try {
      const u = new URL(url, location.href);
      return u.origin === location.origin && /\/articulos\/?$/.test(u.pathname);
    } catch (_) { return false; }
  }
  function scrollBody() {
    const b = document.getElementById('oec-overlay-body');
    if (b) b.scrollTop = b.scrollHeight;
  }

  /* ── Country/currency (browser-side, uses user IP) ──────── */
  // Créditos por descuentos: mismas claves que el bloque de créditos del tema y la
  // ficha del plugin ("userEmail" + saldo). Si la persona da su email en el chat,
  // el servidor devuelve el saldo y acá se guarda: queda identificada en todo el sitio.
  function storedCredits() {
    try {
      // Nombre que la persona dejó en el formulario de la ficha (plugin ≥ 1.5.51, "userName"): el chat
      // la trata por su nombre. Va aunque todavía no haya email.
      const name = String(localStorage.getItem('userName') || '').replace(/[^\p{L}\p{M} '.-]/gu, '').trim().slice(0, 60);
      const email = localStorage.getItem('userEmail') || '';
      if (!email) return name ? { name } : {};
      const b = sessionStorage.getItem('userCredits') || localStorage.getItem('oec_credits_balance');
      const out = { email, balance: (b !== null && b !== '' && !isNaN(b)) ? Number(b) : null };
      if (name) out.name = name;
      return out;
    } catch (_) { return {}; }
  }
  function saveCredits(c) {
    if (!c || !c.email || typeof c.balance !== 'number') return;
    try {
      localStorage.setItem('userEmail', c.email);
      sessionStorage.setItem('userCredits', String(c.balance));
      localStorage.setItem('oec_credits_balance', String(c.balance));
    } catch (_) {}
    window.dispatchEvent(new CustomEvent('oec:credits-updated', { detail: { balance: c.balance } }));
  }

  // País y moneda salen de window.oecRegion (assets/js/region.js): lo que la persona
  // eligió en el selector o en la URL manda sobre la detección por IP. Si esa página
  // todavía no lo trae (HTML en caché), queda la detección directa de antes.
  async function detectLocation() {
    try {
      if (window.oecRegion) {
        const r = await window.oecRegion.get();
        country  = r.country  || '';
        currency = r.currency || '';
        return;
      }
      const res = await fetch('https://api.g-se.com/v2/initialPreferences', { cache: 'default' });
      if (res.ok) {
        const d = await res.json();
        country  = d.country  || '';
        currency = d.currency || '';
      }
    } catch (_) {}
  }
  // Si cambia la selección con el chat abierto, la próxima respuesta ya usa la nueva
  document.addEventListener('oec:region', (e) => {
    if (e.detail && e.detail.country) { country = e.detail.country; currency = e.detail.currency; }
  });
  // [Cambiar país o moneda](REGION) en una respuesta abre el selector ahí mismo
  document.addEventListener('click', (e) => {
    const a = e.target.closest && e.target.closest('a[href="#oec-region"]');
    if (!a) return;
    e.preventDefault();
    if (!window.oecRegion) return;
    // En una ficha, aplicar el cambio recarga la página (para que recalcule sus
    // precios): se deja anotado para volver a abrir el chat donde estaba.
    try { sessionStorage.setItem('oec_chat_reopen', '1'); } catch (_) {}
    window.oecRegion.open(a);
  });

  function ensureLocation() {
    if (!locationFetched) {
      locationFetched = true;
      detectLocation();
    }
  }

  /* ── Build full-screen overlay ───────────────────────────── */
  function buildOverlay() {
    const el = document.createElement('div');
    el.id = 'oec-ai-overlay';
    el.setAttribute('role', 'dialog');
    el.setAttribute('aria-label', botName);
    el.setAttribute('aria-modal', 'true');

    // Use site header logo if available, fall back to initials
    const siteLogo = document.querySelector('#site-header .site-logo img, #site-header .custom-logo-link img, #site-header img.custom-logo');
    const logoHtml = siteLogo
      ? `<img src="${escAttr(siteLogo.src)}" class="oec-overlay-site-logo" alt="${escAttr(siteLogo.alt || botName)}">`
      : `<div class="oec-overlay-avatar" aria-hidden="true">IA</div>`;

    el.innerHTML = `
      <div id="oec-overlay-topbar">
        <button class="oec-overlay-brand" id="oec-overlay-logo-close" aria-label="Cerrar asistente">
          ${logoHtml}
        </button>
        <button id="oec-overlay-new" class="oec-overlay-new" type="button" hidden>
          <i class="bi bi-plus-lg" aria-hidden="true"></i> Nueva conversación
        </button>
        <button id="oec-overlay-close" aria-label="Cerrar asistente">
          <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor"
               stroke-width="2.5" stroke-linecap="round" aria-hidden="true">
            <line x1="18" y1="6" x2="6" y2="18"/><line x1="6" y1="6" x2="18" y2="18"/>
          </svg>
        </button>
      </div>

      <div id="oec-overlay-body">
        <div id="oec-overlay-messages" role="log" aria-live="polite"></div>
      </div>

      <div id="oec-overlay-footer">
        <div id="oec-overlay-input-wrap">
          <textarea id="oec-overlay-input"
                    rows="1"
                    placeholder="Continuá la conversación…"
                    aria-label="Tu mensaje"></textarea>
          <button id="oec-overlay-send" aria-label="Enviar" disabled>
            <i class="bi bi-arrow-up" aria-hidden="true"></i>
          </button>
        </div>
      </div>
    `;

    document.body.appendChild(el);
  }

  /* ── Teclado mobile: el chat ocupa solo lo visible ───────── */
  // iOS no achica la ventana al abrir el teclado: sin esto, la barra con el
  // botón de enviar queda tapada. Ajusta alto y posición al visualViewport.
  function fitToViewport() {
    const overlay = document.getElementById('oec-ai-overlay');
    const vv = window.visualViewport;
    if (!overlay || !vv) return;
    if (!overlayOpen) {
      overlay.style.height = '';
      overlay.style.top = '';
      return;
    }
    overlay.style.height = vv.height + 'px';
    overlay.style.top    = vv.offsetTop + 'px';
    scrollBody();
  }

  /* ── Open: animación "header se expande" ─────────────────── */
  function openWithMorph(firstMessage) {
    if (overlayOpen) return;
    overlayOpen = true;

    const overlay = document.getElementById('oec-ai-overlay');

    const hi = document.getElementById('oec-ai-header-input');
    if (hi) hi.value = '';
    const hiBtn = document.getElementById('oec-ai-header-send');
    if (hiBtn) hiBtn.disabled = true;
    const mi = document.getElementById('oec-ai-mobile-input');
    if (mi) mi.value = '';
    const miBtn = document.getElementById('oec-ai-mobile-send');
    if (miBtn) miBtn.disabled = true;

    overlay.classList.add('oec-overlay--active');
    document.body.classList.add('oec-chat-open');
    overlay.offsetHeight; // force reflow → CSS transition starts
    overlay.classList.add('oec-overlay--open');
    fitToViewport();
    renderSaved();

    setTimeout(() => {
      // Sin mensaje nuevo = solo reabrir la conversación guardada
      if (firstMessage) {
        appendMsg('user', firstMessage);
        markTopic(pageTopic);
        setBusy(true);
        fetchReply(firstMessage);
      }
      const input = document.getElementById('oec-overlay-input');
      if (input) input.focus();
    }, 560);
  }

  /* ── Conversación guardada → mensajes en pantalla (sin animación) ── */
  function renderSaved() {
    const list = document.getElementById('oec-overlay-messages');
    if (!list || list.children.length || !saved.length) return;
    saved.forEach(m => {
      if (m.u !== undefined) { appendMsg('user', m.u); return; }
      markTopic(m.p);
      const bubbles = String(m.a || '').split('|||').map(p => p.trim()).filter(Boolean).map(part => {
        const b = createAssistantBubble();
        if (b) b.innerHTML = renderMarkdown(part);
        return b;
      }).filter(Boolean);
      if (m.m && m.m.length) renderMedia(m.m, bubbles);
      addTableThumbs(bubbles, m.t);
      if (m.f && m.f.length) {
        upgradeFormationLinks(bubbles, m.f);
        renderCards(m.f);
      }
      if (m.h) renderHelp(m.h);
    });
    updateEntryPoints();
    scrollBody();
  }

  /* ── Close overlay ───────────────────────────────────────── */
  function closeOverlay() {
    if (!overlayOpen) return;
    overlayOpen = false;

    const overlay = document.getElementById('oec-ai-overlay');
    overlay.classList.remove('oec-overlay--open');

    setTimeout(() => {
      overlay.classList.remove('oec-overlay--active');
      fitToViewport();
      document.body.classList.remove('oec-chat-open');
      const messages = document.getElementById('oec-overlay-messages');
      if (messages) messages.innerHTML = '';
      const hi = document.getElementById('oec-ai-header-input');
      if (hi) hi.focus();
    }, 580);
  }

  /* ── Markdown renderer ───────────────────────────────────── */
  function renderMarkdown(raw, streaming = false) {
    // 0. Claves de enlace → URL; mientras se escribe, no mostrar un enlace a medio llegar
    raw = resolveLinks(raw);
    if (streaming) raw = raw.replace(/\[[^\]\n]*(\]\([^)\n]*)?$/, '');
    // 1. Escape HTML
    let html = raw
      .replace(/&/g, '&amp;')
      .replace(/</g, '&lt;')
      .replace(/>/g, '&gt;');
    // 2. Markdown images — skip during streaming to avoid layout jumps when image loads
    html = html.replace(/!\[([^\]]*)\]\(([^)]+)\)/g, (_, alt, src) => {
      if (streaming) return '';
      const caption = alt.trim()
        ? `<span class="oec-md-img-caption">${alt}</span>`
        : '';
      return `<figure class="oec-md-figure"><img src="${src}" alt="${alt}" class="oec-md-img" loading="lazy">${caption}</figure>`;
    });
    // 2a. Fotos seguidas → una fila propia, debajo del texto (no pegadas a la
    //     línea). Se comen los saltos de línea de alrededor para no dejar <br> sueltos.
    html = html.replace(
      /[ \t]*\n*((?:<figure class="oec-md-figure">.*?<\/figure>\s*)+)\n*/g,
      (_, figs) => '<div class="oec-md-gallery">' + figs.replace(/\s+(?=<figure)|\s+$/g, '') + '</div>'
    );
    // 3. Markdown links [text](url)
    //    Los de la sección de artículos del sitio abren en la misma pestaña.
    html = html.replace(
      /\[([^\]]+)\]\(([^)]+)\)/g,
      (_, label, url) => isArticlesUrl(url)
        ? '<a href="' + url + '" class="oec-md-link">' + label + '</a>'
        : '<a href="' + url + '" class="oec-md-link" target="_blank" rel="noopener noreferrer">' + label + '</a>'
    );
    // 2b. Auto-link bare https:// URLs not already inside an <a> tag
    html = html.replace(
      /(?<![="'])(https?:\/\/[^\s<"']+)/g,
      '<a href="$1" class="oec-md-link" target="_blank" rel="noopener noreferrer">$1</a>'
    );
    // 3. Block: headings
    html = html
      .replace(/^### (.+)$/gm, '<strong class="oec-md-h3">$1</strong>')
      .replace(/^## (.+)$/gm,  '<strong class="oec-md-h2">$1</strong>')
      .replace(/^# (.+)$/gm,   '<strong class="oec-md-h1">$1</strong>');
    // 4. Block: HR
    html = html.replace(/^---+$/gm, '<hr class="oec-md-hr">');
    // 5. Block: numbered list
    html = html.replace(/^(\d+)\. (.+)$/gm,
      '<span class="oec-md-ol"><em class="oec-md-num">$1.</em>$2</span>');
    // 6. Block: bullet list
    html = html.replace(/^[*-] (.+)$/gm,
      '<span class="oec-md-li"><span class="oec-md-li__dot" aria-hidden="true"></span>$1</span>');
    // 7. Inline: bold & italic
    html = html
      .replace(/\*\*(.+?)\*\*/g, '<strong>$1</strong>')
      .replace(/\*(.+?)\*/g,     '<em>$1</em>');
    // 7b. Tablas (comparaciones): líneas seguidas que empiezan con "|" y tienen la
    //     fila separadora "|---|". Mientras se escribe, la fila a medio llegar y una
    //     tabla sin separadora todavía no se muestran (serían barras sueltas).
    if (streaming) html = html.replace(/(^|\n)\|[^\n]*$/, '$1');
    html = html.replace(/(^|\n)((?:\|[^\n]*(?:\n|$))+)/g, (all, pre, block) => {
      const rows = block.replace(/\n$/, '').split('\n');
      if (rows.length < 2 || !/^\|?\s*:?-{2,}/.test(rows[1])) return streaming ? pre : all;
      const cells = r => r.trim().replace(/^\||\|$/g, '').split('|').map(c => c.trim().replace(/&lt;br\s*\/?&gt;/gi, '<br>'));
      const head = cells(rows[0]).map((c, i) => '<th' + (i ? '' : ' class="oec-md-table__corner"') + '>' + (c === '—' ? '' : c) + '</th>').join('');
      const body = rows.slice(2).map(r => '<tr>' + cells(r).map((c, i) => i ? '<td>' + c + '</td>' : '<th scope="row">' + c + '</th>').join('') + '</tr>').join('');
      return pre + '<div class="oec-md-table-wrap"><table class="oec-md-table"><thead><tr>' + head + '</tr></thead><tbody>' + body + '</tbody></table></div>' + (/\n$/.test(block) ? '\n' : '');
    });
    html = html.replace(/(<\/table><\/div>)\n/g, '$1');
    // 7c. Collapse \n between consecutive list items so they don't get a <br> between them
    html = html.replace(/<\/span>\n(<span class="oec-md-(?:li|ol)")/g, '</span>$1');
    // 8. Line breaks
    return html.replace(/\n/g, '<br>');
  }

  /* ── Create an assistant bubble in the messages list ────── */
  function createAssistantBubble() {
    const list = document.getElementById('oec-overlay-messages');
    if (!list) return null;
    const wrap   = document.createElement('div');
    wrap.className = 'oec-msg-row oec-msg-row--assistant';
    const bubble = document.createElement('div');
    bubble.className = 'oec-msg oec-msg--assistant';
    wrap.appendChild(bubble);
    list.appendChild(wrap);
    scrollBody();
    return bubble;
  }

  /* ── Message rendering ───────────────────────────────────── */
  function appendMsg(role, text) {
    const list = document.getElementById('oec-overlay-messages');
    if (!list) return;

    const wrap = document.createElement('div');
    wrap.className = 'oec-msg-row oec-msg-row--' + role;

    const bubble = document.createElement('div');
    bubble.className = 'oec-msg oec-msg--' + role;
    bubble.innerHTML = renderMarkdown(text);

    wrap.appendChild(bubble);
    list.appendChild(wrap);
    scrollBody();
  }

  /* Formación de otra comunidad (swimming.science…): logo redondo + ícono
     de enlace externo, y el link se abre en otra pestaña. */
  function communityBadge(f) {
    if (!f.external) return '';
    return '<span class="oec-community oec-community--chat" title="Formación de ' + escAttr(f.community) + '">'
      + (f.logo ? '<img class="oec-community__logo" src="' + escAttr(f.logo) + '" alt="" width="16" height="16" loading="lazy">' : '')
      + '<span class="oec-community__name">' + escText(f.community) + '</span>'
      + '<i class="bi bi-box-arrow-up-right" aria-hidden="true"></i></span>';
  }
  function markExternal(a, f) {
    if (!f.external) return;
    a.target = '_blank';
    a.rel    = 'noopener';
  }

  /* ── Imágenes que acompañan una respuesta (las elige el servidor): fotos de los
     docentes nombrados, logos de avales y muestra del certificado. Misma galería
     que las imágenes del texto (.oec-md-gallery), en una burbuja propia. ── */
  function renderMedia(items, bubbles) {
    // Cada imagen va dentro de la burbuja que nombra al docente o al aval ("at" lo
    // calcula el servidor); si esa burbuja no está, en una burbuja propia al final.
    const groups = new Map();
    items.forEach(x => {
      if (!x || !/^https?:\/\//.test(x.src)) return;
      const host = (bubbles && Number.isInteger(x.at) && bubbles[x.at]) || null;
      if (!groups.has(host)) groups.set(host, []);
      groups.get(host).push(x);
    });
    groups.forEach((list, host) => {
      const bubble = host || createAssistantBubble();
      if (!bubble) return;
      if (!host) bubble.classList.add('oec-msg--media');
      const gallery = document.createElement('div');
      gallery.className = 'oec-md-gallery oec-md-gallery--site';
      list.forEach(x => {
        const fig = document.createElement('figure');
        fig.className = 'oec-md-figure' + (x.kind === 'logo' ? ' oec-md-figure--logo' : x.kind === 'cert' ? ' oec-md-figure--cert' : '');
        const img = document.createElement('img');
        img.className = 'oec-md-img';
        img.src = x.src;
        img.alt = x.name || '';
        img.addEventListener('load', scrollBody);
        const cap = document.createElement('figcaption');
        cap.className = 'oec-md-img-caption';
        cap.textContent = x.name || '';
        fig.append(img, cap);
        gallery.appendChild(fig);
      });
      bubble.appendChild(gallery);
    });
    scrollBody();
  }

  /* ── Imagen de ayuda (p. ej. dónde va el código de descuento) ──
     La manda el servidor en el evento final; versión de celular o de
     escritorio según la pantalla. Al tocarla se abre en grande. */
  function renderHelp(help) {
    const list = document.getElementById('oec-overlay-messages');
    if (!list || !help || !help.desktop) return;
    const mobile = window.matchMedia('(max-width: 767px)').matches && help.mobile;
    const src = mobile ? help.mobile : help.desktop;
    if (!/^https?:\/\//.test(src)) return;
    const row = document.createElement('div');
    row.className = 'oec-msg-row oec-msg-row--assistant';
    const a = document.createElement('a');
    a.className = 'oec-msg-help';
    a.href = src;
    a.target = '_blank';
    a.rel = 'noopener';
    a.style.cssText = 'display:block;width:100%;max-width:' + (mobile ? '340px' : '520px') + ';border-radius:14px;overflow:hidden;line-height:0';
    const img = document.createElement('img');
    img.src = src;
    img.alt = help.alt || '';
    // Sin carga diferida y con el alto reservado: la imagen es lo que se vino a ver
    // y tiene que quedar a la vista apenas termina la respuesta.
    img.style.cssText = 'display:block;width:100%;height:auto;aspect-ratio:' + (mobile ? '400 / 520' : '760 / 430');
    img.addEventListener('load', scrollBody);
    a.appendChild(img);
    row.appendChild(a);
    list.appendChild(row);
    scrollBody();
  }

  /* ── Course cards ────────────────────────────────────────── */
  function renderCards(formations) {
    if (!formations || formations.length === 0) return;
    const list = document.getElementById('oec-overlay-messages');
    if (!list) return;

    // Wrap in an assistant row so cards sit inside the conversation flow
    const row = document.createElement('div');
    row.className = 'oec-msg-row oec-msg-row--assistant';

    const wrap = document.createElement('div');
    wrap.className = 'oec-course-cards';

    formations.forEach(f => {
      const card = document.createElement('a');
      card.href = f.path || f.url || '#';
      card.className = 'oec-course-card';
      card.dataset.id = f.id || '';
      card.setAttribute('aria-label', (f.title || '') + (f.external ? ' (' + f.community + ', se abre en otra pestaña)' : ''));
      markExternal(card, f);

      const imgHtml = f.image
        ? `<img src="${escAttr(f.image)}" class="oec-course-card__img" alt="" loading="lazy">`
        : `<div class="oec-course-card__img oec-course-card__img--empty"></div>`;

      card.innerHTML = `
        ${imgHtml}
        <div class="oec-course-card__body">
          <span class="oec-course-card__type">${escText(f.type || '')}</span>
          <strong class="oec-course-card__title">${escText(f.title || '')}</strong>
          <span class="oec-course-card__org">${escText(f.org || '')}</span>
          ${communityBadge(f)}
        </div>
        <svg class="oec-course-card__arrow" width="14" height="14" viewBox="0 0 24 24"
             fill="none" stroke="currentColor" stroke-width="2"
             stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
          <polyline points="9 18 15 12 9 6"/>
        </svg>
      `;

      wrap.appendChild(card);
    });

    row.appendChild(wrap);
    list.appendChild(row);
    scrollBody();
  }

  /* ── Typing indicator ────────────────────────────────────── */
  function showTyping() {
    const list = document.getElementById('oec-overlay-messages');
    if (!list || document.getElementById('oec-typing')) return;
    const row = document.createElement('div');
    row.className = 'oec-msg-row oec-msg-row--assistant';
    row.innerHTML = '<div id="oec-typing" class="oec-msg oec-msg--assistant oec-typing">'
                  + '<span></span><span></span><span></span>'
                  + '<em class="oec-typing-status" hidden></em></div>';
    list.appendChild(row);
    scrollBody();
  }

  function hideTyping() {
    document.getElementById('oec-typing')?.closest('.oec-msg-row')?.remove();
  }

  function updateTypingStatus(text) {
    const el     = document.getElementById('oec-typing');
    if (!el) return;
    const status = el.querySelector('.oec-typing-status');
    if (!status) return;

    // Si llegan varios estados seguidos, gana el último (sin fundidos viejos pendientes)
    const swapping = !!status._swapTimer;
    clearTimeout(status._swapTimer);
    status._swapTimer = null;
    status._nextText  = text;

    const show = () => {
      status._swapTimer = null;
      status.textContent = status._nextText;
      status.hidden = false;
      requestAnimationFrame(() => status.classList.add('oec-typing-status--in'));
    };

    if (swapping || status.classList.contains('oec-typing-status--in')) {
      status.classList.remove('oec-typing-status--in');
      status._swapTimer = setTimeout(show, 220);
    } else {
      show();
    }
  }

  function setBusy(state) {
    busy = state;
    const send  = document.getElementById('oec-overlay-send');
    const input = document.getElementById('oec-overlay-input');
    if (send)  send.disabled  = state || !(input?.value.trim());
    if (input) input.disabled = state;
    if (state) showTyping(); else hideTyping();
  }

  /* ── Upgrade plain formation URLs to inline cards ───────── */
  function upgradeFormationLinks(bubbles, formations) {
    if (!formations || !formations.length || !bubbles.length) return;
    bubbles.forEach(function (bubble) {
      bubble.querySelectorAll('a.oec-md-link').forEach(function (link) {
        if (link.closest('.oec-md-table')) return; // en una tabla queda el enlace (con su foto: addTableThumbs)
        const href = (link.getAttribute('href') || '').trim();
        const f = formations.find(function (f) { return f.url && f.url.trim() === href; });
        if (!f) return;
        const card = document.createElement('a');
        card.href      = f.path || f.url;
        card.className = 'oec-inline-card';
        card.dataset.id = f.id || '';
        markExternal(card, f);
        card.innerHTML = '<strong class="oec-inline-card__title">' + escText(f.title) + '</strong>'
                       + '<span class="oec-inline-card__meta">'
                       + escText(f.type || '')
                       + (f.org ? ' · ' + escText(f.org) : '')
                       + '</span>'
                       + communityBadge(f);
        link.replaceWith(card);
      });
    });
  }

  /* Comparación en tabla: cada formación del encabezado lleva su foto chiquita
     arriba del título, para asociar uno con otra. Las fotos las manda el servidor
     (también la de la formación de la ficha, que no tiene tarjeta). */
  function addTableThumbs(bubbles, thumbs) {
    if (!thumbs || !thumbs.length) return;
    bubbles.forEach(function (bubble) {
      bubble.querySelectorAll('.oec-md-table thead a.oec-md-link').forEach(function (link) {
        const href = (link.getAttribute('href') || '').trim();
        // Por el ID de la formación: la IA a veces arma la URL de otra forma.
        const f = thumbs.find(function (t) { return t.id ? href.indexOf(t.id) !== -1 : t.url && t.url.trim() === href; });
        if (!f) return;
        link.href = f.path || f.url;
        if (f.external) { link.target = '_blank'; link.rel = 'noopener'; }
        else { link.removeAttribute('target'); link.removeAttribute('rel'); }
        if (f.image && !link.querySelector('img')) {
          link.classList.add('oec-md-table__formation');
          link.insertAdjacentHTML('afterbegin', '<img src="' + escAttr(f.image) + '" class="oec-md-table__img" alt="" loading="lazy">');
        }
      });
    });
  }

  /* ── Fetch AI reply via SSE streaming ───────────────────── */
  // Estados locales mientras se espera: si un proxy bufferiza el stream, los
  // estados del servidor llegan junto con el texto y nunca llegarían a verse.
  const LOCAL_STATUSES = [
    'Analizando tu consulta...',
    'Revisando el catálogo de formaciones...',
    'Buscando las opciones que mejor se ajustan...',
    'Preparando la respuesta...',
  ];

  async function fetchReply(message) {
    lastQuestion = message;
    let fullText   = '';   // complete reply text for history
    let bubText    = '';   // text for the current bubble only
    let bubble     = null;
    let allBubbles = [];   // track every bubble for post-stream URL upgrade
    let started    = false;
    let pending    = '';   // texto recibido que aún no se tipeó
    let streamEnded = false;
    let doneData   = null;

    let statusIdx = 0;
    updateTypingStatus(LOCAL_STATUSES[0]);
    let statusTimer = setInterval(() => {
      if (statusIdx < LOCAL_STATUSES.length - 1) updateTypingStatus(LOCAL_STATUSES[++statusIdx]);
    }, 1800);
    const stopLocalStatus = () => { clearInterval(statusTimer); statusTimer = null; };

    // Pinta un fragmento de texto: separa burbujas por ||| y muestra el cursor
    function renderChunk(chunk) {
      fullText += chunk;
      bubText  += chunk;

      if (!started) {
        started = true;
        stopLocalStatus();
        hideTyping();
        bubble = createAssistantBubble();
        allBubbles.push(bubble);
      }

      while (bubText.includes('|||')) {
        const sepIdx = bubText.indexOf('|||');
        const before = bubText.slice(0, sepIdx).trim();
        bubText      = bubText.slice(sepIdx + 3).trimStart();

        if (bubble) {
          try { bubble.innerHTML = renderMarkdown(before); }
          catch (_) { bubble.textContent = before; }
        }
        bubble = createAssistantBubble();
        allBubbles.push(bubble);
      }

      // No pintar un "|" suelto que puede ser el comienzo de un separador
      const visible = bubText.replace(/\|{1,2}$/, '');
      if (bubble) {
        try {
          bubble.innerHTML = renderMarkdown(visible, true) +
            '<span class="oec-cursor" aria-hidden="true">▌</span>';
        } catch (_) {
          bubble.textContent = visible;
        }
        scrollBody();
      }
    }

    // Efecto de tipeo a ritmo constante, independiente de cómo llegue la red:
    // ~2 caracteres cada 16 ms, acelerando si se acumula texto pendiente.
    // Con la pestaña oculta los timers se frenan: ahí se vuelca todo junto.
    const typed = new Promise(resolve => {
      (function step() {
        if (pending) {
          let n = document.hidden ? pending.length : Math.max(2, Math.ceil(pending.length / 40));
          if (/[\uD800-\uDBFF]/.test(pending.charAt(n - 1))) n++; // no cortar emojis
          renderChunk(pending.slice(0, n));
          pending = pending.slice(n);
        }
        if (pending || !streamEnded) setTimeout(step, 16);
        else resolve();
      })();
    });

    try {
      // Sin país todavía (mensaje enviado apenas cargó la página): se espera la
      // detección un momento, para no responder sin precios.
      if (!country) await Promise.race([detectLocation(), new Promise(r => setTimeout(r, 1500))]);
      const req = {
        method:  'POST',
        // Sin X-WP-Nonce: la página puede venir de la caché de Cloudflare con un
        // nonce vencido y la REST API respondería 403 (las rutas son públicas).
        headers: { 'Content-Type': 'application/json' },
        body:    JSON.stringify({
          message, history, country, currency, mentioned_ids: mentionedFormationIds,
          cid, turn: saved.filter(m => m.u !== undefined).length, page: location.pathname,
          context: pageContext,
          region: window.oecRegion ? 1 : 0, // este navegador tiene el selector de país y moneda
          credits: storedCredits(),          // email y saldo de créditos, si ya se identificó en el sitio
          launch: launchNext ? 1 : 0,
          site: cfg.site || '',              // chat de journey.oe.center (si el sitio lo usa): qué comunidad es
          pt: personMark(),                  // marca de la persona si llegó por un enlace nuestro (Lead Journey)
          stream: 1,
        }),
      };
      launchNext = false;
      let res = await fetch(streamEndpoint, req);
      // Si una regla del servidor intercepta la ruta exacta y da 404, la misma
      // ruta con "/" final la atiende WordPress directamente.
      if (res.status === 404) res = await fetch(streamEndpoint.replace(/\/?$/, '/'), req);

      if (!res.ok || !res.body) throw new Error('stream_unavailable');

      const reader  = res.body.getReader();
      const decoder = new TextDecoder();
      let sseBuf    = '';

      while (true) {
        const { done, value } = await reader.read();
        if (done) break;

        sseBuf += decoder.decode(value, { stream: true });

        const lines = sseBuf.split('\n');
        sseBuf = lines.pop();
        let liveStatus = null;

        for (const line of lines) {
          if (!line.startsWith('data: ')) continue;
          let data;
          try { data = JSON.parse(line.slice(6)); } catch { continue; }

          /* ── status update ── */
          if (data.status !== undefined) {
            liveStatus = data.status;
          }

          /* ── text chunk → cola de tipeo ── */
          if (data.t !== undefined) {
            pending += data.t;
          }

          /* ── stream complete ── */
          if (data.done !== undefined) {
            doneData = data;
          }

          /* ── error event ── */
          if (data.message !== undefined && !data.done) {
            stopLocalStatus();
            setBusy(false);
            appendMsg('assistant', data.message);
          }
        }

        // El estado del servidor solo se muestra si llegó en vivo: si vino en
        // la misma lectura que el texto, el stream está bufferizado y ya pasó.
        if (liveStatus && !started && !pending) {
          stopLocalStatus();
          updateTypingStatus(liveStatus);
        }
      }
    } catch (_) {
      if (!started && !pending) {
        stopLocalStatus();
        setBusy(false);
        appendMsg('assistant', 'Ocurrió un error de conexión. Por favor, intentá de nuevo.');
      }
    }

    streamEnded = true;
    await typed;
    stopLocalStatus();

    if (busy) setBusy(false);

    // Just remove the cursor — no rerender, bubbles already split
    if (bubble) {
      try { bubble.innerHTML = renderMarkdown(bubText.trim()); }
      catch (_) { bubble.textContent = bubText.trim(); }
      scrollBody();
    }

    // Guard: if stream ended without a 'done' event
    if (!doneData) return;

    // Fotos de docentes, logos de avales y muestra del certificado: cada imagen una
    // sola vez por conversación. Van pegadas al texto, antes de las tarjetas.
    const shown = new Set();
    saved.forEach(m => (m.m || []).forEach(x => shown.add(x.src)));
    const media = (doneData.media || []).filter(x => x && x.src && !shown.has(x.src) && fullText.indexOf(x.src) === -1);
    if (media.length) renderMedia(media, allBubbles.filter(b => b && b.textContent.trim()));
    addTableThumbs(allBubbles, doneData.thumbs);

    // Upgrade formation URLs inside bubbles to inline cards, then show card strip
    const formations = doneData.formations;
    if (formations && formations.length) {
      formations.forEach(f => {
        const id = String(f.id);
        mentionedFormationIds = [id, ...mentionedFormationIds.filter(x => x !== id)].slice(0, 5);
      });
      upgradeFormationLinks(allBubbles, formations);
      await new Promise(r => setTimeout(r, 300));
      renderCards(formations);
    }

    // La misma imagen no se repite si ya salió en la respuesta anterior
    const lastBot = saved.length ? saved[saved.length - 1] : null;
    if (doneData.help && lastBot && lastBot.h) doneData.help = null;
    if (doneData.help) renderHelp(doneData.help);
    if (doneData.credits) saveCredits(doneData.credits);
    if (doneData.identity && doneData.identity.email) {
      // Email que dio para recibir el brochure: queda identificada en todo el sitio.
      try { localStorage.setItem('userEmail', doneData.identity.email); } catch (_) {}
    }

    // Update conversation history
    // Con los enlaces ya resueltos: en otra página las claves apuntarían a otra cosa
    fullText = resolveLinks(fullText);
    const cleanReply = fullText.replace(/\|\|\|/g, '\n\n').trim();
    history.push({ role: 'user',      content: message,    ctx: ctxKey });
    history.push({ role: 'assistant', content: cleanReply, ctx: ctxKey });
    if (history.length > 20) history = history.slice(-20); // varias páginas: el servidor usa solo las de la actual

    // Guardar para seguirla en otra página
    saved.push({ u: message }, { a: fullText.trim(), f: formations || [], h: doneData.help || null, m: media, t: doneData.thumbs || [], p: { k: pageTopic.k, t: pageTopic.t, u: pageTopic.u } });
    saveConversation();
  }

  /* ── Send from overlay input ─────────────────────────────── */
  function sendOverlayMessage() {
    if (busy) return;
    const input = document.getElementById('oec-overlay-input');
    if (!input) return;
    const msg = input.value.trim();
    if (!msg) return;

    input.value = '';
    input.style.height = 'auto';
    document.getElementById('oec-overlay-send').disabled = true;

    appendMsg('user', msg);
    markTopic(pageTopic);
    setBusy(true);
    fetchReply(msg);
  }

  /* ── Trigger from header input ───────────────────────────── */
  function triggerFromInput(inputEl) {
    const msg = inputEl.value.trim();
    if (busy || (!msg && !hasConversation())) return;
    openWithMorph(msg); // vacío + conversación guardada = reabrirla
  }

  /* ── Abrir el chat desde afuera: globo flotante, botones de las landings y la
     ficha de formación del plugin (cualquier .oec-chat-ia-trigger) ──
     Si ya se venía conversando sobre esta misma página, se reabre esa conversación;
     si no, se envía el saludo (data-msg, por defecto "Hola") y la IA se presenta
     según dónde esté: la formación de la ficha, la temática de la landing o el catálogo. */
  let launchNext = false; // el próximo mensaje lo puso un lanzador, no lo tipeó la persona
  // typed: el texto lo escribió (o lo confirmó) la persona en un campo de la página (globo y "¿Alguna
  // duda?" de la ficha, data-typed="1"): es su primera pregunta. Se manda aunque ya hubiera una
  // conversación sobre esta página, y sin "launch" (la IA responde la pregunta, no presenta la formación).
  function openChat(msg, typed) {
    if (overlayOpen || busy) return;
    const text = String(msg || '').trim();
    if (typed && text && !/^hola$/i.test(text)) {
      launchNext = false;
      openWithMorph(text.slice(0, 1000));
      return;
    }
    const last = saved.length ? saved[saved.length - 1] : null;
    const samePage = last && ((last.p && last.p.k) || 'catalogo') === ctxKey;
    if (samePage) { openWithMorph(''); return; }
    // Un "Hola" a secas (o nada) se cambia por la pregunta de esta página: la manda el
    // servidor en cfg.launch (ficha, landing, home, listado). Otro texto se respeta.
    launchNext = true;
    openWithMorph((!text || /^hola$/i.test(text)) ? (cfg.launch || 'Hola') : text);
  }
  window.oecChat = { open: openChat };
  document.addEventListener('click', (e) => {
    const t = e.target.closest && e.target.closest('.oec-chat-ia-trigger');
    if (!t) return;
    e.preventDefault();
    ensureLocation();
    openChat(t.dataset.msg, t.dataset.typed === '1');
  });

  /* ── Hero "¿Qué quieres aprender?" → tipea el saludo de la página (cfg.launch; en la home,
     "Hola, ¿qué es lo mejor que tiene hoy {sitio}?", el mismo que manda el globo flotante) y abre el chat ── */
  let helloRunning = false;

  function typeInto(inputEl, text, done) {
    let i = 0;
    inputEl.value = '';
    (function next() {
      if (i < text.length) {
        inputEl.value += text.charAt(i++);
        inputEl.dispatchEvent(new Event('input', { bubbles: true }));
        setTimeout(next, 90);
      } else {
        setTimeout(done, 300);
      }
    })();
  }

  // Espera a que la página llegue arriba (el header no es sticky) o 900 ms.
  function scrollToTop(done) {
    if (window.scrollY <= 0) { done(); return; }
    window.scrollTo({ top: 0, behavior: 'smooth' });
    const start = Date.now();
    (function check() {
      if (window.scrollY <= 0 || Date.now() - start > 900) { done(); return; }
      requestAnimationFrame(check);
    })();
  }

  function startHello(text) {
    if (helloRunning || overlayOpen || busy) return;
    helloRunning = true;
    const finish = (inputEl) => typeInto(inputEl, text, () => {
      helloRunning = false;
      triggerFromInput(inputEl);
    });

    // Desktop: el input del header está visible
    const desktop = document.getElementById('oec-ai-header-input');
    if (desktop && desktop.getClientRects().length) {
      desktop.scrollIntoView({ behavior: 'smooth', block: 'center' });
      desktop.focus();
      finish(desktop);
      return;
    }

    // Mobile: subir, desplegar el input mobile y recién ahí tipear
    const bar    = document.getElementById('header-search-mobile');
    const toggle = document.getElementById('search-toggle');
    const mobile = document.getElementById('oec-ai-mobile-input');
    if (!bar || !mobile) { helloRunning = false; return; }
    scrollToTop(() => {
      if (bar.hidden && toggle) toggle.click();
      setTimeout(() => { mobile.focus(); finish(mobile); }, 250);
    });
  }

  /* ── Event wiring ────────────────────────────────────────── */
  function wireEvents() {
    document.addEventListener('keydown', (e) => {
      const id = e.target?.id;
      if ((id === 'oec-ai-header-input' || id === 'oec-ai-mobile-input') && e.key === 'Enter') {
        e.preventDefault();
        triggerFromInput(e.target);
        return;
      }
      if (id === 'oec-overlay-input' && e.key === 'Enter' && !e.shiftKey) {
        e.preventDefault();
        sendOverlayMessage();
        return;
      }
      if (e.key === 'Escape' && overlayOpen) {
        closeOverlay();
      }
    });

    document.addEventListener('click', (e) => {
      const hero = e.target.closest('#oec-ai-hero-trigger');
      if (hero) {
        const t = hero.dataset.aiText || '';
        startHello((!t || /^hola$/i.test(t)) ? (cfg.launch || 'Hola') : t);
        return;
      }
      if (e.target.closest('#oec-ai-header-send')) {
        const input = document.getElementById('oec-ai-header-input');
        if (input) triggerFromInput(input);
        return;
      }
      if (e.target.closest('#oec-ai-mobile-send')) {
        const input = document.getElementById('oec-ai-mobile-input');
        if (input) triggerFromInput(input);
        return;
      }
      if (e.target.closest('#oec-overlay-close') || e.target.closest('#oec-overlay-logo-close')) { closeOverlay(); return; }
      if (e.target.closest('#oec-overlay-send'))  { sendOverlayMessage(); return; }
      if (e.target.closest('#oec-overlay-new'))   { if (!busy) resetConversation(); return; }
      const card = e.target.closest('.oec-course-card[data-id], .oec-inline-card[data-id]');
      if (card) { trackClick(card.dataset.id); return; }
      // Enlaces de la respuesta: inscribirse (checkout) y WhatsApp.
      const a = e.target.closest('#oec-overlay-messages a[href]');
      if (a) {
        const base = (u) => { try { const x = new URL(u, location.href); return x.origin + x.pathname; } catch (_) { return ''; } };
        const href = base(a.href);
        if (chatLinks.INSCRIPCION && href === base(chatLinks.INSCRIPCION)) trackClick('INSCRIPCION');
        else if ((cfg.waHandoff && href === base(cfg.waHandoff)) || /^https:\/\/(wa\.me|api\.whatsapp\.com)\//.test(a.href)) trackClick('WHATSAPP');
      }
    });

    document.addEventListener('input', (e) => {
      const id = e.target?.id;
      if (id === 'oec-ai-header-input' || id === 'oec-ai-mobile-input') {
        ensureLocation();
        const hasText = !!e.target.value.trim() || hasConversation();
        if (id === 'oec-ai-header-input') {
          const btn = document.getElementById('oec-ai-header-send');
          if (btn) btn.disabled = !hasText;
        } else {
          const btn = document.getElementById('oec-ai-mobile-send');
          if (btn) btn.disabled = !hasText;
        }
        return;
      }
      if (id === 'oec-overlay-input') { ensureLocation(); }
      if (id === 'oec-overlay-input') {
        const el  = e.target;
        const btn = document.getElementById('oec-overlay-send');
        el.style.height = 'auto';
        el.style.height = Math.min(el.scrollHeight, 160) + 'px';
        if (btn) btn.disabled = busy || !el.value.trim();
      }
    });

    // Mobile search toggle → focus mobile AI input
    document.addEventListener('click', (e) => {
      if (e.target.closest('#search-toggle')) {
        const mobileBar = document.getElementById('header-search-mobile');
        if (mobileBar && !mobileBar.hidden) {
          setTimeout(() => {
            const inp = document.getElementById('oec-ai-mobile-input');
            if (inp) inp.focus();
          }, 50);
        }
      }
    });
  }

  /* ── Init ────────────────────────────────────────────────── */
  function init() {
    loadConversation();
    buildOverlay();
    wireEvents();
    updateEntryPoints();
    try {
      if (sessionStorage.getItem('oec_chat_reopen')) {
        sessionStorage.removeItem('oec_chat_reopen');
        // Solo si la página se recargó por el cambio de país o moneda
        if (hasConversation() && /[?&]country=/.test(location.search)) openWithMorph();
      }
    } catch (_) {}
    if (window.visualViewport) {
      window.visualViewport.addEventListener('resize', fitToViewport);
      window.visualViewport.addEventListener('scroll', fitToViewport);
    }
  }

  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', init);
  } else {
    init();
  }
})();
