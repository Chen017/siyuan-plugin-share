// Isolated DOM regression: no live notes, accounts, or network requests.
// NODE_PATH=/path/to/node_modules node tests/frontend.cjs (jsdom 26.1.0)
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const {JSDOM, VirtualConsole} = require('jsdom');
const assets = path.join(__dirname, '../php-site/assets');
const app = fs.readFileSync(process.env.SPS_TEST_APP || path.join(assets, 'app.js'), 'utf8');
const escape = s => s.replace(/&/g, '&amp;').replace(/</g, '&lt;');
const core = ['markdown-it.min.js', 'markdown-it-task-lists.min.js',
  'markdown-it-emoji.min.js', 'markdown-it-footnote.min.js',
  'markdown-it-deflist.min.js', 'markdown-it-mark.min.js',
  'markdown-it-sub.min.js', 'markdown-it-sup.min.js', 'markdown-it-abbr.min.js',
  'markdown-it-ins.min.js', 'markdown-it-container.min.js',
  'markdown-it-anchor.min.js', 'katex.min.js', 'highlight.min.js'];
const main = raw => `<div class="kb-main" role="main"><div class="markdown-body" data-md-id="doc"></div><textarea class="markdown-source" data-md-id="doc">${escape(raw)}</textarea></div>`;
const delay = ms => new Promise(resolve => setTimeout(resolve, ms));
async function waitFor(condition, message) {
  const deadline = Date.now() + 5000;
  while (!condition()) {
    if (Date.now() > deadline) throw new Error(`Timed out: ${message}`);
    await delay(20);
  }
}

async function page(raw, {failMermaid = false, slowGraphviz = false} = {}) {
  const dom = new JSDOM(`<body class="layout-share"><div class="share-shell"><aside data-share-sidebar><div data-share-tabs data-share-default="toc"><button data-share-tab="toc">目录</button></div><div data-share-panel="toc"><div data-share-toc="doc"></div></div></aside>${main(raw)}</div><a data-share-nav="doc" href="/s/test?doc=next">Next</a><script src="https://reader.test/assets/app.js?v=fixture"></script></body>`, {
    url: 'https://reader.test/s/test', runScripts: 'outside-only',
    pretendToBeVisual: true, virtualConsole: new VirtualConsole(),
  });
  const w = dom.window;
  const errors = [];
  w.console.error = error => errors.push(error);
  w.scrollTo = () => {};
  w.HTMLElement.prototype.scrollIntoView = () => {};
  w.HTMLElement.prototype.scrollTo = () => {};
  w.matchMedia = () => ({matches: false, addEventListener() {}, addListener() {}});
  w.requestIdleCallback = fn => w.setTimeout(fn, 0);
  w.SVGElement.prototype.getBBox = () => ({x: 0, y: 0, width: 100, height: 50});
  for (const file of core) w.eval(fs.readFileSync(path.join(assets, 'vendor', file), 'utf8'));
  let renders = 0;
  const originalMd = w.markdownit;
  w.markdownit = function(...args) {
    const md = originalMd(...args), render = md.render.bind(md);
    md.render = (...params) => { renders++; return render(...params); };
    return md;
  };
  w.markdownit.prototype = originalMd.prototype;
  const requests = [];
  const events = [];
  const append = w.document.head.appendChild.bind(w.document.head);
  const svg = () => w.document.createElementNS('http://www.w3.org/2000/svg', 'svg');
  w.document.head.appendChild = node => {
    const result = append(node);
    if (node.tagName !== 'SCRIPT') return result;
    const url = new URL(node.src), file = url.pathname.split('/').pop();
    assert.equal(url.origin, 'https://reader.test');
    assert.equal(url.searchParams.get('v'), 'fixture');
    requests.push(file);
    w.setTimeout(() => {
      switch (file) {
        case 'mermaid.min.js': w.mermaid = {initialize() {}, render: async () => { if (failMermaid) throw new Error('Synthetic renderer failure'); return {svg: '<svg xmlns="http://www.w3.org/2000/svg"><text>diagram</text></svg>'}; }}; break;
        case 'pako.min.js': w.pako = {deflate: () => new Uint8Array([1, 2, 3])}; break;
        case 'echarts.min.js': w.echarts = {init: () => ({setOption() { events.push('echarts-rendered'); }, resize() {}})}; break;
        case 'abcjs-basic-min.js': w.ABCJS = {renderAbc: id => w.document.getElementById(id).appendChild(svg())}; break;
        case 'viz.js': w.Viz = function() {this.renderSVGElement = async () => svg();}; break;
        case 'full.render.js': events.push('graphviz-loaded'); assert(w.Viz, 'Viz wrapper loads first'); w.Viz.render = () => {}; w.Viz.Module = () => {}; break;
        case 'raphael.min.js': w.Raphael = () => {}; break;
        case 'flowchart.min.js': assert(w.Raphael, 'Raphael loads first'); w.flowchart = {parse: () => ({drawSVG: id => w.document.getElementById(id).appendChild(svg())})}; break;
        default: throw new Error(`Unexpected remote script: ${file}`);
      }
      node.onload();
    }, slowGraphviz && file === 'full.render.js' ? 250 : 0);
    return result;
  };
  w.eval(app);
  await waitFor(() => w.document.querySelector('.markdown-body')?.dataset.spsRendered === '1', 'initial note enhancement');
  return {w, requests, errors, events, renders: () => renders, close: () => w.close(),
    async navigate(next) {
      const before = renders;
      w.fetch = async () => ({ok: true, json: async () => ({code: 0, data: {html: main(next), title: 'Next note', docId: 'next'}})});
      w.document.querySelector('[data-share-nav]').click();
      await waitFor(() => renders > before &&
        w.document.querySelector('.markdown-body')?.dataset.spsRendered === '1', 'navigated note enhancement');
    }};
}

(async () => {
  const compression = new JSDOM(`<body class="layout-app"><form class="settings-form"><input name="draft" value="saved"></form><section id="image-compression" data-status-url="/admin/images/status"><progress id="bg-task-progress-bar"></progress><p id="bg-task-progress-text"></p><p id="image-compression-connection"></p><span id="img-stat-total"></span><span id="img-stat-compressed"></span><span id="img-stat-pending"></span><span id="img-stat-saved"></span><button>Stop optimization</button></section></body>`, {url:'https://reader.test/admin',runScripts:'outside-only',pretendToBeVisual:true});
  try {
    const w = compression.window, polls = [], nativeTimeout = w.setTimeout.bind(w);
    w.setTimeout = (callback, delay, ...args) => delay === 3000 ? (polls.push(callback), 0) : nativeTimeout(callback, delay, ...args);
    let requests = 0, release;
    w.fetch = async (_url, options) => {
      requests++;
      assert.equal(options.cache,'no-store');
      return new Promise(resolve => {release=resolve;});
    };
    w.eval(app);
    const draft=w.document.querySelector('[name=draft]');draft.value='unsaved draft';draft.focus();
    assert.equal(polls.length,1);polls.shift()();assert.equal(requests,1);assert.equal(polls.length,0,'A slow request cannot overlap another poll');
    const status = state => ({ok:true,json:async()=>({data:{total_images:2,compressed_images:1,pending_images:1,saved_bytes:100,background_task:{status:state,total:2,checked:1}}})});
    release(status('running'));
    await waitFor(()=>polls.length===1,'running compression progress');
    assert(w.document.querySelector('#bg-task-progress-text').textContent.includes('Reviewed 1 / 2'));
    assert.equal(w.document.querySelector('#img-stat-saved').textContent,'100 bytes');
    w.fetch=async()=>{throw new Error('offline');};polls.shift()();
    await waitFor(()=>polls.length===1,'compression retry after network error');
    assert(w.document.querySelector('#image-compression-connection').textContent.includes('temporarily unavailable'));
    w.fetch=async()=>status('completed');polls.shift()();
    await waitFor(()=>w.document.querySelector('#bg-task-progress-text').textContent.includes('completed'),'terminal compression state');
    assert.equal(polls.length,0,'Completed tasks stop polling');
    assert.equal(draft.value,'unsaved draft');assert.equal(w.document.activeElement,draft,'Progress preserves settings and focus');
  } finally {compression.window.close();}

  const mcpLogs = new JSDOM(`<body class="layout-app"><section class="mcp-logs-panel" data-mcp-filter="warnings" data-warn-count="1" data-tool-count="1" data-total-count="2"><div class="mcp-filter-group"><button type="button" class="mcp-filter-pill is-active" data-mcp-filter-btn="warnings" aria-pressed="true">Warnings+</button><button type="button" class="mcp-filter-pill" data-mcp-filter-btn="tools" aria-pressed="false">Tool calls</button><button type="button" class="mcp-filter-pill" data-mcp-filter-btn="all" aria-pressed="false">All</button></div><table class="table mcp-log-table"><tbody><tr class="mcp-log-row is-level-warn" data-log-level="warn" data-log-tool="0" data-mcp-log-row="mcp-log-detail-1" tabindex="0" aria-expanded="false"><td class="mcp-col-status"><span class="mcp-status-wrap"><button type="button" class="mcp-status-badge is-warn" data-mcp-status-btn><span class="mcp-status-code">405</span><span class="mcp-status-bang">!</span></button><span class="mcp-status-popover" hidden><strong>405 Method Not Allowed</strong><span>SSE probe unsupported</span></span></span></td></tr><tr class="mcp-log-detail-row" id="mcp-log-detail-1" hidden><td>Detail 1</td></tr></tbody></table></section></body>`, {url:'https://reader.test/admin',runScripts:'outside-only',pretendToBeVisual:true});
  try {
    const w = mcpLogs.window;
    w.eval(app);
    const panel = w.document.querySelector('.mcp-logs-panel');
    assert.equal(panel.getAttribute('data-mcp-filter'), 'warnings');
    w.document.querySelector('[data-mcp-filter-btn="all"]').click();
    assert.equal(panel.getAttribute('data-mcp-filter'), 'all');
    assert.equal(w.document.querySelector('[data-mcp-filter-btn="all"]').getAttribute('aria-pressed'), 'true');
    assert.equal(w.document.querySelector('[data-mcp-filter-btn="warnings"]').getAttribute('aria-pressed'), 'false');
    const pop = w.document.querySelector('.mcp-status-popover');
    assert.equal(pop.hidden, true);
    w.document.querySelector('[data-mcp-status-btn]').click();
    assert.equal(pop.hidden, false, 'Clicking status badge ! opens status meaning popover');
    assert.equal(w.document.getElementById('mcp-log-detail-1').hidden, true, 'Status badge click does not toggle detail row');
    w.document.querySelector('tr[data-mcp-log-row]').click();
    assert.equal(w.document.getElementById('mcp-log-detail-1').hidden, false, 'Clicking log row expands detail row');
    assert.equal(w.document.querySelector('tr[data-mcp-log-row]').getAttribute('aria-expanded'), 'true');
    await new Promise(resolve => setTimeout(resolve, 0));
  } finally {mcpLogs.window.close();}

  const plain = await page('# 中文标题\n\nHello 0123 **bold** $x^2$ and [a link](https://example.com).\n\nFootnote[^1]\n\n[^1]: Details');
  try {
    assert.deepEqual(plain.requests, [], 'Ordinary math notes do not load diagram engines');
    assert(plain.w.document.querySelector('.katex'), 'Math still renders');
    assert(plain.w.document.querySelector('.katex math'), 'Generated mathematical semantics survive sanitization');
    assert(plain.w.document.querySelector('.katex annotation').textContent.includes('x^2'));
    assert.equal(plain.w.document.querySelector('.image-viewer').getAttribute('aria-modal'), 'true');
    assert.equal(plain.w.document.querySelector('[data-share-tab]').getAttribute('aria-pressed'), 'true');
    assert.equal(plain.w.document.querySelector('[data-share-tab]').hasAttribute('aria-selected'), false);
    const heading = plain.w.document.querySelector('.markdown-body h1');
    assert.equal(heading.id, '中文标题');
    assert.equal(heading.tabIndex, -1);
    plain.w.document.querySelector('.share-toc-link').click();
    assert.equal(plain.w.document.activeElement, heading, 'TOC moves keyboard focus to its real target');
    assert.equal(plain.w.document.querySelector('[data-viewer-download]').tagName, 'BUTTON');
    const picture = plain.w.document.createElement('img');
    picture.alt = 'Keyboard image'; picture.src = '/image.png';
    plain.w.document.querySelector('.markdown-body').append(picture);
    await delay(20);
    assert.equal(picture.tabIndex, 0);
    picture.focus();
    picture.dispatchEvent(new plain.w.KeyboardEvent('keydown', {key: 'Enter', bubbles: true}));
    const viewer = plain.w.document.querySelector('.image-viewer');
    const close = viewer.querySelector('button[data-viewer-close]');
    assert.equal(viewer.hidden, false);
    assert.equal(plain.w.document.activeElement, close);
    assert.equal(close.parentElement.className, 'image-viewer-ui');
    assert.equal(viewer.querySelector('.image-viewer-more, [data-viewer-rotate-cw], [data-viewer-rotate-ccw]'), null);
    assert.equal(viewer.querySelector('.image-viewer-thumb').getAttribute('aria-pressed'), 'true');
    const last = viewer.querySelector('.image-viewer-thumb'); last.focus();
    last.dispatchEvent(new plain.w.KeyboardEvent('keydown', {key: 'Tab', bubbles: true, cancelable: true}));
    assert.equal(plain.w.document.activeElement, close);
    close.click();
    await delay(250);
    assert.equal(plain.w.document.activeElement, picture);
    assert.equal(viewer.hidden, true);
    assert.equal(plain.renders(), 1);
    plain.w.dispatchEvent(new plain.w.Event('load'));
    plain.w.dispatchEvent(new plain.w.Event('sps:markdown-ready'));
    await delay(40);
    assert.equal(plain.renders(), 1, 'Late load events do not rebuild the note');
    await plain.navigate('```dot\ndigraph { A -> B }\n```');
    assert.deepEqual(plain.requests, ['viz.js', 'full.render.js']);
    assert(plain.w.document.querySelector('.md-diagram svg'), 'Diagram on a later note renders');
    await plain.navigate('```dot\ndigraph { C -> D }\n```');
    assert.equal(plain.requests.length, 2, 'Libraries are reused after navigation');
    assert.equal(plain.errors.length, 0, String(plain.errors));
  } finally { plain.close(); }

  const boldMath = await page('## Plain heading\n\n## **Bold heading**\n\n- **$p_0 \\in x(A)$**: condition\n- **$x$**，next\n- **text $x$**: next\n- `$x$` and \\*\\*$x$\\*\\*');
  try {
    const body = boldMath.w.document.querySelector('.markdown-body');
    const items = body.querySelectorAll('li');
    for (const item of Array.from(items).slice(0, 3)) {
      assert(item.querySelector('strong .katex'), 'Bold math renders inside emphasis');
      assert(!item.textContent.includes('**'), 'Emphasis markers are not displayed');
    }
    assert(body.querySelector('code').textContent.includes('$x$'), 'Code remains literal');
    assert(body.lastElementChild.textContent.includes('**'), 'Escaped markers remain literal');
  } finally { boldMath.close(); }

  const adjacentBoldSource = [
    String.raw`#### **Underdamped (****$\omega_0 > \gamma$** **)**`,
    String.raw`#### **Overdamped (****$\gamma > \omega_0$** **)**`,
    String.raw`#### **Critically damped (****$\omega_0 \simeq \gamma$** **)**`,
    '#### **Underdamped (**\u200b**$\\omega_0 > \\gamma$** **)**',
    '#### **Underdamped (**\u200b**$\\omega_0 > \\gamma$**\u200b**)**',
    '**foo (****bar** **)**',
    '`**Underdamped (****$\\omega_0 > \\gamma$** **)**`',
    String.raw`$a^{****}$`,
    '****',
  ].join('\n\n');
  const adjacentBold = await page(adjacentBoldSource);
  try {
    const body = adjacentBold.w.document.querySelector('.markdown-body');
    const headings = Array.from(body.querySelectorAll('h4'));
    assert.equal(headings.length, 5, 'All five bold-math headings render as h4');
    for (const h4 of headings) {
      assert(h4.querySelector('strong'), 'Heading text remains bold');
      assert(h4.querySelector('.katex'), 'Inline math inside heading renders');
      assert.equal(h4.querySelectorAll('.katex-error').length, 0, 'No KaTeX errors in heading');
      assert(!h4.textContent.includes('*'), `No literal asterisks in heading: ${h4.textContent}`);
    }
    const tocLabels = Array.from(adjacentBold.w.document.querySelectorAll('.share-toc-link .share-toc-text'), el => el.textContent);
    assert.equal(tocLabels.length, 5, 'TOC includes all five headings');
    for (const label of tocLabels) {
      assert(!label.includes('*'), `No literal asterisks in TOC label: ${label}`);
    }
    const fooPara = Array.from(body.querySelectorAll('p')).find(p => p.textContent.includes('foo'));
    assert(fooPara && fooPara.querySelector('strong'), 'Adjacent bold prose renders as strong');
    assert(!fooPara.textContent.includes('*'), `No literal asterisks in bold prose: ${fooPara.textContent}`);
    assert.equal(
      body.querySelector('code').textContent,
      String.raw`**Underdamped (****$\omega_0 > \gamma$** **)**`,
      'Code span preserves literal adjacent asterisks'
    );
    const katexAnnotations = Array.from(body.querySelectorAll('.katex annotation'), el => el.textContent);
    assert(katexAnnotations.includes('a^{****}'), 'Math expression preserves literal **** inside TeX');
    assert(body.querySelector('hr'), 'Standalone **** thematic break still renders as <hr>');
    assert.equal(
      adjacentBold.w.document.querySelector('.markdown-source').value,
      adjacentBoldSource,
      'Original Markdown source remains unchanged'
    );
  } finally { adjacentBold.close(); }

  const curlyMath = await page(String.raw`The frame satisfies $\begin{cases}e_1'=\kappa e_2\\e_2'=-\kappa e_1+\tau e_3\\e_3'=-\tau e_2\end{cases}$.`);
  try {
    const body=curlyMath.w.document.querySelector('.markdown-body');
    const delimiter=body.querySelector('.delimsizing.mult');
    assert.equal(delimiter.querySelectorAll('svg').length,1,'Markdown sanitization keeps the single curly SVG');
    assert(delimiter.querySelector('path').getAttribute('d').endsWith(' Z'),'The complete continuous outline survives sanitization');
    assert(!delimiter.querySelector('.delimsizinginner'),'No font pieces remain in the large brace');
    assert(curlyMath.w.document.querySelector('.markdown-source').value.includes('cases'),'The original formula source remains intact');
  } finally { curlyMath.close(); }

  // SiYuan's exported Markdown may contain HTML entities inside TeX tokens.
  // Test the full Markdown-it -> KaTeX -> sanitizer path, without touching prose/code.
  const entityMathSource = [
    String.raw`$\frac{\partial^2 U}{\partial x^2}&lt;0$`,
    String.raw`$\frac{\partial^2 U}{\partial x^2}&gt;0$`,
    String.raw`$a&#60;b$ and $c&#x3E;d$`,
    String.raw`$$\begin{aligned}a &amp;= b \\ c &amp;= d\end{aligned}$$`,
    String.raw`$$\begin{aligned}p &#38;= q \\ r &#x26;= s\end{aligned}$$`,
    String.raw`$x<y$ and $x>y$`,
    String.raw`$\text{&lt;b&gt;}$`,
    'Outside math: &lt; is ordinary Markdown, while `&lt;` is literal code.',
  ].join('\n\n');
  const entityMath = await page(entityMathSource);
  try {
    const body = entityMath.w.document.querySelector('.markdown-body');
    const formulas = Array.from(body.querySelectorAll('.katex annotation'), el => el.textContent);
    const expected = [
      String.raw`\frac{\partial^2 U}{\partial x^2}<0`,
      String.raw`\frac{\partial^2 U}{\partial x^2}>0`,
      'a<b', 'c>d',
      String.raw`\begin{aligned}a &= b \\ c &= d\end{aligned}`,
      String.raw`\begin{aligned}p &= q \\ r &= s\end{aligned}`,
      'x<y', 'x>y',
      String.raw`\text{<b>}`,
    ];
    assert.deepEqual(formulas, expected, 'Entities are decoded only for KaTeX formula tokens');
    assert.equal(body.querySelectorAll('.katex-error').length, 0, 'Escaped comparisons do not cause red KaTeX errors');
    assert.equal(body.querySelectorAll('.katex-block').length, 2, 'Both aligned block formulas render');
    assert.equal(body.querySelectorAll('b').length, 0, 'Formula content cannot inject HTML tags');
    assert.equal(body.querySelector('code').textContent, '&lt;', 'Code outside math keeps literal HTML entities');
    assert.equal(entityMath.w.document.querySelector('.markdown-source').value, entityMathSource, 'Original Markdown source remains unchanged');
    assert.deepEqual(entityMath.requests, [], 'Simple math does not load diagram libraries');
    assert.equal(entityMath.errors.length, 0, String(entityMath.errors));
  } finally { entityMath.close(); }
  const images = await page([
    '<img src="/assets/sized.png" style="width: 400px; height: 300px" onerror="alert(1)">',
    '<img src="/assets/width.png" style="width: 280px">',
    '<img src="/assets/small.png" width="120">',
    '<img src="/assets/relative.png" style="width: 50%; height: 200px">',
    '![square](/assets/square.png)',
    '![emoji](/emojis/smile.png)',
  ].join('\n\n'));
  try {
    const image = name => images.w.document.querySelector(`.markdown-body img[src$="/${name}.png"]`);
    const sized = image('sized');
    assert.equal(sized.style.width, '400px');
    assert.equal(sized.style.height, '300px');
    assert.equal(sized.style.aspectRatio, '400 / 300');
    assert(!sized.hasAttribute('onerror'), 'Image event handlers are removed');
    assert(sized.hasAttribute('data-sps-sized-pair'));
    assert(image('width').hasAttribute('data-sps-sized-image'));
    assert(image('small').hasAttribute('data-sps-sized-image'));
    assert(!image('relative').hasAttribute('data-sps-sized-pair'), 'Relative sizes are not treated as pixel pairs');
    assert(!image('square').hasAttribute('data-sps-sized-image'), 'Unsized images keep their default styling');
    assert(!image('smile').hasAttribute('data-sps-sized-image'), 'Emoji keep their own styling');
    image('width').dispatchEvent(new images.w.Event('error'));
    assert.equal(images.w.document.querySelector('.missing-attachment').textContent, 'Attachment not found');
    assert(!image('width'), 'A broken image is replaced by a quiet notice');
    image('square').click();
    assert.equal(images.w.document.querySelector('[data-viewer-img]').src, 'https://reader.test/assets/square.png', 'Viewer uses the original image');
    await images.navigate('<img src="/assets/new.png" style="width: 240px">');
    const next = image('new');
    assert(next.hasAttribute('data-sps-sized-image'), 'Newly navigated notes preserve their explicit sizes');
  } finally { images.close(); }

  const cases = [
    ['mermaid', 'graph LR\nA-->B', ['mermaid.min.js']],
    ['', 'graph LR\nA-->B', ['mermaid.min.js']],
    ['mindmap', '- Root\n  - Child', ['mermaid.min.js']],
    ['echarts', '{"series":[{"type":"bar","data":[1,2]}]}', ['echarts.min.js']],
    ['abc', 'X:1\nT:Test\nM:4/4\nK:C\nCDEF|', ['abcjs-basic-min.js']],
    ['graphviz', 'digraph { A -> B }', ['viz.js', 'full.render.js']],
    ['flowchart', 'st=>start: Start\ne=>end: End\nst->e', ['raphael.min.js', 'flowchart.min.js']],
    ['plantuml', '@startuml\nAlice -> Bob: hello\n@enduml', []],
  ];
  for (const [language, source, expected] of cases) {
    const fixture = await page('```' + language + '\n' + source + '\n```');
    try {
      assert.deepEqual(fixture.requests, expected, language || 'unlabelled Mermaid');
      assert.equal(fixture.renders(), 1);
      assert.equal(fixture.errors.length, 0, String(fixture.errors));
      assert(fixture.w.document.querySelector('.md-diagram, .mermaid'), `${language} is enhanced`);
      assert(Array.from(fixture.w.document.querySelectorAll('img')).every(image => !image.getAttribute('src') || image.src.startsWith('data:') || new URL(image.src).origin === fixture.w.location.origin), `${language}: diagram source never enters an external image URL`);
      if (language === 'plantuml') assert(fixture.w.document.querySelector('.md-diagram').textContent.includes(source));
    } finally { fixture.close(); }
  }
  const untrustedMath = await page('<math><mtext>UNTRUSTED_MATH</mtext></math>\n\n<span data-sps-trusted-math="fake">FAKE_PLACEHOLDER</span>\n\n$x^2$');
  try {
    assert.equal(untrustedMath.w.document.querySelectorAll('math').length, 1, 'Only generated mathematical content enters the page');
    assert(!untrustedMath.w.document.querySelector('.markdown-body').textContent.includes('FAKE_PLACEHOLDER'));
    assert.equal(untrustedMath.w.document.querySelector('.katex math').querySelector('annotation').textContent, 'x^2');
  } finally { untrustedMath.close(); }
  const blockRefNote = await page('### **Definition** <span id="20261119083945-cy31h7h" class="sps-block-anchor"></span>\n\nAn orientation of $S$.\n\nSee [definition](#20261119083945-cy31h7h).');
  try {
    const body = blockRefNote.w.document.querySelector('.markdown-body');
    const anchorSpan = blockRefNote.w.document.getElementById('20261119083945-cy31h7h');
    assert(anchorSpan && anchorSpan.classList.contains('sps-block-anchor'), 'Injected block anchor span survives sanitization');
    assert.equal(anchorSpan.closest('h3').textContent.trim(), 'Definition', 'Block anchor span adds no visible characters to heading');
    assert.equal(blockRefNote.w.document.querySelector('.share-toc-link .share-toc-text').textContent.trim(), 'Definition', 'TOC heading label stays clean');
    assert(body.querySelector('a[href="#20261119083945-cy31h7h"] + .sps-block-ref-action'), 'Rendered block ref gets preview action button');
  } finally { blockRefNote.close(); }
  const mixed = await page('```echarts\n{"series":[]}\n```\n\n```dot\ndigraph { A -> B }\n```', {slowGraphviz: true});
  try {
    assert(mixed.events.indexOf('echarts-rendered') >= 0);
    assert(mixed.events.indexOf('echarts-rendered') < mixed.events.indexOf('graphviz-loaded'), 'A slow graph library does not hold up ECharts');
    assert(mixed.w.document.querySelector('.md-diagram--graphviz svg'), 'Graphviz still completes');
  } finally { mixed.close(); }

  const failed = await page('```mermaid\ngraph LR\nA-->B\n```', {failMermaid: true});
  try {
    await waitFor(() => failed.w.document.querySelector('.md-diagram--mermaid pre'), 'local Mermaid failure fallback');
    assert(failed.w.document.querySelector('.md-diagram--mermaid').textContent.includes('A-->B'));
    assert.equal(failed.w.document.querySelector('.md-diagram--mermaid').querySelectorAll('img').length, 0);
  } finally { failed.close(); }
  // Validate the real bundled Graphviz exports as well as the loader fixtures.
  // This build attaches render/Module to Viz, not to the window object.
  const graphvizDom = new JSDOM('<body></body>', {runScripts: 'outside-only'});
  try {
    const w = graphvizDom.window;
    for (const file of ['viz.js', 'full.render.js']) w.eval(fs.readFileSync(path.join(assets, 'vendor', file), 'utf8'));
    assert.equal(typeof w.Viz.render, 'function');
    const svg = await new w.Viz().renderSVGElement('digraph { A -> B }');
    assert.equal(svg.tagName.toLowerCase(), 'svg');
  } finally { graphvizDom.window.close(); }
  console.log('Frontend passed: core math, Chinese TOC focus, button semantics, download control, single rendering, navigation, eight diagram loading cases and real Graphviz SVG rendering.');
})().catch(error => { console.error(error); process.exitCode = 1; });
