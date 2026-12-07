// Behavioral regression for reader navigation, local resume, search races and modal focus.
// NODE_PATH=/path/to/jsdom/node_modules node tests/reader-ui.cjs
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const {JSDOM, VirtualConsole} = require('jsdom');
const source = fs.readFileSync(path.join(__dirname, '../php-site/assets/app.js'), 'utf8');
const delay = (ms = 35) => new Promise(resolve => setTimeout(resolve, ms));
const main = (title = '笔记本', welcome = false) => `<main class="kb-main"><section class="share-article"><h1 class="kb-title">${title}</h1>${welcome ? '<div data-notebook-welcome><button data-reader-show-tree>展开文档树</button><a data-reader-resume hidden><span></span></a></div>' : '<button data-share-toggle aria-pressed="false"><svg aria-hidden="true"></svg><span data-share-toggle-label>Source</span></button><div class="markdown-source-wrap" data-share-source-wrap><div class="markdown-source-header"><span class="markdown-source-label">Markdown</span><button type="button" data-share-copy-source aria-label="Copy Markdown source"><span data-share-copy-label>Copy</span></button></div><textarea class="markdown-source" readonly aria-label="Markdown source">## Chapter</textarea></div><div class="markdown-body" data-sps-rendered="1"><h2 id="chapter">Chapter</h2></div>'}</section></main>`;
function page({mobile = false, reduced = false, record, welcome = true, beforeEval} = {}) {
  const dom = new JSDOM(`<body class="layout-share"><header><button data-share-drawer-open>导航</button><span data-reader-mobile-title>笔记本</span></header><div class="reader-frame"><div class="share-shell" data-share-doc-id="${welcome ? '' : 'a'}"><aside class="kb-sidebar" data-share-sidebar data-share-slug="book"><div data-share-search><input data-share-search-input><button data-share-search-clear hidden>清除</button><div data-share-search-results hidden></div></div><div data-share-tabs data-share-default="tree"><button data-share-tab="tree">文档树</button><button data-share-tab="toc">目录</button></div><div data-share-panel="tree"><div class="kb-side-body"><ul><li class="kb-tree-node is-collapsed" data-tree-key="doc:a"><button class="kb-tree-toggle" aria-expanded="false">展开</button><a class="kb-tree-item" href="/s/book/a" data-doc-id="a" data-share-nav="doc">课程 A</a><ul class="kb-tree-children"><li><a class="kb-tree-item" href="/s/book/b" data-doc-id="b" data-share-nav="doc">课程 B</a></li></ul></li></ul></div></div><div data-share-panel="toc" hidden></div></aside>${main(welcome ? '笔记本' : '课程 A', welcome)}</div><footer class="share-footer"></footer></div><div data-share-drawer-close></div><p data-reader-status role="status"></p></body>`, {url: 'https://reader.test/s/book', runScripts: 'outside-only', pretendToBeVisual: true, virtualConsole: new VirtualConsole()});
  const w = dom.window, errors = [];
  w.surfaceAnimations = [];
  w.HTMLElement.prototype.animate = function(frames, options) {
    const animation = {element: this, frames, options, cancel() { this.cancelled = true; this.oncancel?.(); }};
    w.surfaceAnimations.push(animation);
    return animation;
  };
  w.console.error = e => errors.push(e);
  w.matchMedia = q => ({matches: q.includes('reduced-motion') ? reduced : q.includes('min-width: 961px') ? !mobile : q.includes('max-width: 960px') && mobile, addEventListener() {}});
  w.HTMLElement.prototype.scrollTo = () => {};
  w.HTMLElement.prototype.scrollIntoView = function(options) { w.lastScrollBehavior = options?.behavior; };
  w.scrollTo = options => { w.lastScroll = options; };
  w.fetch = async () => { throw new Error('Unexpected fetch'); };
  if (record) w.localStorage.setItem('sps:reading:book', JSON.stringify(record));
  w.document.body.insertAdjacentHTML(
    'beforeend',
    '<div class="reader-floating-actions" data-reader-floating-actions><button class="scroll-top" type="button" data-scroll-top aria-label="Back to top">Top</button><button class="reader-fab-nav" type="button" data-share-drawer-open data-share-drawer-fab aria-label="Open navigation" aria-expanded="false" hidden>Nav</button></div>',
  );
  beforeEval?.(w);
  w.eval(source);
  return {w, doc: w.document, errors, close: () => w.close()};
}
const payload = title => ({ok: true, json: async () => ({code: 0, data: {html: main(title), docId: title === '课程 A' ? 'a' : 'b', title}})});
(async () => {
  const gate = page({beforeEval(w) {
    w.document.body.insertAdjacentHTML('beforeend', '<label for="share-password">Share password</label><input id="share-password" type="password" value="secret"><button data-share-password-toggle aria-controls="share-password" aria-pressed="false">Show password</button>');
  }});
  try {
    const button = gate.doc.querySelector('[data-share-password-toggle]');
    button.click();
    assert.equal(gate.doc.getElementById('share-password').type, 'text');
    assert.equal(button.getAttribute('aria-pressed'), 'true');
    button.click();
    assert.equal(gate.doc.getElementById('share-password').type, 'password');
    assert.equal(gate.doc.getElementById('share-password').value, 'secret');
  } finally { gate.close(); }
  let dismissToasts;
  const notices = page({beforeEval(w) {
    w.document.body.insertAdjacentHTML('beforeend', '<div class="flash" data-notice-persistent>Deleted fixture <button data-notice-dismiss>Dismiss</button></div><p class="flash">Ordinary notice</p>');
    const timeout = w.setTimeout.bind(w);
    w.setTimeout = (callback, ms, ...args) => ms === 4200 ? (dismissToasts=callback, 0) : timeout(callback, ms, ...args);
  }});
  try {
    assert(dismissToasts);dismissToasts();
    const persistent=notices.doc.querySelector('.toast[data-notice-persistent]');
    assert(persistent && !persistent.classList.contains('is-hidden'),'Undo notices do not expire automatically');
    assert(notices.doc.querySelector('.toast:not([data-notice-persistent])').classList.contains('is-hidden'));
    persistent.querySelector('[data-notice-dismiss]').click();assert(!persistent.isConnected);
  } finally {notices.close();}
  const editor = page({beforeEval(w) {
    w.document.body.className = 'layout-app';
    w.document.body.insertAdjacentHTML('beforeend', '<form class="settings-form"><input name="title" value="Original"><button type="submit">Save</button></form><a href="/other" id="leave">Leave</a><a href="/other" data-discard-edits id="discard">Cancel</a>');
  }});
  try {
    let event = new editor.w.Event('beforeunload', {cancelable:true}); editor.w.dispatchEvent(event); assert(!event.defaultPrevented);
    const field=editor.doc.querySelector('[name="title"]');field.value='Changed';
    event=new editor.w.Event('beforeunload',{cancelable:true});editor.w.dispatchEvent(event);assert(event.defaultPrevented,'Dirty edits require browser unload warning');
    const form=editor.doc.querySelector('.settings-form');form.addEventListener('submit', event=>event.preventDefault());form.dispatchEvent(new editor.w.Event('submit',{cancelable:true}));await delay();
    event=new editor.w.Event('beforeunload',{cancelable:true});editor.w.dispatchEvent(event);assert(event.defaultPrevented,'Prevented submission does not discard edit protection');
    let requested=0;editor.w.SPSConfirm=async()=>{requested++;return false;};
    editor.doc.querySelector('#leave').click();await delay();assert.equal(requested,1);assert.equal(field.value,'Changed');
    field.value='Original';event=new editor.w.Event('beforeunload',{cancelable:true});editor.w.dispatchEvent(event);assert(!event.defaultPrevented,'Reverting values clears dirty state');
  } finally {editor.close();}
  const p = page({mobile: true, record: {id: 'b', y: 640, time: Date.now()}});
  try {
    assert.equal(p.doc.querySelector('[data-reader-resume]').hidden, false);
    assert.equal(p.doc.querySelector('[data-reader-resume]').textContent.trim(), '课程 B');
    const sidebar = p.doc.querySelector('aside'), open = p.doc.querySelector('[data-share-drawer-open]');
    const fab = p.doc.querySelector('[data-share-drawer-fab]'), floating = p.doc.querySelector('[data-reader-floating-actions]');
    const scrollBtn = p.doc.querySelector('[data-scroll-top]');
    assert(fab && !fab.hidden, 'Mobile page with sidebar shows floating navigation button');
    assert(!floating.classList.contains('is-visible'));
    Object.defineProperty(p.w, 'scrollY', {value: 400, configurable: true});
    p.w.dispatchEvent(new p.w.Event('scroll'));
    assert(floating.classList.contains('is-visible') && scrollBtn.classList.contains('is-visible'), 'Scrolling past 320px reveals the floating action card');
    Object.defineProperty(p.w, 'scrollY', {value: 0, configurable: true});
    p.w.dispatchEvent(new p.w.Event('scroll'));
    assert(!floating.classList.contains('is-visible') && !scrollBtn.classList.contains('is-visible'));
    scrollBtn.click();
    assert.equal(p.w.lastScroll.behavior, 'smooth', 'Scroll-top uses smooth scrolling when reduced motion is off');
    assert(sidebar.inert, 'Closed mobile navigation cannot receive focus');
    open.click();
    assert.equal(sidebar.getAttribute('aria-modal'), 'true');
    assert.equal(p.doc.activeElement.getAttribute('aria-label'), 'Close navigation');
    assert(p.doc.querySelector('.kb-main').inert, 'Modal drawer isolates the reading area');
    assert(floating.inert, 'Modal drawer marks floating action card inert');
    p.doc.dispatchEvent(new p.w.KeyboardEvent('keydown', {key: 'Escape', bubbles: true}));
    assert(sidebar.inert);
    assert(!floating.inert);
    assert.equal(p.doc.activeElement, open, 'Dismiss returns focus to its trigger');
    fab.click();
    assert.equal(sidebar.getAttribute('aria-modal'), 'true');
    assert.equal(fab.getAttribute('aria-expanded'), 'true');
    assert.equal(open.getAttribute('aria-expanded'), 'true');
    assert(floating.inert);
    p.doc.dispatchEvent(new p.w.KeyboardEvent('keydown', {key: 'Escape', bubbles: true}));
    assert(!floating.inert);
    assert.equal(p.doc.activeElement, fab, 'Escape after opening from FAB returns focus to FAB');
    p.doc.querySelector('[data-reader-show-tree]').click();
    assert.equal(open.getAttribute('aria-expanded'), 'true');
    const treePanel = p.doc.querySelector('[data-share-panel="tree"]');
    const firstNode = p.doc.querySelector('.kb-tree-node[data-tree-key="doc:a"]');
    const visibleItem = firstNode.querySelector('[data-doc-id="a"]');
    const hiddenChild = firstNode.querySelector('[data-doc-id="b"]');
    assert.equal(p.doc.activeElement, treePanel, 'Browse focuses the document tree container');
    assert(treePanel.classList.contains('is-tree-emphasized'), 'Browse emphasizes the document tree');
    assert(visibleItem.classList.contains('is-tree-row-emphasized'), 'Browse highlights visible tree rows');
    assert(!hiddenChild.classList.contains('is-tree-row-emphasized'), 'Browse does not highlight hidden descendants inside collapsed folders');
    assert(firstNode.classList.contains('is-collapsed'), 'Browse does not expand collapsed folders');
    assert.equal(firstNode.querySelector('.kb-tree-toggle').getAttribute('aria-expanded'), 'false');
    assert(!p.doc.activeElement.matches('[data-share-search-input]'));
    p.doc.querySelector('.reader-drawer-close').click();
    p.w.fetch = async () => payload('课程 B');
    p.doc.querySelector('[data-reader-resume]').click();
    await delay(140);
    assert.equal(p.w.location.pathname, '/s/book/b');
    assert.equal(p.w.lastScroll.top, 640, 'Explicit resume restores the saved reading position');
    assert.equal(p.doc.activeElement.textContent, '课程 B');
    assert.equal(p.doc.querySelector('.kb-main').hasAttribute('aria-busy'), false);
    assert.equal(p.doc.querySelector('[data-doc-id=b]').getAttribute('aria-current'), 'page');
    assert(!p.doc.querySelector('.share-shell').classList.contains('is-navigating'), 'Fast navigation never flashes a loading bar');
    assert.equal(p.doc.querySelector('[data-reader-mobile-title]').textContent, '课程 B');
    assert.equal(p.errors.length, 0);
  } finally { p.close(); }

  for (const record of [{id: 'missing', y: 0, time: Date.now()}, {id: 'a', y: 0, time: Date.now() - 31 * 86400000}]) {
    const stale = page({record});
    assert(stale.doc.querySelector('[data-reader-resume]').hidden, 'Deleted and expired reading records are ignored');
    stale.close();
  }
  const racing = page({welcome: false});
  try {
    const pending = [];
    racing.w.fetch = () => new Promise(resolve => pending.push(resolve));
    racing.doc.querySelector('[data-doc-id=a]').click();
    racing.doc.querySelector('[data-doc-id=b]').click();
    await delay(270);
    assert(racing.doc.querySelector('.share-shell').classList.contains('is-navigating'), 'Slow navigation gives visible feedback while retaining readable content');
    pending[0](payload('课程 A'));
    await delay();
    assert.equal(racing.doc.querySelector('.kb-main').getAttribute('aria-busy'), 'true', 'Old request cleanup cannot clear newer loading state');
    pending[1](payload('课程 B'));
    await delay();
    assert.equal(racing.doc.querySelector('.kb-title').textContent, '课程 B');
    assert.equal(racing.doc.querySelectorAll('.is-pending').length, 0);
    assert.equal(racing.doc.querySelector('.kb-main').hasAttribute('aria-busy'), false);
    assert(!racing.doc.querySelector('.share-shell').classList.contains('is-navigating'));
    const toggle = racing.doc.querySelector('[data-share-toggle]');
    toggle.click();
    assert.equal(toggle.getAttribute('aria-pressed'), 'true');
    assert.equal(toggle.textContent, 'Preview');
    assert(toggle.querySelector('svg'), 'Source switching preserves its icon');
    let copiedSource = '';
    Object.defineProperty(racing.w.navigator, 'clipboard', {
      configurable: true,
      value: {writeText: async text => { copiedSource = text; }},
    });
    const copyBtn = racing.doc.querySelector('[data-share-copy-source]');
    copyBtn.click();
    await delay();
    assert.equal(copiedSource, '## Chapter', 'Source copy button copies raw Markdown source');
    assert.equal(copyBtn.querySelector('[data-share-copy-label]').textContent, 'Copied');
    assert.equal(racing.doc.querySelector('[data-reader-status]').textContent, 'Markdown source copied');
    toggle.click();
    assert.equal(toggle.textContent, 'Source');
    assert.equal(toggle.getAttribute('aria-pressed'), 'false');
    assert(racing.w.surfaceAnimations.length > 0);
    assert(racing.w.surfaceAnimations.every(animation => animation.frames.every(frame => Object.keys(frame).every(key => ['opacity', 'transform'].includes(key)))), 'Surface motion does not animate layout dimensions');
  } finally { racing.close(); }

  let automaticPositions = 0;
  const lateRender = page({welcome:false, beforeEval(w) {
    const pane = w.document.querySelector('.kb-side-body');
    const link = pane.querySelector('.kb-tree-item'); link.classList.add('is-active');
    Object.defineProperty(pane, 'clientHeight', {value:200});
    pane.getBoundingClientRect = () => ({top:100,bottom:300});
    link.getBoundingClientRect = () => ({top:600,bottom:636});
    pane.scrollTo = options => { automaticPositions++; pane.scrollTop = options.top; assert.equal(options.behavior,'auto'); };
  }});
  try {
    assert.equal(automaticPositions,1,'Initial document is revealed without animation');
    const pane=lateRender.doc.querySelector('.kb-side-body'); pane.scrollTop=380;
    lateRender.w.dispatchEvent(new lateRender.w.Event('sps:markdown-ready'));
    await delay(70);
    assert.equal(automaticPositions,1,'Late Markdown readiness cannot recenter a manually scrolled document tree');
    assert.equal(pane.scrollTop,380);
  } finally { lateRender.close(); }

  const resize = page();
  try {
    assert.equal(resize.doc.querySelector('[data-share-drawer-fab]').hidden, true, 'Desktop keeps floating navigation FAB hidden');
    const divider = resize.doc.querySelector('[data-reader-sidebar-resizer]');
    assert(divider && !divider.hidden);
    divider.dispatchEvent(new resize.w.KeyboardEvent('keydown', {key:'ArrowRight',bubbles:true}));
    assert(resize.doc.cookie.includes('sps_reader_sidebar_width=272'));
    assert.equal(resize.doc.querySelector('.reader-frame').style.getPropertyValue('--sidebar-width'),'272px');
    divider.dispatchEvent(new resize.w.KeyboardEvent('keydown', {key:'Home',bubbles:true}));
    assert(resize.doc.cookie.includes('sps_reader_sidebar_width=256'));
    divider.dispatchEvent(new resize.w.KeyboardEvent('keydown', {key:'ArrowLeft',bubbles:true}));
    assert(resize.doc.cookie.includes('sps_reader_sidebar_collapsed=1'));
    assert(resize.doc.querySelector('.kb-sidebar').inert);
    assert(divider.hidden);
    resize.doc.querySelector('[data-reader-sidebar-reopen]').click();
    assert(!resize.doc.querySelector('.kb-sidebar').inert);
    assert(!divider.hidden);
    assert(!resize.doc.cookie.includes('sps_reader_sidebar_collapsed'));
    divider.dispatchEvent(new resize.w.KeyboardEvent('keydown', {key:'Enter',bubbles:true}));
    assert(!resize.doc.cookie.includes('sps_reader_sidebar_width'));
    assert.equal(resize.doc.querySelector('.reader-frame').style.getPropertyValue('--sidebar-width'),'');
  } finally { resize.close(); }
  const noSidebar = page({mobile: true, beforeEval(w) { w.document.querySelector('.kb-sidebar')?.remove(); }});
  try {
    assert.equal(noSidebar.doc.querySelector('[data-share-drawer-fab]').hidden, true, 'Pages without a sidebar hide the floating navigation FAB');
    assert.equal(noSidebar.doc.querySelector('[data-share-drawer-open]').hidden, true);
  } finally { noSidebar.close(); }
  const search = page({mobile: true, reduced: true});
  try {
    const input = search.doc.querySelector('input'), results = search.doc.querySelector('[data-share-search-results]');
    let finish;
    search.w.fetch = () => new Promise(resolve => { finish = resolve; });
    input.value = 'primitive'; input.dispatchEvent(new search.w.Event('input', {bubbles: true}));
    await delay(330);
    search.doc.querySelector('[data-share-search-clear]').click();
    finish({ok: true, json: async () => ({code: 0, data: {results: [{title: 'Stale', snippet: '$x^2$', docId: 'a'}]}})});
    await delay();
    assert(results.hidden, 'Clearing search invalidates responses already in flight');
    assert.equal(results.textContent, '');
    search.w.fetch = async () => ({ok: true, json: async () => ({code: 0, data: {results: [{title: 'Primitive', snippet: 'Proof $x^2$ **text**', docId: 'a'}]}})});
    input.value = 'primitive'; input.dispatchEvent(new search.w.Event('input', {bubbles: true}));
    await delay(350);
    const link = results.querySelector('a');
    assert(link && !link.hasAttribute('target'), 'Results preserve current-tab navigation');
    assert(!link.textContent.includes('$x^2$'), 'Search snippets do not expose math delimiters');
    assert(link.textContent.includes('Formula') && !link.textContent.includes('[formula]'), 'Legacy snippet fallback uses the same readable formula description');
    input.dispatchEvent(new search.w.KeyboardEvent('keydown', {key: 'ArrowDown', bubbles: true}));
    assert(link.classList.contains('is-keyboard-active'));
    search.w.fetch = async () => payload('课程 A');
    input.dispatchEvent(new search.w.KeyboardEvent('keydown', {key: 'Enter', bubbles: true}));
    await delay();
    assert.equal(search.doc.querySelector('.kb-title').textContent, '课程 A');
    assert.equal(search.w.location.search, '?highlight=primitive');
    search.doc.querySelector('[data-scroll-top]').click();
    assert.equal(search.w.lastScroll.behavior, 'auto', 'Reduced Motion also disables JavaScript smooth scrolling');
    assert.equal(search.w.surfaceAnimations.length, 0, 'Reduced Motion skips all custom surface animations');
    assert.equal(search.errors.length, 0);
  } finally { search.close(); }
  const folderOnly = page({beforeEval(w) {
    const list = w.document.querySelector('[data-share-panel="tree"] ul');
    list.insertAdjacentHTML('beforeend', '<li class="kb-tree-node is-collapsed" data-tree-key="doc:empty-folder"><div class="kb-tree-row"><button class="kb-tree-toggle" type="button" aria-expanded="false">Expand</button><button class="kb-tree-folder" type="button" data-tree-folder="1"><span class="kb-tree-label">Lecture</span></button></div><ul class="kb-tree-children"><li><a class="kb-tree-item" href="/s/book/lec1" data-doc-id="lec1" data-share-nav="doc">Lecture 1</a></li></ul></li>');
  }});
  try {
    const folderNode = folderOnly.doc.querySelector('[data-tree-key="doc:empty-folder"]');
    const folderBtn = folderNode.querySelector('.kb-tree-folder');
    folderBtn.click();
    assert(folderNode.classList.contains('is-open'), 'Clicking an empty-doc folder expands its children instead of navigating');
    assert.equal(folderNode.querySelector('.kb-tree-toggle').getAttribute('aria-expanded'), 'true');
    folderBtn.click();
    assert(folderNode.classList.contains('is-collapsed'), 'Clicking an open folder collapses its children');
    assert.equal(folderOnly.errors.length, 0);
  } finally { folderOnly.close(); }

  const tips = page({welcome: false, beforeEval(w) {
    const tabs = w.document.querySelector('[data-share-tabs]');
    tabs.insertAdjacentHTML('beforeend', '<div class="kb-side-actions" data-share-tree-actions><button class="kb-side-action" type="button" data-tree-collapse data-sps-tooltip="Collapse all" aria-label="Collapse all">C</button></div>');
    const treeList = w.document.querySelector('[data-share-panel="tree"] ul');
    treeList.insertAdjacentHTML('beforeend',
      '<li class="kb-tree-node"><div class="kb-tree-row"><a class="kb-tree-item" href="/s/book/long" data-doc-id="long" data-sps-tooltip="Very Long Document Title That Truncates" data-sps-tooltip-overflow="1"><span class="kb-tree-label">Very Long Document Title That Truncates</span></a></div></li>' +
      '<li class="kb-tree-node"><div class="kb-tree-row"><a class="kb-tree-item" href="/s/book/short" data-doc-id="short" data-sps-tooltip="Short" data-sps-tooltip-overflow="1"><span class="kb-tree-label">Short</span></a></div></li>'
    );
    const tocPanel = w.document.querySelector('[data-share-panel="toc"]');
    tocPanel.setAttribute('data-share-toc', 'doc');
    tocPanel.innerHTML = '<div class="kb-side-body share-toc-body"></div>';
    const mdBody = w.document.querySelector('.markdown-body');
    mdBody.setAttribute('data-md-id', 'doc');
    mdBody.insertAdjacentHTML('beforeend', '<h2 id="very-long-heading">Very Long Heading That Truncates</h2><p><img src="/s/book/res/assets/photo.png" alt="Photo"></p>');
  }});
  try {
    const tipEl = tips.doc.getElementById('sps-ui-tooltip');
    assert(tipEl && tipEl.hidden, 'Reader UI tooltip portal initializes hidden');
    assert.equal(tips.doc.querySelectorAll('[title]').length, 0, 'Reader UI elements carry no native title attributes');

    const longTreeItem = tips.doc.querySelector('[data-doc-id="long"]');
    const longTreeLabel = longTreeItem.querySelector('.kb-tree-label');
    Object.defineProperty(longTreeLabel, 'scrollWidth', {configurable: true, value: 240});
    Object.defineProperty(longTreeLabel, 'clientWidth', {configurable: true, value: 120});
    const shortTreeItem = tips.doc.querySelector('[data-doc-id="short"]');
    const shortTreeLabel = shortTreeItem.querySelector('.kb-tree-label');
    Object.defineProperty(shortTreeLabel, 'scrollWidth', {configurable: true, value: 60});
    Object.defineProperty(shortTreeLabel, 'clientWidth', {configurable: true, value: 120});

    shortTreeItem.dispatchEvent(new tips.w.MouseEvent('mouseover', {bubbles: true}));
    await delay(280);
    assert(tipEl.hidden, 'Non-truncated tree items do not show UI tooltip');

    longTreeItem.dispatchEvent(new tips.w.MouseEvent('mouseover', {bubbles: true}));
    await delay(280);
    assert(!tipEl.hidden && tipEl.classList.contains('is-visible'), 'Truncated tree item shows UI tooltip on hover');
    assert.equal(tipEl.textContent, 'Very Long Document Title That Truncates');
    assert.equal(longTreeItem.getAttribute('aria-describedby'), 'sps-ui-tooltip');

    longTreeItem.dispatchEvent(new tips.w.MouseEvent('mouseout', {bubbles: true}));
    assert(tipEl.hidden && !longTreeItem.hasAttribute('aria-describedby'), 'Mouseout hides UI tooltip and cleans aria-describedby');

    tips.doc.querySelector('[data-share-tab="toc"]').click();
    const tocLink = tips.doc.querySelector('.share-toc-link[href="#very-long-heading"]');
    assert(tocLink && !tocLink.hasAttribute('title'), 'TOC links use data-sps-tooltip instead of native title');
    const tocText = tocLink.querySelector('.share-toc-text');
    Object.defineProperty(tocText, 'scrollWidth', {configurable: true, value: 210});
    Object.defineProperty(tocText, 'clientWidth', {configurable: true, value: 100});
    tocLink.dispatchEvent(new tips.w.FocusEvent('focusin', {bubbles: true}));
    assert(!tipEl.hidden && tipEl.textContent === 'Very Long Heading That Truncates', 'Truncated TOC link shows UI tooltip on keyboard focus');
    tips.doc.dispatchEvent(new tips.w.KeyboardEvent('keydown', {key: 'Escape', bubbles: true}));
    assert(tipEl.hidden, 'Escape dismisses UI tooltip');
    tips.doc.querySelector('[data-share-tab="tree"]').click();

    const collapseBtn = tips.doc.querySelector('[data-tree-collapse]');
    collapseBtn.dispatchEvent(new tips.w.FocusEvent('focusin', {bubbles: true}));
    assert(!tipEl.hidden && tipEl.textContent === 'Collapse all', 'Action button shows UI tooltip');
    tips.w.dispatchEvent(new tips.w.Event('scroll'));
    assert(tipEl.hidden, 'Scroll dismisses UI tooltip');

    const resizer = tips.doc.querySelector('[data-reader-sidebar-resizer]');
    assert(resizer && !resizer.hasAttribute('title'), 'Resizer uses data-sps-tooltip instead of native title');
    resizer.dispatchEvent(new tips.w.FocusEvent('focusin', {bubbles: true}));
    assert(!tipEl.hidden && tipEl.textContent.includes('Drag to resize'), 'Resizer shows UI tooltip');
    tips.doc.dispatchEvent(new tips.w.KeyboardEvent('keydown', {key: 'Escape', bubbles: true}));

    const img = tips.doc.querySelector('.markdown-body img');
    img.click();
    const viewerZoomIn = tips.doc.querySelector('[data-viewer-zoom-in]');
    assert(viewerZoomIn && !viewerZoomIn.hasAttribute('title'), 'Image viewer buttons carry no native title attributes');
    viewerZoomIn.dispatchEvent(new tips.w.FocusEvent('focusin', {bubbles: true}));
    assert(!tipEl.hidden && tipEl.textContent === 'Zoom in', 'Image viewer button shows UI tooltip');
    assert.equal(tips.errors.length, 0);
  } finally { tips.close(); }
  console.log('Reader UI passed: local resume, stale records, drawer focus/inert, navigation races, search cancellation, keyboard results and same-tab navigation.');
})().catch(error => { console.error(error); process.exitCode = 1; });
