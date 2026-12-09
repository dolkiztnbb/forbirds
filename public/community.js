import { t, locale } from '/i18n.js';

export function communityUI({ api, post, viewer, restricted, presentation, settings = () => ({}) }) {
  const staff = () => !presentation() && !viewer()?.is_banned && ['admin', 'moderator'].includes(viewer()?.role);
  const el = (tag, text, cls) => { const n = document.createElement(tag); if (text != null) n.textContent = text; if (cls) n.className = cls; return n; };
  const a = (text, url) => { const n = el('a', text); n.href = url; return n; };
  const date = value => new Date(typeof value === 'number' ? value * 1000 : value).toLocaleString(locale());
  const errorText = error => error?.message || t('Не удалось связаться с сервером. Проверьте соединение и повторите запрос.');
  const btn = (text, run, cls) => { const n = el('button', text, cls); n.type = 'button'; n.addEventListener('click', async () => { try { await run(n); } catch (e) { showError(n.parentNode, e); } }); return n; };
  function showError(parent, error) { let n = parent.querySelector(':scope > .community-error'); if (!n) { n = el('p', '', 'community-error'); n.setAttribute('role', 'alert'); parent.append(n); } n.textContent = errorText(error); }
  const statusNames = () => ({ open: t('Новая'), in_progress: t('В работе'), resolved: t('Решена'), dismissed: t('Отклонена') });
  const categoryNames = () => ({ spam: t('Спам'), abuse: t('Оскорбления'), threats: t('Угрозы'), illegal: t('Незаконный контент'), privacy: t('Личные данные'), other: t('Другое') });
  const targetNames = () => ({ post: t('Пост'), user: t('Профиль пользователя'), message: t('Личное сообщение') });
  function select(options, value) { const n = el('select'); for (const [id, text] of Object.entries(options)) { const o = el('option', text); o.value = id; n.append(o); } n.value = value; return n; }
  function field(label, input) { const n = el('label', label); input.setAttribute('aria-label', label); n.append(input); return n; }
  function input(value = '', type = 'text') { const n = el('input'); n.type = type; n.value = value; return n; }
  const textArea = (max, rows = 4) => { const n = el('textarea'); n.maxLength = max; n.rows = rows; return n; };
  function badge(text) { return el('span', text, 'community-badge'); }
  function empty(parent, text) { parent.replaceChildren(el('p', text, 'community-empty')); }
  function pageNav(data, params) {
    const n = el('nav', null, 'pagination'); n.setAttribute('aria-label', t('Страницы'));
    const page = (label, number) => { const q = new URLSearchParams(params); q.set('page', number); return a(label, '/community.html?' + q); };
    if (data.page > 1) n.append(page(t('← Назад'), data.page - 1));
    n.append(el('span', t('Страница {page}', { page: data.page })));
    if (data.has_more) n.append(page(t('Далее →'), data.page + 1));
    return n;
  }
  function dialog(title) {
    const focused = document.activeElement, d = el('dialog', null, 'community-dialog');
    const heading = el('h2', title); heading.id = 'community-dialog-title'; d.setAttribute('aria-labelledby', heading.id);
    const close = btn(t('Отмена'), async () => d.close());
    d.append(heading); d.addEventListener('close', () => { d.remove(); if (focused?.isConnected) focused.focus(); }, { once: true });
    document.body.append(d); return { d, close };
  }
  function reportButton(type, id) {
    const b = btn(t('Пожаловаться'), async () => {
      if (!viewer() || presentation()) return;
      const { d, close } = dialog(t('Отправить жалобу'));
      const form = el('form', null, 'community-form');
      const category = select(categoryNames(), 'spam'), description = textArea(settings().report_body_max);
      description.required = true; description.minLength = 10;
      form.append(field(t('Причина жалобы'), category), field(t('Опишите нарушение (10–{max} байт)', { max: settings().report_body_max }), description));
      const consent = input('', 'checkbox');
      if (type === 'message') form.append(field(t('Передать модераторам только это личное сообщение. Остальная переписка останется закрытой.'), consent));
      consent.required = type === 'message';
      const submit = el('button', t('Отправить жалобу')); submit.type = 'submit';
      const result = el('p'); result.setAttribute('role', 'status');
      const actions = el('div', null, 'community-actions'); actions.append(close, submit); form.append(result, actions); d.append(form);
      form.addEventListener('submit', async event => {
        event.preventDefault(); submit.disabled = true; result.textContent = '';
        try {
          const data = await post('/reports', { target_type: type, target_id: Number(id), category: category.value, description: description.value, share_message: consent.checked });
          form.replaceChildren(el('p', t('Жалоба отправлена. Спасибо за помощь.')), a(t('Открыть мою жалобу'), '/community.html?view=my-reports&report=' + data.id), close);
        } catch (e) { result.textContent = errorText(e); } finally { submit.disabled = restricted(); }
      });
      d.showModal(); category.focus();
    }, 'report-button');
    b.disabled = !viewer() || restricted() || presentation(); return b;
  }
  function profileActions(user) {
    const n = el('div', null, 'community-actions');
    if (!viewer() || presentation() || Number(user.id) === Number(viewer().id)) return n;
    const write = a(t('Написать сообщение'), '/community.html?view=messages&to=' + user.id); write.className = 'community-primary-link';
    if (!user.is_banned && !restricted()) n.append(write);
    n.append(reportButton('user', user.id)); return n;
  }
  function navigation() {
    const nav = document.querySelector('.site-nav'); if (!nav) return;
    // Rebuild viewer-specific links when an SSE reset changes permissions.
    nav.querySelectorAll('#inbox-link, #my-reports-link, #reports-link').forEach(link => link.remove());
    if (!document.querySelector('#people-link')) {
      nav.append(a(t('Пользователи'), '/community.html?view=people')); nav.lastChild.id = 'people-link';
    }
    if (!viewer() || presentation()) return;
    const inbox = a(t('Личные сообщения'), '/community.html?view=messages'); inbox.id = 'inbox-link'; nav.append(inbox);
    const mine = a(t('Мои жалобы'), '/community.html?view=my-reports'); mine.id = 'my-reports-link'; nav.append(mine);
    if (staff()) { const reports = a(t('Жалобы'), '/community.html?view=reports'); reports.id = 'reports-link'; nav.append(reports); }
    api('/community/state').then(updateBadge).catch(() => {});
  }
  function updateBadge(state) {
    const inbox = document.querySelector('#inbox-link'); if (inbox) inbox.textContent = t('Личные сообщения') + (state.unread_count ? ' (' + state.unread_count + ')' : '');
    const reports = document.querySelector('#reports-link'); if (reports) reports.textContent = t('Жалобы') + (state.pending_reports ? ' (' + state.pending_reports + ')' : '');
  }
  async function directory(root, params) {
    const form = el('form', null, 'people-search community-form'); form.action = '/community.html'; form.method = 'get';
    const hidden = input('people', 'hidden'); hidden.name = 'view';
    const search = input(params.get('q') || '', 'search'); search.name = 'q'; search.maxLength = 64; search.placeholder = t('Имя пользователя');
    const sort = select({ newest: t('Недавно зарегистрировались'), posts: t('Больше всего постов'), name: t('По имени') }, params.get('sort') || 'newest'); sort.name = 'sort';
    const submit = el('button', t('Найти пользователей')); submit.type = 'submit';
    form.append(hidden, field(t('Поиск по людям'), search), field(t('Сортировка'), sort), submit);
    root.append(el('p', t('Все пользователи форума. В статистике учитываются только публичные опубликованные посты.'), 'community-intro'), form);
    const q = new URLSearchParams({ q: search.value, sort: sort.value, page: params.get('page') || '1', limit: '20' });
    const data = await api('/users?' + q), grid = el('div', null, 'people-grid');
    for (const user of data.items) {
      const card = el('article', null, 'person-card');
      const avatar = el('img'); avatar.src = user.avatar_url; avatar.alt = ''; avatar.loading = 'lazy'; avatar.width = 64; avatar.height = 64;
      const info = el('div'); info.append(a(user.username, '/profile.html?id=' + user.id), el('p', t('С нами с {date}', { date: date(user.created_at) })), badge(t('Постов: {count}', { count: user.post_count })));
      if (user.is_banned) info.append(badge(t('Аккаунт заблокирован.')));
      card.append(avatar, info, profileActions(user)); grid.append(card);
    }
    if (!data.items.length) empty(grid, t('Пользователи не найдены.'));
    root.append(grid, pageNav(data, params));
  }
  async function messages(root, params, live) {
    const state = await api('/community/state'); updateBadge(state);
    root.append(el('p', t('Переписка доставляется без премодерации. Доступ есть только у участников; по жалобе персонал увидит лишь приложенное сообщение. Сквозного шифрования нет.'), 'community-intro'));
    const toolbar = el('div', null, 'community-actions');
    toolbar.append(a(t('Входящие'), '/community.html?view=messages'), a(t('Архив'), '/community.html?view=messages&archived=1'), a(t('Новый диалог'), '/community.html?view=people'));
    const messageSettings = btn(state.dm_enabled ? t('Отключить входящие сообщения') : t('Включить входящие сообщения'), async b => {
      b.disabled = true; try { const next = await post('/me/messages/settings', { enabled: !state.dm_enabled }); state.dm_enabled = next.enabled; b.textContent = state.dm_enabled ? t('Отключить входящие сообщения') : t('Включить входящие сообщения'); } finally { b.disabled = restricted(); }
    }); messageSettings.disabled = restricted(); toolbar.append(messageSettings); root.append(toolbar);
    const layout = el('div', null, 'inbox-layout'), sidebar = el('aside', null, 'inbox-list'), pane = el('section', null, 'conversation-pane');
    sidebar.setAttribute('aria-label', t('Диалоги')); pane.setAttribute('aria-label', t('Переписка')); layout.append(sidebar, pane); root.append(layout);
    let active = Number(params.get('conversation') || 0), data = null, busy = false, before = null;
    const loaded = new Map(); let history, earlier, composer, result, send, body, heading, archive, block;
    async function list() {
      const q = new URLSearchParams({ archived: params.get('archived') || '0', page: params.get('page') || '1', limit: '20' });
      const rows = await api('/conversations?' + q); sidebar.replaceChildren();
      for (const item of rows.items) {
        const entry = a('', '/community.html?view=messages&conversation=' + item.id + (params.get('archived') === '1' ? '&archived=1' : '')); entry.className = 'conversation-item';
        if (Number(item.id) === active) entry.setAttribute('aria-current', 'page');
        entry.append(el('strong', item.peer.username), el('span', item.last_message?.excerpt || ''), el('small', item.last_message ? date(item.last_message.created_at) : ''));
        if (item.unread_count) entry.append(badge(item.unread_count)); sidebar.append(entry);
      }
      if (!rows.items.length) empty(sidebar, t('Диалогов пока нет. Найдите собеседника в каталоге пользователей.'));
      sidebar.append(pageNav(rows, params));
    }
    async function read() {
      if (!active || !loaded.size || document.hidden || restricted()) return;
      const last = Math.max(...loaded.keys());
      await post('/conversations/' + active + '/read', { message_id: last });
      const state = await api('/community/state'); updateBadge(state);
    }
    function draw() {
      const atBottom = history.scrollHeight - history.scrollTop - history.clientHeight < 90;
      for (const item of [...loaded.values()].sort((a, b) => a.id - b.id)) {
        let row = history.querySelector('[data-message-id="' + item.id + '"]');
        if (!row) {
          row = el('article', null, 'direct-message' + (Number(item.sender_id) === Number(viewer().id) ? ' own' : '')); row.dataset.messageId = item.id;
          row.append(el('strong', Number(item.sender_id) === Number(viewer().id) ? viewer().username : data.peer.username), el('div', item.body, 'direct-message-body'), el('time', date(item.created_at)));
          if (Number(item.sender_id) !== Number(viewer().id)) row.append(reportButton('message', item.id));
          const next = [...history.children].find(n => Number(n.dataset.messageId) > Number(item.id)); history.insertBefore(row, next || null);
        }
        if (Number(item.sender_id) === Number(viewer().id)) {
          let receipt = row.querySelector('.message-receipt'); if (!receipt) { receipt = el('small', '', 'message-receipt'); row.append(receipt); }
          receipt.textContent = Number(item.id) <= data.peer_read_up_to ? t('Прочитано') : t('Доставлено');
        }
      }
      if (atBottom) history.scrollTop = history.scrollHeight;
    }
    async function refresh() {
      if (!active || busy) return;
      const next = await api('/conversations/' + active); data = next;
      for (const item of next.items) loaded.set(Number(item.id), item);
      draw(); send.disabled = restricted() || !data.can_send;
      archive.textContent = data.archived ? t('Вернуть из архива') : t('В архив');
      if (data.can_send && result.textContent === t('Отправка этому пользователю недоступна.')) result.textContent = '';
      if (!data.can_send) result.textContent = t('Отправка этому пользователю недоступна.');
      block.textContent = data.blocked ? t('Разблокировать собеседника') : t('Заблокировать собеседника');
      await read();
    }
    function compose(recipient) {
      let attempt = null;
      composer = el('form', null, 'message-composer community-form'); body = textArea(settings().dm_body_max, 4); body.required = true;
      body.placeholder = t('Сообщение (до {max} байт). Ctrl+Enter — отправить.', { max: settings().dm_body_max });
      result = el('p'); result.setAttribute('role', 'status'); send = el('button', t('Отправить сообщение')); send.type = 'submit'; send.disabled = restricted() || (data && !data.can_send);
      composer.append(field(t('Текст сообщения'), body), result, send); pane.append(composer);
      window.addEventListener('beforeunload', e => { if (body.value.trim()) { e.preventDefault(); e.returnValue = ''; } });
      body.addEventListener('keydown', e => { if ((e.ctrlKey || e.metaKey) && e.key === 'Enter') { e.preventDefault(); composer.requestSubmit(); } });
      composer.addEventListener('submit', async event => {
        event.preventDefault(); if (busy || restricted()) return; busy = true; send.disabled = true; result.textContent = '';
        try {
          if (!attempt || attempt.body !== body.value) attempt = { body: body.value, key: [...crypto.getRandomValues(new Uint8Array(16))].map(n => n.toString(16).padStart(2, '0')).join('') };
          const response = await post(active ? '/conversations/' + active + '/messages' : '/conversations', { recipient_id: recipient, body: body.value, client_nonce: attempt.key });
          body.value = ''; attempt = null;
          if (!active) { location.href = '/community.html?view=messages&conversation=' + response.conversation_id; return; }
          loaded.set(Number(response.message.id), response.message); draw(); result.textContent = t('Сообщение отправлено.'); await list();
        } catch (e) { result.textContent = errorText(e); }
        finally { busy = false; send.disabled = restricted() || (data && !data.can_send); if (active) { try { await refresh(); } catch (e) { result.textContent = errorText(e); } } }
      });
    }
    await list();
    if (active) {
      data = await api('/conversations/' + active);
      const controls = el('div', null, 'community-actions'); heading = el('h2'); heading.append(a(data.peer.username, '/profile.html?id=' + data.peer.id));
      archive = btn(data.archived ? t('Вернуть из архива') : t('В архив'), async () => { await post('/conversations/' + active + '/archive', { archived: !data.archived }); location.href = '/community.html?view=messages'; });
      block = btn(data.blocked ? t('Разблокировать собеседника') : t('Заблокировать собеседника'), async () => { await post('/me/blocks/' + data.peer.id, { blocked: !data.blocked }); await refresh(); });
      archive.disabled = restricted(); block.disabled = restricted(); controls.append(archive, block); pane.append(heading, controls);
      history = el('div', null, 'message-history'); history.setAttribute('role', 'log'); history.setAttribute('aria-label', t('История сообщений')); history.setAttribute('aria-live', 'polite');
      earlier = btn(t('Более ранние сообщения'), async b => {
        b.disabled = true; const height = history.scrollHeight;
        try { const older = await api('/conversations/' + active + '?before=' + before); for (const item of older.items) loaded.set(Number(item.id), item); before = older.before; b.hidden = !older.has_more; draw(); history.scrollTop += history.scrollHeight - height; }
        finally { b.disabled = false; }
      }); earlier.hidden = !data.has_more; before = data.before;
      pane.append(earlier, history); for (const item of data.items) loaded.set(Number(item.id), item); draw(); compose(data.peer.id); await read();
    } else if (params.has('to')) {
      const peer = await api('/users/' + encodeURIComponent(params.get('to'))); pane.append(el('h2', t('Диалог с {name}', { name: peer.username })));
      compose(peer.id);
    } else {
      empty(pane, t('Выберите диалог слева или найдите нового собеседника.'));
      const blocks = await api('/me/blocks?limit=100');
      if (blocks.items.length) { pane.append(el('h3', t('Заблокированные собеседники'))); for (const u of blocks.items) { const unblock = btn(t('Разблокировать: {name}', { name: u.username }), async b => { await post('/me/blocks/' + u.id, { blocked: false }); b.remove(); }); unblock.disabled = restricted(); pane.append(unblock); } }
    }
    live.refresh = async () => { await list(); if (active) await refresh(); };
  }
  async function reports(root, params, staff) {
    const listUrl = staff ? '/moderation/reports' : '/me/reports';
    const form = el('form', null, 'community-filters'); form.action = '/community.html';
    const hidden = input(staff ? 'reports' : 'my-reports', 'hidden'); hidden.name = 'view';
    const filter = select({ active: t('Активные'), all: t('Все'), ...statusNames() }, params.get('status') || 'active'); filter.name = 'status';
    const submit = el('button', t('Применить')); submit.type = 'submit'; form.append(hidden, field(t('Статус жалобы'), filter), submit); root.append(form);
    if (params.has('report')) {
      const data = await api('/reports/' + encodeURIComponent(params.get('report'))), detail = el('article', null, 'report-detail');
      detail.append(el('h2', t('Жалоба №{id}', { id: data.id })), badge(statusNames()[data.status]), el('p', targetNames()[data.target_type] + ' #' + data.target_id + ' · ' + categoryNames()[data.category]), el('p', data.description));
      if (staff) detail.append(el('p', t('Заявитель: {name}', { name: data.reporter_name })));
      detail.append(el('p', t('Ответственный: {name}', { name: data.assignee_name || '—' })));
      const evidence = el('section', null, 'report-evidence'); evidence.append(el('h3', t('Сохранённый материал')), el('strong', data.snapshot.author || t('Аноним')), el('div', data.snapshot.body, 'direct-message-body'));
      if (data.target_type === 'post') evidence.append(a(t('Открыть пост'), '/post.html?post=' + data.target_id));
      if (data.target_type === 'user') evidence.append(a(t('Открыть профиль'), '/profile.html?id=' + data.target_id));
      detail.append(evidence);
      const timeline = el('ol', null, 'report-timeline');
      for (const event of data.events) { const item = el('li'); item.append(el('strong', statusNames()[event.status]), el('time', date(event.created_at)), el('p', event.note)); if (staff && event.staff_note) item.append(el('p', t('Внутренняя заметка: {text}', { text: event.staff_note }), 'staff-note')); timeline.append(item); }
      detail.append(el('h3', t('История рассмотрения')), timeline);
      if (staff) {
        const edit = el('form', null, 'community-form'), status = select(statusNames(), data.status), assign = select({ keep: t('Не менять'), me: t('Назначить меня'), unassigned: t('Снять назначение') }, 'keep');
        const note = textArea(settings().report_body_max), internal = textArea(settings().report_body_max); note.value = data.public_note;
        const save = el('button', t('Сохранить решение')); save.type = 'submit'; save.disabled = restricted();
        const result = el('p'); result.setAttribute('role', 'status');
        edit.append(field(t('Статус жалобы'), status), field(t('Ответственный'), assign), field(t('Ответ заявителю'), note), field(t('Внутренняя заметка (только персоналу)'), internal), result, save);
        edit.addEventListener('submit', async event => { event.preventDefault(); save.disabled = true; try { await post('/moderation/reports/' + data.id, { version: data.version, status: status.value, assignment: assign.value, note: note.value, staff_note: internal.value }); location.reload(); } catch (e) { result.textContent = errorText(e); } finally { save.disabled = restricted(); } }); detail.append(edit);
      }
      root.append(detail);
    }
    const data = await api(listUrl + '?' + new URLSearchParams({ status: filter.value, page: params.get('page') || '1', limit: '20' })), list = el('div', null, 'reports-list');
    for (const report of data.items) {
      const card = a('', '/community.html?view=' + (staff ? 'reports' : 'my-reports') + '&status=' + filter.value + '&report=' + report.id); card.className = 'report-list-item';
      card.append(el('strong', '#' + report.id + ' · ' + targetNames()[report.target_type] + ' #' + report.target_id), badge(statusNames()[report.status]), el('span', categoryNames()[report.category]), el('small', date(report.updated_at))); list.append(card);
    }
    if (!data.items.length) empty(list, t('Жалоб с таким статусом нет.')); root.append(list, pageNav(data, params));
  }
  async function load() {
    const root = document.querySelector('#community-content'), params = new URLSearchParams(location.search), view = params.get('view') || 'people';
    root.replaceChildren(); const nav = el('nav', null, 'community-tabs'); nav.setAttribute('aria-label', t('Сообщество'));
    const links = [['people', t('Пользователи')], ['messages', t('Личные сообщения')], ['my-reports', t('Мои жалобы')]];
    if (staff()) links.push(['reports', t('Жалобы')]);
    for (const [key, label] of links) { const link = a(label, '/community.html?view=' + key); if (view === key) link.setAttribute('aria-current', 'page'); nav.append(link); }
    root.append(nav); document.querySelector('#page-title').textContent = links.find(([key]) => key === view)?.[1] || t('Сообщество');
    if (view === 'people') return directory(root, params);
    if (presentation()) { empty(root, t('Страница скрыта в режиме показа.')); return; }
    if (!viewer()) { root.append(el('p', t('Войдите в аккаунт, чтобы открыть личный раздел.'))); return; }
    if (view === 'reports' && !staff()) { empty(root, t('Для этой страницы нужны права модератора.')); return; }
    const live = { refresh: null };
    if (view === 'messages') await messages(root, params, live);
    else if (view === 'reports' || view === 'my-reports') await reports(root, params, view === 'reports');
    else { root.append(el('p', t('Неизвестная вкладка.'))); return; }
    const line = el('div', null, 'community-live'); const label = el('span', t('Подключение live…')); line.append(label);
    const refresh = a(t('Есть обновления. Обновить'), location.href); refresh.hidden = true; line.append(refresh); root.prepend(line);
    let source = null, version = '', refreshing = false, again = false;
    async function changed() {
      if (refreshing) { again = true; return; } refreshing = true;
      try {
        do { again = false; const state = await api('/community/state'); updateBadge(state);
          if (version && state.revision !== version) { if (live.refresh) await live.refresh(); else refresh.hidden = false; }
          version = state.revision;
        } while (again);
      } catch (e) { label.textContent = errorText(e); }
      finally { refreshing = false; }
    }
    const connect = () => {
      source?.close(); source = null;
      if (document.hidden) return;
      if (typeof EventSource === 'undefined') { label.textContent = t('Live недоступен. Обновите раздел вручную.'); return; }
      source = new EventSource('/api/community/events');
      source.addEventListener('change', () => { label.textContent = t('Live подключён'); changed(); });
      for (const event of ['reset','gone','maintenance','unavailable']) source.addEventListener(event, () => { source.close(); label.textContent = t('Сеанс изменился. Обновите страницу.'); refresh.hidden = false; root.querySelectorAll('textarea').forEach(n => { n.value = ''; n.disabled = true; }); root.querySelectorAll('.inbox-layout, .report-detail, .reports-list').forEach(n => n.remove()); });
      source.onerror = () => { label.textContent = t('Live недоступен. Обновите раздел вручную.'); };
    };
    await changed(); connect();
    document.addEventListener('visibilitychange', () => { if (document.hidden) source?.close(); else { changed(); connect(); } });
    window.addEventListener('pagehide', () => source?.close(), { once: true });
  }
  return { navigation, load, profileActions, reportButton };
}
