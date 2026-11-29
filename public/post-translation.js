import { t, locale } from '/i18n.js';

/** Per-post, explicit read action. Never translates automatically or persists text in browser storage. */
export function postTranslation(item, original, api) {
  const footer = document.createElement('div'); footer.className = 'post-translation-controls';
  const toggle = document.createElement('button'); toggle.type = 'button'; toggle.className = 'post-translate';
  const target = locale().startsWith('ru') ? 'en' : 'ru';
  const label = target === 'en' ? t('Перевести на английский') : t('Перевести на русский');
  toggle.textContent = label; toggle.setAttribute('aria-expanded', 'false');
  const status = document.createElement('span'); status.className = 'post-translation-status'; status.setAttribute('role', 'status');
  const notice = document.createElement('small'); notice.textContent = t('Готовый перевод берётся из кэша; новый запрашивается у LibreTranslate.');
  const region = document.createElement('div'); region.className = 'post-translation'; region.id = 'post-translation-' + item.id; region.hidden = true; region.lang = target;
  toggle.setAttribute('aria-controls', region.id);
  original.after(region);
  let showing = false;
  toggle.addEventListener('click', async () => {
    if (toggle.disabled) return;
    if (showing) {
      original.hidden = false; region.hidden = true; region.replaceChildren(); showing = false;
      toggle.textContent = label; toggle.setAttribute('aria-expanded', 'false'); status.textContent = '';
      return;
    }
    toggle.disabled = true; toggle.textContent = t('Перевод…'); status.textContent = '';
    region.setAttribute('aria-busy', 'true');
    try {
      const data = await api('/posts/' + item.id + '/translation?target=' + target);
      if (!footer.isConnected) return; // A live edit, visibility change or navigation replaced the post.
      if (data.post_id !== Number(item.id) || data.target !== target || typeof data.text !== 'string' || !data.text.trim()) throw new Error(t('Сервер вернул некорректный ответ. Повторите запрос позже.'));
      const caption = document.createElement('small'); caption.textContent = t('Машинный перевод · LibreTranslate');
      const text = document.createElement('div'); text.className = 'post-translation-text';
      // Upstream text is untrusted: no HTML, Markdown links or script execution.
      text.textContent = data.text;
      region.replaceChildren(caption, text); region.hidden = false; original.hidden = true; showing = true;
      toggle.textContent = t('Показать оригинал'); toggle.setAttribute('aria-expanded', 'true');
      status.textContent = t('Перевод готов.');
    } catch (error) {
      if (footer.isConnected) status.textContent = error.message || t('Сервис перевода недоступен. Повторите позже.');
    } finally {
      toggle.disabled = false; region.removeAttribute('aria-busy');
      if (!showing) toggle.textContent = label;
    }
  });
  footer.append(toggle, status, notice);
  return footer;
}
