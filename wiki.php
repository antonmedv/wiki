<?php
const TITLE = 'Wiki';
const DB_PATH = __DIR__ . '/db/wiki.db';

$schema = <<<SQL
PRAGMA journal_mode = WAL;
PRAGMA busy_timeout = 5000;
PRAGMA synchronous = NORMAL;
PRAGMA cache_size = -64000;
PRAGMA foreign_keys = true;
PRAGMA temp_store = memory;

CREATE TABLE IF NOT EXISTS pages (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    ip TEXT NOT NULL,
    path TEXT NOT NULL,
    datetime TEXT NOT NULL,
    content TEXT NOT NULL
);
CREATE INDEX IF NOT EXISTS idx_pages_path_datetime ON pages(path, datetime DESC);
SQL;

$db = new PDO('sqlite:' . DB_PATH);
$db->exec($schema);
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
$page = urldecode(ltrim($path, '/'));

$sanitizedPage = str_replace(' ', '_', $page);
$sanitizedPage = mb_strtolower($sanitizedPage, 'UTF-8');
$sanitizedPage = preg_replace('/[^\p{L}\p{N}_-]/u', '-', $sanitizedPage);

if ($page !== $sanitizedPage) {
  header('Location: /' . $sanitizedPage, true, 301);
  exit;
}

$path = '/' . $sanitizedPage;
$ip = $_SERVER['REMOTE_ADDR'];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
  $content = $_POST['content'];
  $datetime = date('Y-m-d H:i:s');
  $stmt = $db->prepare('INSERT INTO pages (ip, path, datetime, content) VALUES (?, ?, ?, ?)');
  $stmt->execute([$ip, $path, $datetime, $content]);
}

$stmt = $db->prepare('SELECT datetime FROM pages WHERE path = ? ORDER BY datetime DESC LIMIT 1');
$stmt->execute([$path]);
$latest = $stmt->fetchColumn();

$at = $_GET['at'] ?? null;
$history = isset($_GET['history']);

if ($at) {
  $stmt = $db->prepare('SELECT content FROM pages WHERE path = ? AND datetime = ?');
  $stmt->execute([$path, $at]);
  $content = $stmt->fetchColumn();
} else {
  $stmt = $db->prepare('SELECT content FROM pages WHERE path = ? ORDER BY datetime DESC LIMIT 1');
  $stmt->execute([$path]);
  $content = $stmt->fetchColumn();
}
$title = $page;

if ($content) {
  preg_match('/^#[ \t]+(.+)$/m', $content, $matches);
  if (isset($matches[1])) $title = $matches[1];
} else {
  http_response_code(404);
  $content = 'Page not found';
}


function diff($old, $new)
{
  if ($old === $new) return "[no changes]";

  $oldLines = $old === '' ? [] : explode("\n", $old);
  $newLines = $new === '' ? [] : explode("\n", $new);

  $start = 0;
  while (isset($oldLines[$start], $newLines[$start]) && $oldLines[$start] === $newLines[$start]) {
    $start++;
  }

  $oldEnd = count($oldLines) - 1;
  $newEnd = count($newLines) - 1;
  while ($oldEnd >= $start && $newEnd >= $start && $oldLines[$oldEnd] === $newLines[$newEnd]) {
    $oldEnd--;
    $newEnd--;
  }

  $oldDiff = array_slice($oldLines, $start, $oldEnd - $start + 1);
  $newDiff = array_slice($newLines, $start, $newEnd - $start + 1);

  $n = count($oldDiff);
  $m = count($newDiff);

  if ($n === 0 && $m === 0) return "[no changes]";

  if ($n === 0) {
    return implode("\n", array_map(fn($l) => "+ $l", $newDiff));
  }
  if ($m === 0) {
    return implode("\n", array_map(fn($l) => "- $l", $oldDiff));
  }

  if ($n * $m > 1_000_000) {
    $res = array_map(fn($l) => "- $l", $oldDiff);
    foreach ($newDiff as $l) $res[] = "+ $l";
    return implode("\n", $res);
  }

  $matrix = array_fill(0, $n + 1, array_fill(0, $m + 1, 0));
  for ($i = 1; $i <= $n; $i++) {
    for ($j = 1; $j <= $m; $j++) {
      if ($oldDiff[$i - 1] === $newDiff[$j - 1]) {
        $matrix[$i][$j] = $matrix[$i - 1][$j - 1] + 1;
      } else {
        $matrix[$i][$j] = max($matrix[$i - 1][$j], $matrix[$i][$j - 1]);
      }
    }
  }

  $i = $n;
  $j = $m;
  $res = [];
  while ($i > 0 || $j > 0) {
    if ($i > 0 && $j > 0 && $oldDiff[$i - 1] === $newDiff[$j - 1]) {
      $i--;
      $j--;
    } elseif ($j > 0 && ($i == 0 || $matrix[$i][$j - 1] >= $matrix[$i - 1][$j])) {
      $res[] = "+ " . $newDiff[$j - 1];
      $j--;
    } elseif ($i > 0 && ($j == 0 || $matrix[$i][$j - 1] < $matrix[$i - 1][$j])) {
      $res[] = "- " . $oldDiff[$i - 1];
      $i--;
    }
  }

  return implode("\n", array_reverse($res));
}

?>
<!DOCTYPE html>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="theme-color" content="#ffffff" media="(prefers-color-scheme: light)">
<meta name="theme-color" content="#000000" media="(prefers-color-scheme: dark)">
<title><?= htmlspecialchars($title) . ' - ' . TITLE ?></title>
<style>
  * {
    margin: 0;
    padding: 0;
    box-sizing: border-box;
  }

  html {
    color-scheme: light dark;
    -webkit-font-smoothing: antialiased;
    text-rendering: optimizeLegibility;

    background-color: #fff;
    --header-height: 42px;
    --elevated: #fff;
    --link: #0066cc;
    --text: #161616;
    --outline: #007aff;

    @media (prefers-color-scheme: dark) {
      background-color: #000;
      --elevated: #121212;
      --link: #58a6ff;
      --text: #fff;
    }
  }

  body {
    color: var(--text);
    font: 18px / 1.5 system-ui;
  }

  a {
    color: var(--link);
    text-decoration: underline;
    text-underline-offset: 4px;
    text-decoration-thickness: 1px;
  }

  section {
    padding-inline: max(18px, calc(50vw - 400px));
  }

  article {
    outline: none;
    padding: calc(var(--header-height) + 18px) max(18px, calc(50vw - 400px)) 18px;
    width: 100%;
    min-height: 100dvh;
    tab-size: 4;
    white-space: pre-wrap;
    text-wrap-style: stable;
    overflow-wrap: break-word;
  }

  .md-h1,
  .md-h2,
  .md-h3,
  .md-h4,
  .md-h5,
  .md-h6 {
    font-weight: 700;
  }

  .md-h1 {
    font-size: 2em;
  }

  .md-h2 {
    font-size: 1.5em;
  }

  .md-h3 {
    font-size: 1.25em;
  }

  .md-h4 {
    font-size: 1.1em;
  }

  .md-h5 {
    font-size: 1em;
  }

  .md-h6 {
    font-size: 0.9em;
  }

  .md-code {
    font-family: monospace;
  }

  .md-codeblock {
    font-family: monospace;
  }

  .md-bold {
    font-weight: bold;
  }

  .md-strike {
    text-decoration: line-through;
  }

  .md-italic {
    font-style: italic;
  }

  .md-url,
  .md-link {
    cursor: pointer;
  }

  @media print {
    .noprint {
      visibility: hidden !important;
    }
  }

  .header {
    background: var(--elevated);
    position: fixed;
    display: flex;
    align-items: center;
    height: var(--header-height);
    width: 100%;
  }

  nav {
    flex: 1;
    display: flex;
    font-size: 16px;
    gap: 12px;
    align-items: center;

    button {
      border: none;
      background-color: var(--outline);
      color: #fff;
      cursor: pointer;
      font-size: 14px;
      font-weight: 500;
      padding: 0 12px;
      height: 24px;
      border-radius: 4px;
      transition: opacity 0.2s;

      &:hover {
        opacity: 0.8;
      }

      &:active {
        opacity: 0.6;
      }
    }

    a {
      display: flex;
      color: var(--text);
      text-decoration: none;
      transition: opacity 0.2s;

      &:hover {
        opacity: 0.7;
      }
    }

    #form {
      display: none;
    }

    .visible {
      display: block !important;
    }
  }

  [id] {
    scroll-margin-top: calc(var(--header-height) + 18px);
  }

  .history {
    padding-top: calc(var(--header-height) + 18px);

    .item {
      margin-bottom: 18px;
    }

    .version-header {
      font-size: 14px;
      margin-block: 4px 10px;
      padding: 4px 0;
      border-bottom: 1px solid #ccc;
      display: flex;
      align-items: center;
      gap: 10px;
    }

    .version-header a {
      text-decoration: none;
    }

    .diff {
      font-family: monospace;
      white-space: pre-wrap;
      font-size: 14px;
      text-wrap-style: stable;
      overflow-wrap: anywhere;
    }
  }
</style>
<section class="header noprint">
  <nav>
    <a href="/"><?= TITLE ?></a>
    <div style="margin-left: auto"></div>
    <form id="form" method="post" action="">
      <input type="hidden" name="content" value="">
      <button type="submit">Save</button>
    </form>
    <?php if ($at): ?>
      <?php if ($at !== $latest): ?>
        <form method="post" action="<?= htmlspecialchars($path) ?>" style="display: inline">
          <input type="hidden" name="content" value="<?= htmlspecialchars($content) ?>">
          <button type="submit">Restore</button>
        </form>
        <span>·</span>
        <a href="<?= htmlspecialchars($path) ?>">Go to latest</a>
        <span>·</span>
      <?php endif; ?>
      <a href="?history#<?= urlencode($at) ?>">Version at <?= htmlspecialchars($at) ?></a>
    <?php else: ?>
      <?php if ($latest): ?>
        <a href="?history">Edited at <?= $latest ?></a>
      <?php endif; ?>
    <?php endif; ?>
    <a href="https://github.com/antonmedv/wiki">
      <svg aria-hidden="true" focusable="false" width="24" height="24">
        <use xlink:href="#icon-github"></use>
      </svg>
    </a>
  </nav>
</section>
<?php if ($history): ?>
  <section class="history">
    <?php
    $stmt = $db->prepare('SELECT datetime, content FROM pages WHERE path = ? ORDER BY datetime DESC');
    $stmt->execute([$path]);
    $versions = $stmt->fetchAll(PDO::FETCH_ASSOC);
    foreach ($versions as $i => $v):
      $prevContent = $versions[$i + 1]['content'] ?? '';
      $d = diff($prevContent, $v['content']);
      $lines = explode("\n", $d);
      ?>
      <div class="item" id="<?= urlencode($v['datetime']) ?>">
        <div class="version-header">
          <a href="?at=<?= urlencode($v['datetime']) ?>"><?= htmlspecialchars($v['datetime']) ?></a>
        </div>
        <div class="diff"><?php
          foreach ($lines as $line) {
            $class = '';
            if (str_starts_with($line, '+ ')) $class = ' style="color: #28a745;"';
            elseif (str_starts_with($line, '- ')) $class = ' style="color: #d73a49;"';
            echo "<div$class>" . htmlspecialchars($line) . "</div>";
          }
          ?></div>
      </div>
    <?php endforeach; ?>
  </section>
<?php else: ?>
  <article <?= empty($at) ? 'contenteditable="plaintext-only"' : '' ?>
    spellcheck><?= htmlspecialchars($content) ?></article>
  <script>
    const article = document.querySelector('article')
    const form = document.querySelector('#form')
    const contentField = document.querySelector('#content')
    const editor = new Editor(article, parseMarkdown)

    article.addEventListener('input', onEdit)
    article.addEventListener('click', openLinks)
    form.addEventListener('submit', onSubmit)
    addEventListener('DOMContentLoaded', onLoad)

    function onSubmit(event) {
      event.preventDefault()
      form.querySelector('input[name="content"]').value = article.textContent
      form.submit()
    }

    function onEdit() {
      form.classList.add('visible')
    }

    function onLoad() {
      parseMarkdown(article)
    }

    function openLinks(event) {
      if (event.target.tagName === 'A') window.open(event.target.getAttribute('href'), '_self')
    }

    function parseMarkdown(element) {
      const input = element.textContent
      const frag = document.createDocumentFragment()

      const matchers = [
        {name: 'md-codeblock', re: /```[^\n]*\n[\s\S]*?\n```/y},
        {name: 'md-codeblock', re: /~~~[^\n]*\n[\s\S]*?\n~~~/y},
        {name: 'md-h1', re: /^#[ \t]+[^\n]*$/my},
        {name: 'md-h2', re: /^##[ \t]+[^\n]*$/my},
        {name: 'md-h3', re: /^###[ \t]+[^\n]*$/my},
        {name: 'md-h4', re: /^####[ \t]+[^\n]*$/my},
        {name: 'md-h5', re: /^#####[ \t]+[^\n]*$/my},
        {name: 'md-h6', re: /^######[ \t]+[^\n]*$/my},
        {name: 'md-code', re: /`[^`\n]*`/y},
        {name: 'md-bold', re: /\*\*[^*\n]+?\*\*/y},
        {name: 'md-bold', re: /__[^_\n]+?__/y},
        {name: 'md-strike', re: /~~[^~\n]+?~~/y},
        {name: 'md-italic', re: /\*[^*\n]+?\*/y},
        {name: 'md-italic', re: /_[^_\n]+?_/y},
        {name: 'md-link', re: /\[\[[^\]\n]+]]/y},
        {name: 'md-url', re: /https?:\/\/[^\s<>()\[\]{}"'`]+/y},
      ]

      const specials = ['`', '~', '*', '#', '_', 'h', '[']

      let i = 0
      while (i < input.length) {
        let matched = false
        for (const m of matchers) {
          m.re.lastIndex = i
          const res = m.re.exec(input)
          if (res && res.index === i) {
            const raw = res[0]
            if (m.name === 'md-url') {
              const a = document.createElement('a')
              a.className = 'md-url'
              a.href = raw
              a.textContent = raw
              frag.appendChild(a)
            } else if (m.name === 'md-link') {
              const a = document.createElement('a')
              a.className = 'md-link'
              const title = raw.slice(2, -2)
              const sanitized = title.toLowerCase().replace(/ /g, '_').replace(/[^\p{L}\p{N}_-]/gu, '-')
              a.href = encodeURI('/' + sanitized)
              a.textContent = title
              const span = document.createElement('span')
              span.appendChild(document.createTextNode('[['))
              span.appendChild(a)
              span.appendChild(document.createTextNode(']]'))
              frag.appendChild(span)
            } else {
              const span = document.createElement('span')
              span.className = m.name
              span.textContent = raw
              frag.appendChild(span)
            }
            i += raw.length
            matched = true
            break
          }
        }

        if (matched) continue

        let next = input.length
        for (const ch of specials) {
          const idx = input.indexOf(ch, i)
          if (idx !== -1 && idx < next) next = idx
        }

        if (next === i) {
          frag.appendChild(document.createTextNode(input[i]))
          i++
          continue
        }

        frag.appendChild(document.createTextNode(input.slice(i, next)))
        i = next
      }

      article.textContent = ''
      article.appendChild(frag)
      article.normalize()
    }

    function Editor(element, highlight) {
      const listeners = []
      const history = []
      let at = -1, prev

      const debounceHighlight = debounce(30, () => {
        const pos = save()
        highlight(element)
        restore(pos)
      })

      const shouldRecord = (event) => {
        return !isUndo(event) && !isRedo(event)
          && event.key !== 'Meta'
          && event.key !== 'Control'
          && event.key !== 'Alt'
          && !event.key.startsWith('Arrow')
      }

      let recording = false
      const debounceRecordHistory = debounce(300, (event) => {
        if (shouldRecord(event)) {
          recordHistory()
          recording = false
        }
      })

      const on = (type, fn) => {
        listeners.push([type, fn])
        element.addEventListener(type, fn)
      }
      on('keydown', event => {
        if (event.defaultPrevented) return
        prev = toString()
        if (isUndo(event)) doUndo(event)
        if (isRedo(event)) doRedo(event)
        if (shouldRecord(event) && !recording) {
          recordHistory()
          recording = true
        }
      })
      on('keyup', event => {
        if (event.defaultPrevented) return
        if (event.isComposing) return
        if (prev !== toString()) debounceHighlight()
        debounceRecordHistory(event)
      })
      on('paste', () => setTimeout(recordHistory, 10))
      on('cut', () => setTimeout(recordHistory, 10))
      on('beforeinput', event => {
        if (event.inputType === 'historyUndo') doUndo(event)
        if (event.inputType === 'historyRedo') doRedo(event)
      })

      function save() {
        const s = getSelection()
        const pos = {start: 0, end: 0, dir: undefined}
        let {anchorNode, anchorOffset, focusNode, focusOffset} = s
        if (!anchorNode || !focusNode) throw 'error1'
        if (anchorNode === element && focusNode === element) {
          pos.start = (anchorOffset > 0 && element.textContent) ? element.textContent.length : 0
          pos.end = (focusOffset > 0 && element.textContent) ? element.textContent.length : 0
          pos.dir = (focusOffset >= anchorOffset) ? '->' : '<-'
          return pos
        }
        if (anchorNode.nodeType === Node.ELEMENT_NODE) {
          const node = document.createTextNode('')
          anchorNode.insertBefore(node, anchorNode.childNodes[anchorOffset])
          anchorNode = node
          anchorOffset = 0
        }
        if (focusNode.nodeType === Node.ELEMENT_NODE) {
          const node = document.createTextNode('')
          focusNode.insertBefore(node, focusNode.childNodes[focusOffset])
          focusNode = node
          focusOffset = 0
        }
        visit(element, el => {
          if (el === anchorNode && el === focusNode) {
            pos.start += anchorOffset
            pos.end += focusOffset
            pos.dir = anchorOffset <= focusOffset ? '->' : '<-'
            return 'stop'
          }
          if (el === anchorNode) {
            pos.start += anchorOffset
            if (!pos.dir) {
              pos.dir = '->'
            } else {
              return 'stop'
            }
          } else if (el === focusNode) {
            pos.end += focusOffset
            if (!pos.dir) {
              pos.dir = '<-'
            } else {
              return 'stop'
            }
          }
          if (el.nodeType === Node.TEXT_NODE) {
            if (pos.dir !== '->') pos.start += el.nodeValue.length
            if (pos.dir !== '<-') pos.end += el.nodeValue.length
          }
        })

        element.normalize()
        return pos
      }

      function restore(pos) {
        const s = getSelection()
        let startNode, startOffset = 0
        let endNode, endOffset = 0

        if (!pos.dir) pos.dir = '->'
        if (pos.start < 0) pos.start = 0
        if (pos.end < 0) pos.end = 0

        if (pos.dir === '<-') {
          const {start, end} = pos
          pos.start = end
          pos.end = start
        }

        let current = 0

        visit(element, el => {
          if (el.nodeType !== Node.TEXT_NODE) return

          const len = (el.nodeValue || '').length
          if (current + len > pos.start) {
            if (!startNode) {
              startNode = el
              startOffset = pos.start - current
            }
            if (current + len > pos.end) {
              endNode = el
              endOffset = pos.end - current
              return 'stop'
            }
          }
          current += len
        })

        if (!startNode) {
          startNode = element
          startOffset = element.childNodes.length
        }
        if (!endNode) {
          endNode = element
          endOffset = element.childNodes.length
        }

        if (pos.dir === '<-') {
          [startNode, startOffset, endNode, endOffset] = [endNode, endOffset, startNode, startOffset]
        }

        {
          const startEl = uneditable(startNode)
          if (startEl) {
            const node = document.createTextNode('')
            startEl.parentNode?.insertBefore(node, startEl)
            startNode = node
            startOffset = 0
          }
          const endEl = uneditable(endNode)
          if (endEl) {
            const node = document.createTextNode('')
            endEl.parentNode?.insertBefore(node, endEl)
            endNode = node
            endOffset = 0
          }
        }

        s.setBaseAndExtent(startNode, startOffset, endNode, endOffset)
        element.normalize()
      }

      function debounce(ms, fn) {
        let timer
        return (...args) => {
          clearTimeout(timer)
          timer = setTimeout(() => fn(...args), ms)
        }
      }

      function uneditable(node) {
        while (node && node !== element) {
          if (node.nodeType === Node.ELEMENT_NODE) {
            if (node.getAttribute('contenteditable') === 'false') {
              return node
            }
          }
          node = node.parentNode
        }
      }

      function doUndo(event) {
        preventDefault(event)
        at--
        const record = history[at]
        if (record) {
          element.innerHTML = record.html
          restore(record.pos)
        }
        if (at < 0) at = 0
      }

      function doRedo(event) {
        preventDefault(event)
        at++
        const record = history[at]
        if (record) {
          element.innerHTML = record.html
          restore(record.pos)
        }
        if (at >= history.length) at--
      }

      function recordHistory() {
        const html = element.innerHTML
        const pos = save()
        const lastRecord = history[at]
        if (
          lastRecord
          && lastRecord.html === html
          && lastRecord.pos.start === pos.start
          && lastRecord.pos.end === pos.end
        ) return
        at++
        history[at] = {html, pos}
        history.splice(at + 1)
        const maxHistory = 10_000
        if (at > maxHistory) {
          at = maxHistory
          history.splice(0, 1)
        }
      }

      function visit(editor, visitor) {
        const queue = []
        if (editor.firstChild) queue.push(editor.firstChild)
        let el = queue.pop()
        while (el) {
          if (visitor(el) === 'stop') break
          if (el.nextSibling) queue.push(el.nextSibling)
          if (el.firstChild) queue.push(el.firstChild)
          el = queue.pop()
        }
      }

      function isCtrl(event) {
        return event.metaKey || event.ctrlKey
      }

      function isUndo(event) {
        return isCtrl(event) && !event.shiftKey && event.code === 'KeyZ'
      }

      function isRedo(event) {
        return isCtrl(event) && event.shiftKey && event.code === 'KeyZ'
      }

      function toString() {
        return element.textContent || ''
      }

      function preventDefault(event) {
        event.preventDefault()
      }

      function getSelection() {
        return element.getRootNode().getSelection()
      }

      return {
        set(content) {
          element.textContent = content
          highlight(element)
        },
        destroy() {
          for (const [type, fn] of listeners) editor.removeEventListener(type, fn)
        },
      }
    }
  </script>
<?php endif; ?>
<svg style="display: none" aria-hidden="true" focusable="false">
  <symbol id="icon-github" viewBox="0 0 24 24" fill="none" stroke="currentColor"
          stroke-width="1.25" stroke-linecap="round" stroke-linejoin="round">
    <path stroke="none" d="M0 0h24v24H0z" fill="none"/>
    <path
      d="M9 19c-4.3 1.4 -4.3 -2.5 -6 -3m12 5v-3.5c0 -1 .1 -1.4 -.5 -2c2.8 -.3 5.5 -1.4 5.5 -6a4.6 4.6 0 0 0 -1.3 -3.2a4.2 4.2 0 0 0 -.1 -3.2s-1.1 -.3 -3.5 1.3a12.3 12.3 0 0 0 -6.2 0c-2.4 -1.6 -3.5 -1.3 -3.5 -1.3a4.2 4.2 0 0 0 -.1 3.2a4.6 4.6 0 0 0 -1.3 3.2c0 4.6 2.7 5.7 5.5 6c-.6 .6 -.6 1.2 -.5 2v3.5"/>
  </symbol>
</svg>

