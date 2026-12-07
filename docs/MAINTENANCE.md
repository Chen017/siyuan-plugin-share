# 工程维护指南

本文面向开发者及后续维护本项目的 AI Agent。用户安装、配置和手动备份步骤以根目录 README 为准；PDF 行为详见 [PDF 文档](GUEST_PDF_EXPORT.md)，上传和迁移约束详见 [上传保护](UPLOAD_SAFETY.md)，界面决策详见 [界面记录](UI_REFINEMENT.md)。修改实现时同步检查这些文档。文档描述当前约束和操作入口；阶段性验证数字、交付待办和旧分支状态留在提交、CI 或审核报告中，不持续追加到维护指南。不要把历史兼容或保护代码当作无用代码直接删除。

## 结构与边界

- `index.js`、`index.css`、`plugin.json`、`i18n/` 是思源插件，不需要构建；它通过 API 将分享和资源同步到固定的 `https://note.etalib.space`。插件的 `resources/controls.*` 打包时取自服务器的同名文件，修改后应验证两端。用户在界面设置 API key，不能切换或修改站点地址。
- `php-site/index.php` 是服务端入口和路由；`database.php`、`legacy-cleanup.php` 管理 SQLite 初始化与迁移；`sync.php`、`storage.php`、`upload-safety.php` 处理同步与文件生命周期。`share-access.php`、`share-assets.php`、`reader.php` 负责访问、附件和阅读器；`admin*.php` 是后台；`pdf-*.php` 与 `assets/pdf-*` 实现 PDF 访问与生成。
- `php-site/assets/` 是阅读器 CSS/JS；`assets/vendor/` 和 `php-site/vendor/` 是随项目分发的依赖，不能只按文件名判断未使用。字体来源和 PDF 依赖的许可、版本在相应目录记录。`resources/fonts/` 是字体生成输入，不是部署数据。
- `scripts/package.py` 生成插件和服务器 ZIP；服务器 ZIP 不含实例配置和运行数据。`scripts/prepare-config.sh`、`backup-data.sh`、`data-snapshot.php` 和根目录 `backup-volumes.sh` 用于配置、备份与校验。Docker 镜像会压缩自有前端资源；服务器 ZIP 保留源码资源。
- `tests/` 使用临时数据，`.test-output/` 是本地输出并被 Git 忽略。`php-site/storage/`、`php-site/uploads/` 是持久数据，不应作为清理遗留文件删除；`php-site/config.php` 是实例配置，更新时保留。

### GitHub 管理员登录

GitHub OAuth 使用服务端私有 JSON 文件 `/run/siyuan-share/github-oauth.json`，该文件必须从仓库和 Docker 构建目录之外只读挂载，且只允许 PHP worker 读取。JSON 字段为 `client_id`、`client_secret`、`callback_url`、`github_user_id` 和现有管理员的 `local_user_id`；后两者均为数字 ID。回调 URL 必须使用 HTTPS，路径为 `/auth/github/callback`。Client Secret、access token、OAuth code 均不能提交、写入镜像或打印到日志；外层反向代理也必须关闭回调路径的访问日志。注册 GitHub OAuth App 时不要启用回调通配符，不需要请求 repository scope。

私有文件挂载并重启容器后，登录页先同时提供 GitHub 和密码登录。确认绑定的 GitHub 账号能登录既有管理员后，才将 SQLite `settings` 的 `admin_auth_mode` 设为 `github`；这会拒绝所有密码登录及密码会话，GitHub 会话仍有效。设置为 GitHub 后，即使私有文件丢失或格式错误也不会恢复密码登录；应从私有备份恢复配置。GitHub 会话在管理员被禁用、身份配置或 Secret 改变时失效；旧分享密码和插件 API key 不受此开关影响。应用没有长期保存 GitHub access token。修改前备份数据库、上传文件和私有配置，并验证恢复方式；不要把私有配置放进公开备份或构建产物。

本地 OAuth 测试使用隔离的 GitHub 响应夹具：`python tests/github-auth.py --php /path/to/php`。生产启用前还须通过真实 GitHub 验证授权、反向代理日志和登录。需要恢复密码登录时，由服务器操作者离线备份后，将 `admin_auth_mode` 改为 `password`，再重启应用并检查；这会重新允许旧密码，只有在明确需要恢复时才执行。

安全边界：旧管理员密码哈希及兼容登录代码仍然存在；`admin_auth_mode` 缺失、为空或为 `password` 时会重新允许密码登录。部署的核心数据快照包含 `admin_auth_mode`；恢复旧数据库或回滚旧代码后仍应核对认证状态和私有配置挂载。OAuth 私有文件不在常规备份中，应另行安全保存。插件 API key 独立于 GitHub 登录，可调用同步接口并修改或删除分享；不要把它视为只读凭据。

站点会话使用 30 天 Cookie 和 PHP 垃圾回收配置，但没有严格的服务端绝对有效期。撤销 GitHub 授权或修改 GitHub 密码不会自动撤销已经建立的站点会话；更换 OAuth Client Secret 并同步更新私有配置会使现有 GitHub 会话失效。普通退出只终止当前会话。

图片尺寸由 `exportDocMarkdown` 请求思源的 `imgTag` 导出：思源 3.3.0 起可将图片节点的尺寸放进 HTML `style`。服务端 Parsedown 和浏览器 Markdown 渲染都须保留正常尺寸，同时继续清理危险属性；附件路径仍须经过既有收集与重写。已有分享只有重新同步后才能获取以前未导出的尺寸，旧版思源可能只返回普通 Markdown 图片。阅读器优先使用显式宽高，并限制图片不超过容器；无尺寸图片保留原有展示规则，图片查看器仍使用原图。

笔记本第一层中有子文档的节点按显示顺序循环使用 12 种低饱和配色，子树分支线、节点以及选中、按下和聚焦状态使用相应颜色；课程分组本身没有背景色。分组标题在各自范围内吸顶，第二层有子文档的节点在课程标题下方吸顶；无子文档的节点和文档分享不启用分组样式。颜色由顺序决定，插入或调整前面的分组会改变后续颜色。`tests/tree-groups.cjs` 覆盖配色、两级吸顶、点击与选中状态。

插件升级后，每个已有分享首次同步会重新导出全部范围内文档，再按远端快照计算增量，避免仅按更新时间跳过旧图片尺寸。附件读取失败时，增量同步保留所有已有线上附件并提示用户；非增量更新已有分享仍停止提交，以免误删。成功更新后只重试有缺失附件的文档，取消、上传失败或不支持 `imgTag` 的内核不会提前标记迁移完成。阅读器对加载失败的普通图片显示低调提示，不影响其他图片的查看器。

同时指定数值或像素宽高时，阅读器保留这两个值表达的比例并在窄容器中等比缩放；百分比、`em`、`calc()`、仅设高度或带特殊 `min-width` / `max-width` 的自定义 HTML 不作相同转换，其窄屏效果需要单独检查。思源常见的像素宽度导出不依赖此转换。

深色主题为普通 SVG 图片及查看器提供浅色底，浅色主题的 SVG 查看器和两种主题的 SVG 缩略图使用白底；不改写 SVG 颜色或文件，也不作用于表情；透明底白色线条的 SVG 可能需要单独调整。`tests/image-sizing.cjs` 覆盖主题、尺寸和查看器。

### 服务端图片优化

- **上传与发布**：上传先按原始字节完成校验、配额检查和文件代际提交，响应结束后启动后台优化；压缩不占用上传事务的 SQLite 写锁。首次提交后大小可能暂时仍为原始值，优化成功后再更新附件、分享和用户实际占用。客户端原始 `asset_hash` 始终保留。
- **格式与质量**：普通静态 PNG 优先使用 `pngquant --quality=75-90`，这是有损调色板量化，不能保证每张图肉眼无差异；缺少工具或量化失败时可用 GD 无损重编码。JPEG 使用保留元数据的 `jpegoptim` 无损优化，WebP 使用 `cwebp -lossless -exact -metadata all`。不再用 GD 对 JPEG/WebP 进行反复有损重编码。Docker 安装三种 CLI 工具和 GD/WebP 支持；非 Docker 安装缺少安全编码器时保留原文件，任务报错并允许重试。
- **保护边界**：格式须与扩展名匹配；APNG、动画 WebP、带需保护的 PNG 色彩/方向元数据、超出 1600 万像素或可用 PHP 内存预算的图片保持原样并标为已检查。编码器每张图限时 20 秒，输出必须保持格式、宽高且严格更小。像素上限是资源保护值，不能替代进程或容器内存限制。
- **历史附件与回滚**：只压缩副本，之后在 `ShareFileWrite` 事务中重查原记录和文件哈希，使用新代际发布；并发同步导致的过期记录直接跳过。更新附件大小与分享、用户配额一并提交；SQL 失败保留旧附件。只回收被替换且已无引用的文件。
- **后台任务**：管理页仅提供启动/停止操作，关闭网页后继续；任务 ID、状态文件锁和持有至进程退出的 worker 文件锁防止重复执行。停止请求由 worker 在当前图片处理完后执行，不向可重用的 PID 发信号；已失去 worker 锁的任务显示失败。每张图更新进度，每轮游标前进，缺失/失败图片每轮最多尝试一次，留待下轮重试；运行期间新提交的图片也会纳入。`Smaller images` 只统计确实变小的图片，保留原样的图片计入已检查，不称为已压缩。
- **维护入口**：`php scripts/compress-images.php /path/to/php-site --limit=20` 使用同一套任务锁及处理循环，`--limit` 范围 1–1000；退出码 1 表示未全部处理成功或已有任务。它直接使用真实应用入口，不依赖测试生成的 `bootstrap.php`。工具只允许可信本机操作者使用。
- **界面规范**：面板复用现有 `card`、`settings-form`、按钮及语义颜色，保持纯英文；进度用具名 `progress` 与 live status，轮询不重载整页，不丢弃其他设置的未保存输入。连接异常有可见反馈。

### 存储巡检与未引用资源清理

- **分级隔离**：`/admin` 中的 `Storage maintenance` 与 `storage-cleanup.php` 将可清理项分为三类：A 类（未在 `share_assets` 引用的物理孤儿文件、无主分享目录、过期 `chunks`/`staging`/`share_uploads` 及过期空闲 `.locks/*.lock`）可安全清理；B 类（未删除分享中 `share_docs` 正文、`icon` 与自定义 `:emoji:` 均未引用的 `share_assets`）仅展示列表供管理员勾选并二次确认后删除；C 类（断链数据库记录与软删除回收站占用）提供只读诊断及断链元数据清理。
- **引用识别与并发保护**：逻辑引用同时覆盖 Markdown/HTML URL、URL 解码、`share_docs.icon`、自定义 `:emoji:` 解析及保守字面匹配，软删除分享（`deleted_at IS NOT NULL`）不纳入 B 类清理。物理清理遵循冷却期（默认 30 分钟，`--grace` 可覆盖；锁文件默认 24 小时，`--lock-ttl` 可覆盖）、`lock_upload_session` 互斥与删前二次查库；逻辑/断链删除使用 `ShareFileWrite` / SQLite `BEGIN IMMEDIATE` 事务校验 `shares.revision` 后提交，并同步重算分享与用户配额，共享同一 `file_path` 的跨分享文件不会误删。
- **维护入口**：`php scripts/cleanup-storage.php /path/to/php-site --inspect` 输出并保存巡检报告，`--clean-physical` 仅执行安全的 A 类物理清理。巡检结果保存在 `storage/storage-cleanup-report.json`，不修改 SQLite 表结构。

## 开发、测试与构建

需要 Git、Python 3.11、Node.js 24、PHP 8.3（含 PDO SQLite 等扩展）；容器测试另需 Docker Engine/Compose。DOM 与 PDF 验证依赖隔离安装，不要求在仓库根目录增加 Node 应用：

```sh
mkdir -p .test-output/reader-test .test-output/pdf-selection
npm install --prefix "$PWD/.test-output/reader-test" --no-save --ignore-scripts jsdom@27.4.0 jspdf@4.0.0
python -m pip install pypdfium2==5.14.0
export NODE_PATH="$PWD/.test-output/reader-test/node_modules"
python tests/run.py --php /path/to/php-8.3
python tests/image-compression.py --php /path/to/php-8.3
for test in plugin frontend reader-ui pdf-ui controls footnotes; do node "tests/$test.cjs"; done
node tests/pdf-text-layer.cjs .test-output/pdf-selection
python tests/pdf-text-layer.py .test-output/pdf-selection
python tests/package.py
python tests/release-tag.py
python tests/plugin-release-plan.py
node tests/release-workflow.cjs
python tests/docs.py
python tests/browser-ui.py --browser /path/to/chromium
NODE_PATH="$PWD/.test-output/reader-test/node_modules" node tests/render-security.cjs
```

在 Python 虚拟环境中安装 PDFium 可避免更改全局环境；在 Windows PowerShell 设置 `NODE_PATH` 使用 `$env:NODE_PATH = '<绝对路径>'`。PHP CLI 测试需要可用的本机回环端口。若 Windows 临时路径含 `#!` 导致 PHP 配置解析失败，可将 `TEMP` 和 `TMP` 指向项目内普通路径，再重新运行。未提供 `--browser` 时，真实 PDF 浏览器下载测试会跳过。需要组合 UI/PDF 验证时，安装与 PHP CI 相同的独立 Playwright，并指定本机 Chromium：

```sh
npm install --prefix "$PWD/.test-output/browser-test" --no-save --ignore-scripts playwright@1.56.1
export SIYUAN_PLAYWRIGHT_MODULE="$PWD/.test-output/browser-test/node_modules/playwright"
export SIYUAN_BROWSER_EXECUTABLE=/path/to/chromium
export SIYUAN_CHROMIUM_EXECUTABLE="$SIYUAN_BROWSER_EXECUTABLE"
python tests/run.py --php /path/to/php-8.3 --browser
```

PowerShell 同样使用 `$env:变量名` 设置这些绝对路径。`--php` 不验证 Nginx；容器模式见下方命令。

设置 `SIYUAN_CHROMIUM_EXECUTABLE` 为 Chromium 可执行文件路径后运行 PHP 回归，可额外使用真实浏览器验证实际 SVG 附件的图片展示和直接打开时的脚本隔离。`tests/browser-ui.py` 不传 `--svg-url` 时检查六级标题、320px 宽度和 PDF 样式；无需 Playwright。PHP runner 可用 `--test test_方法名` 只运行指定用例，参数可以重复；交付前仍应运行完整回归。

图片尺寸的真实浏览器回归使用隔离安装的 Playwright：设置 `NODE_PATH` 指向其 `node_modules`，并设置 `SPS_TEST_BROWSER` 指向 Chromium 后运行 `node tests/image-sizing.cjs`。它验证明确指定的宽高在桌面和窄容器中保持比例；DOM 和 PHP 相关检查还在 `tests/frontend.cjs`、`tests/plugin.cjs`、`tests/runtime.php` 与 `tests/run.py` 中。

使用 `python tests/browser-ui.py --browser /path/to/chromium --mermaid` 可用真实浏览器检查流程图、时序图、甘特图和类图；测试使用本地捆绑文件，不发送图表源码到网络。

```sh
docker build --pull --no-cache -f php-site/Dockerfile -t siyuan-share:php83-test .
python tests/run.py --docker siyuan-share:php83-test
python tests/image-compression.py --docker siyuan-share:php83-test
bash -n scripts/*.sh backup-volumes.sh tests/backup-fixture.sh
python tests/deploy-guard.py
bash tests/backup-fixture.sh siyuan-share:php83-test
python scripts/package.py --output .test-output/package --version test
```

容器测试检查 Nginx/FPM、权限、健康状态和重启；备份夹具使用一次性数据。`tests/image-compression.py` 调用真实 PHP、GD/可用 CLI、一次性 SQLite 与文件，覆盖代际提交、失败回滚、哈希和配额、任务停止与重试、命令行入口及部署快照；本机模式还验证独立进程竞争与脱离请求的后台启动。Docker 模式验证镜像中的 CLI；真实 HTTP 启动与明暗主题 UI 接入既有 `tests/run.py --browser`。`tests/package.py` 检查 ZIP 完整性、PHP 包含关系、权限和隐私边界；仅打包成功不代表真实浏览器或思源客户端集成已经验证。图表、PDF、布局或客户端生命周期变化应运行对应专项及必要的真实浏览器/思源验证。

## CI、部署与发布

| 工作流 | 触发和职责 |
| --- | --- |
| `php83-regression.yml` | PR、手动或被调用。无缓存拉取并构建 PHP 镜像，验证打包、文档链接、发布标签、API、Nginx、SVG 和 PDF 真实浏览器预览及下载、备份及部署保护。 |
| `frontend-regression.yml` | PR、手动或被调用。检查语法与清单，运行插件和阅读器 DOM 回归、Markdown/Mermaid 异常输入、Chromium 标题与图表检查、PDFium 文字层检查及模拟发布；缓存 npm/pip 下载，不缓存测试结果。 |
| `deploy.yml` | `main` push 或手动触发；两套可复用回归通过后 SSH 部署。远端必须处于干净的 main（允许保留实例本地修改的 php-site/config.php），且远端 origin/main 必须等于通过测试的提交，否则拒绝部署。部署成功后比较最新正式 Release；插件有功能变更时调用发布工作流，不重复测试同一提交。 |
| `github-release.yml` | 手动触发或由部署工作流调用。手动发布先运行两套回归；自动发布复用部署前对同一提交的测试结果。校验版本、已有 Release 和 Tag；已有 Tag 必须指向本次提交，新 Tag 在归档构建后创建，两个 ZIP 上传到草稿后才公开。 |

PR 的两套回归与合并后的部署回归分别验证 PR 提交和实际 main 提交；不要简单删除后者。普通分支推送不自动测试，需要提前验证时可手动运行两套工作流；正式部署仍会完整测试。PHP 构建保留 `--pull --no-cache`，以覆盖新拉取的基础镜像及系统包。基础 PHP 镜像已带 mbstring、PDO 和 PDO SQLite，构建时先验证扩展可用，只编译缺失的 GD 和 zip；基础镜像变化时不得直接删除验证。CSS 压缩通过 `scripts/minify-css.cjs` 调用 clean-css，与原 CLI 使用同一引擎，避免额外的文件匹配与监听依赖。CI 和 VPS 各自在不同机器构建镜像：共享镜像需要额外存储、传输和权限，当前没有为此增加复杂度。CI 下载缓存不是依赖锁文件；npm 直接依赖版本已固定，传递依赖仍可能变化。

部署需要仓库 secrets `HOST`、`PORT`、`USERNAME`、`SSH_KEY`，以及远端工作流中指定的仓库、Docker 和锁文件路径。普通部署保留已保存的 PDF 设置；手动选项才会修改对应设置。现有操作者策略不保留自动回滚镜像或持久数据备份：部署仅暂停写入并比对临时指纹、SQLite 完整性及外键。核心快照固定附件/文档列以允许新增压缩字段；完整备份快照仍验证全部现有列，包含压缩元数据。手动备份流程与保留策略见 README；生产恢复时须结合对应数据、配置和镜像，不能假设仅回退镜像可撤销迁移。

自动发布比较最新正式 Release 的 Tag 与部署提交的插件代码、清单、语言、图标、许可、打包脚本和共享 controls 文件；仅文档或服务器变更不会触发。以源码 `plugin.json` 的主、次版本为系列，在该系列已有纯数字 Tag 之后分配补丁版本，写入 ZIP 内的 `plugin.json`，不改源码清单。若缺少最新 Release/Tag、查询失败，或当前提交已有待处理 Tag，流程会停止并要求检查，避免误发或重复发布。首次自动发布要求已有可解析的正式 Release。

手动发布时选择提交及版本；版本必须是有效 Tag 和安全文件名，预发布与 latest 不可同时选，版本输入不会自动更改 `plugin.json`。产物均为 `package.zip` 和 `php-site-<version>.zip`。发布失败时先检查 Actions 日志及 Release/Tag 状态：上传失败可能留下草稿和 Tag，核实资产和目标提交后人工处理草稿，再重试；不要盲目删除或移动已有 Tag。单独手动发布不会自动部署 VPS。

## 关键历史回归与修改风险

| 背景与修复原则 | 主要回归 |
| --- | --- |
| 同步失败时 SQL 回滚不能恢复已经覆盖的附件；现用新文件代际、提交后清理和会话锁。旧上传不得覆盖较新的访问设置。 | `tests/selected_fixes.py`、`tests/admin_ui.py`、`tests/run.py`；详见上传保护。 |
| 退役模块迁移保留管理员的笔记、密钥和被引用的附件；只有管理员 API key 可同步。分享访客限制已退役，但 PDF 访客配额独立保留。该个人实例没有需要迁移的普通用户账号和分享。 | `tests/legacy-migration.php`、`tests/run.py`、`tests/pdf_cookie.py`。 |
| 跨站图标不应获得思源 API Token，认证请求不跟随重定向。 | `tests/plugin.cjs`。 |
| 单站点迁移按目标地址选择旧配置，保留该站点 ID、密钥和同步缓存；其他站点配置移除。没有匹配地址时不复用别站密钥或分享缓存。更换密钥期间的旧响应不能覆盖当前状态。 | `tests/plugin.cjs`。 |
| 全新数据库使用随机初始管理员密码，记录在 PHP 日志中（默认容器日志），只保存密码哈希；并发初始化需序列化。首次登录必须设置不同密码，才能进入其他管理页面、生成密钥或使用已有 API key。已有管理员及密钥不重置。 | `tests/runtime.php` 验证随机密码与日志及重复初始化；`tests/run.py` 验证登录、强制改密和 API 限制。 |
| SVG 等主动附件需要正常作为图片预览，同时禁止其脚本访问网站；伪装成 PNG 的 SVG 也要隔离。SQLite 日志等运行时文件不应由 Nginx 静态访问。 | `tests/run.py`，其中真实浏览器和 Nginx 检查需要各自的运行环境。 |
| 六级 Markdown 标题要保持清晰层次，阅读页的后置 CSS 不得把三级标题缩回正文大小。 | `tests/browser-ui.py` 检查阅读、窄屏和 PDF 样式。 |
| 隐私保护：图表源码不应自动发给外部渲染服务；图表加载需保留公式、Markdown 和 PDF 表现。 | `tests/frontend.cjs` 及 `tests/pdf-*.cjs`。 |
| 旧版 Markdown 的特制链接与引用、旧版 Mermaid 的异常 Gantt 日期可能卡住渲染线程；已升级修复版本，来源和哈希保存在 `php-site/assets/vendor/RENDERER_DEPENDENCIES.md`。 | `tests/render-security.cjs` 对实际库执行带超时的异常输入，真实 PDF 浏览器测试覆盖公式和 Mermaid。 |
| PDF 可见排版与可选择文字层必须对齐；生成使用隔离容器和有限并发。 | `tests/pdf-text-layer.cjs`、`tests/pdf-text-layer.py`、`tests/pdf-browser.cjs`、`tests/pdf-long.cjs`。 |
| KaTeX 大型大括号与分组括号使用单个连续轮廓，网页及导出均不能出现断缝或接头凸起；导出时 KaTeX SVG 快照必须强制透明背景，防止被正文图片白底样式覆盖根号开方数、分式与下标；六级标题间距在阅读器和 PDF 中须保持一致。 | `tests/pdf-delimiter.cjs`、`tests/pdf-math.cjs`、`tests/heading-spacing.cjs`。升级 KaTeX 后运行 `node scripts/katex-continuous-delimiters.cjs`，如果上游结构改变，脚本会拒绝修改，需要重新审查。轮廓来自 KaTeX Size4 字形，许可见 `php-site/assets/vendor/KaTeX.LICENSE.txt`。 |
| 私有权限的源码检出不能让 Nginx 无法读取镜像内静态文件；上传必须继续经授权路由。 | Docker 构建时规范文件权限；`tests/run.py --docker` 检查容器与 Nginx。 |
| 原先已有 Tag 可指向不同提交，而 ZIP 却按当前提交生成；发布必须校验两者一致。 | `tests/release-tag.py` 使用真实轻量和注释 Tag。 |
| 增量同步（Update share）文档结构变动判定与全局扁平排序脱钩：在父级或笔记本中新增/移动文档时，思源树遍历生成的全局扁平 `sortOrder`（`0..N`）会向前发生连锁推移（Ripple effect）。不可将扁平 `localSortOrder !== remoteSortOrder` 直接作为判定单篇文档发生结构变化的条件，否则会导致同级及后续数十篇未修改文档全部被标记为结构变动并强制导出 Markdown，同时因 `metaHash` 漂移而在增量计划中被错误计入 `updatedDocs`。修复原则：在增量比对前通过 `alignScopeDocsWithRemoteSnapshot` 将本地扫描文档与远端快照已持久化的 `sortIndex` 与 `sortOrder` 对齐锚定；结构变化检测（`collectStructChangedDocIds`）优先依据 `parentId` 与 `sortIndex`（仅在远端完全缺失层级字段的极端兼容情况下降级），彻底消除骨牌式重新导出与虚假修改统计。 | `tests/plugin.cjs`。 |
| CI 曾在检查阅读器按钮对齐时出现间歇性失败；字体或布局变化可能发生在两次位置读取之间。浏览器测试等待字体并在同一帧读取两个按钮，仍要求实际位置和高度对齐。 | `tests/pdf-browser.cjs` 检查宽屏和窄屏布局。 |

## 排查与维护

- 测试失败：先区分依赖缺失、回环端口受限、临时目录和真正的断言失败；查看具体跳过项，不把跳过当通过。容器测试失败查看 Actions 构建和容器日志，勿连接生产数据重试。
- 部署停止：检查两套回归、远端 main 是否已变化、远端工作区是否干净、锁与健康检查；不要绕过提交一致性检查。预检失败时脚本尝试重新启动原容器；切换后的失败并不保证自动回滚。
- 发布停止：检查版本、已有 Tag 与草稿，并确认手动运行选择了正确提交；不要将其他提交生成的 ZIP 上传到已有 Tag。
- 依赖升级：先确认版本来源、许可、漏洞适用性和浏览器兼容，再运行受影响的阅读器、图表及 PDF 测试。第三方压缩文件不适合做无依据的手工修改；没有完整依赖清单或安全扫描时不要声称依赖无漏洞。
- Nginx 已明确拒绝 `storage/`，但与其他镜像层调整一样，仍需在真实容器中执行对应回归；不要只凭 PHP CLI 测试认定 Nginx 规则已验证。
- Mermaid 10.9.8 预打包文件内含 DOMPurify 3.4.2，后续版本有安全公告。部分公告需要 `IN_PLACE` 等特定使用条件，目前尚未完成对所有内嵌调用路径的适用性评估，不能宣称无风险；来源、版本和哈希见 `php-site/assets/vendor/RENDERER_DEPENDENCIES.md`。

## 公开地址与界面验证

公开分享地址使用 Site settings 的 `site_base_url`。普通部署不改写该值，也不信任未经配置的转发请求头。需要显式配置为 `https://note.etalib.space` 时，选择部署工作流的 `apply_public_url`；`scripts/configure-public-url.php` 只更新该地址，保留其他设置，拒绝 HTTP、凭据、查询和 fragment。对应行为测试在 `tests/admin_ui.py`。

网站语言、主题、动效、焦点和未保存编辑等当前规范统一见 [界面指南](UI_REFINEMENT.md)。`tests/pdf-ui.cjs` 通过 frontend Actions 执行；真实组合验收 `tests/ui-refinement-browser.cjs` 由 PHP Actions 的 `tests/run.py --browser` 调用。共享样式改动后运行 `node scripts/build-reader-css.cjs`，插件打包继续使用服务端同一份 `controls.*`。实机与辅助技术验证边界也在界面指南中记录。
