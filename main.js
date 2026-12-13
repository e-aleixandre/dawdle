const menu = document.querySelector('.menu');
const nav = document.getElementById('nav');
const closeMenu = () => menu.setAttribute('aria-expanded', 'false');
menu.addEventListener('click', () => {
  menu.setAttribute('aria-expanded', String(menu.getAttribute('aria-expanded') !== 'true'));
});
document.addEventListener('click', event => {
  if (!menu.contains(event.target)) closeMenu();
});
document.addEventListener('keydown', event => {
  if (event.key === 'Escape' && menu.getAttribute('aria-expanded') === 'true') {
    closeMenu();
    menu.focus();
  }
});
nav.addEventListener('focusout', event => {
  if (!nav.contains(event.relatedTarget) && event.relatedTarget !== menu) closeMenu();
});
const picker = document.querySelector('.picker');
const tabs = Array.from(picker.children);
const reports = tabs.map(tab => document.querySelector(tab.hash));
picker.setAttribute('role', 'tablist');
function select(index) {
  tabs.forEach((tab, i) => {
    tab.setAttribute('aria-selected', String(index === i));
    tab.tabIndex = index === i ? 0 : -1;
    reports[i].hidden = i !== index;
  });
}
tabs.forEach((tab, i) => {
  tab.setAttribute('role', 'tab');
  tab.setAttribute('aria-controls', reports[i].id);
  reports[i].setAttribute('role', 'tabpanel');
  reports[i].tabIndex = 0;
  tab.addEventListener('click', event => {
    event.preventDefault();
    select(i);
  });
  tab.addEventListener('keydown', event => {
    const next = { ArrowRight: (i+1)%tabs.length, ArrowLeft: (i+tabs.length-1)%tabs.length,
      Home: 0, End: tabs.length-1, ' ': i }[event.key];
    if (next === undefined) return;
    event.preventDefault();
    select(next);
    tabs[next].focus();
  });
});
const selectHash = () => {
  const index = tabs.findIndex(tab => tab.hash === location.hash);
  if (index >= 0) select(index);
};
select(0);
selectHash();
window.addEventListener('hashchange', selectHash);
document.documentElement.classList.add('enhanced');

const copy = document.querySelector('.copy');
const label = copy.querySelector('span');
const defaultLabel = label.textContent;
const copyStatus = document.querySelector('.copy-status');
const promptText = document.getElementById('agent-prompt');
const preview = promptText.closest('details');
let resetCopy;

function copyWithTextarea(text) {
  const field = document.createElement('textarea');
  field.value = text;
  field.readOnly = true;
  field.style.cssText = 'position:fixed;top:0;left:0;opacity:0';
  document.body.append(field);
  field.select();
  try {
    return document.execCommand('copy');
  } catch {
    return false;
  } finally {
    field.remove();
    copy.focus({preventScroll: true});
  }
}

copy.hidden = false;
copy.addEventListener('click', async () => {
  const text = promptText.textContent.trim();
  let copied;
  try {
    await navigator.clipboard.writeText(text);
    copied = true;
  } catch {
    copied = copyWithTextarea(text);
  }
  if (!copied) {
    preview.open = true;
    window.getSelection().selectAllChildren(promptText);
  }
  clearTimeout(resetCopy);
  copy.classList.toggle('copied', copied);
  label.textContent = copied ? 'Copied!' : 'Copy manually below';
  copyStatus.textContent = label.textContent;
  resetCopy = setTimeout(() => {
    copy.classList.remove('copied');
    label.textContent = defaultLabel;
    copyStatus.textContent = '';
  }, copied ? 2200 : 5000);
});
