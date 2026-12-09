import { t } from '/i18n.js';

// Values come only from the server's public allowlist; no secrets are embedded here.
export let forumSettings = {};
export function applyForumSettings(settings) {
  forumSettings = settings;
  document.title = settings.forum_name;
  for (const element of document.querySelectorAll('[data-forum-footer]')) element.textContent = settings.forum_footer;
  const limits = {
    '#post-form [name=body]': settings.post_body_max,
    '#post-form [name=title], #section-form [name=title], #section-settings-form [name=title]': settings.title_max,
    '#profile-bio, #section-description, #section-edit-description': settings.description_max,
  };
  for (const [selector, maximum] of Object.entries(limits)) {
    for (const input of document.querySelectorAll(selector)) input.maxLength = maximum;
  }
  for (const element of document.querySelectorAll('[data-upload-limits]')) {
    element.textContent = t('Файлов: до {count}; на файл: {file} байт; всего: {total} байт.', { count: settings.max_files, file: settings.max_file_bytes, total: settings.max_post_bytes });
  }
  const avatar = document.querySelector('#profile-avatar-help');
  if (avatar && settings.avatar_max_bytes !== 2097152) avatar.textContent = t('Аватарка: до {max} байт; JPEG, PNG, GIF, WebP.', { max: settings.avatar_max_bytes });
  const bio = document.querySelector('#profile-bio-help');
  if (bio) bio.textContent = t('До {max} байт UTF-8. Описание видно всем, HTML не поддерживается.', { max: settings.description_max });
}
