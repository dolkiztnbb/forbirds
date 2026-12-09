import { t } from '/i18n.js';

const text = (tag, value, className) => {
  const element = document.createElement(tag);
  if (value != null) element.textContent = value;
  if (className) element.className = className;
  return element;
};
const shorten = (value, limit) => {
  const chars = Array.from(value);
  return chars.length > limit ? chars.slice(0, limit - 1).join('') + '…' : value;
};
export function renderRecentPosts(container, items, { showSection }) {
  const heading = text('div', t('Недавние посты'), 'sub recent-posts-heading');
  const table = text('table', null, 'table recent-posts-table');
  const head = text('thead'), labels = text('tr');
  for (const [label, cls] of [['Заголовок', 'recent-title'], ['Текст поста', 'recent-excerpt'], ...(showSection ? [['Раздел', 'recent-section']] : [])]) {
    const cell = text('th', t(label), cls); cell.scope = 'col'; labels.append(cell);
  }
  head.append(labels); table.append(head);
  const body = text('tbody');
  for (const item of items.slice(0, 10)) {
    const row = text('tr'), title = text('td'), link = text('a', shorten(item.title, 25));
    link.href = item.url; link.title = item.title; title.append(link);
    row.append(title, text('td', shorten(item.excerpt.replace(/\s+/gu, ' ').trim(), 50)));
    if (showSection) {
      const section = text('td'), sectionLink = text('a', item.section_title);
      sectionLink.href = '/index.html?section_id=' + item.section_id; section.append(sectionLink); row.append(section);
    }
    body.append(row);
  }
  if (!items.length) {
    const row = text('tr'), cell = text('td', t('Опубликованных постов пока нет.'));
    cell.colSpan = showSection ? 3 : 2; row.append(cell); body.append(row);
  }
  table.append(body); container.replaceChildren(heading, table);
}
