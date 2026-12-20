<?php
/**
 * Unit tests for Release Notes loader and XSS-safe Markdown renderer.
 */

require_once dirname(__DIR__) . '/includes/release_notes_lib.php';

$passed = 0;
$failed = 0;

function rn_assert(bool $cond, string $label): void
{
    global $passed, $failed;
    if ($cond) {
        $passed++;
    } else {
        $failed++;
        fwrite(STDERR, "FAIL: {$label}\n");
    }
}

// 1. JSON archive loads all 6 Discord release notes newest-first
$notes = load_release_notes();
rn_assert(count($notes) === 6, 'loads 6 release notes from api/data/release_notes.json');
rn_assert(($notes[0]['id'] ?? '') === 'RN-06', 'latest release note is RN-06');
rn_assert(($notes[5]['id'] ?? '') === 'RN-01', 'oldest release note is RN-01');
rn_assert(format_release_note_date($notes[0]['posted_at']) === 'December 19, 2026', 'formats RN-06 UTC date');

// 2. XSS escaping and unsafe URI rejection
$xssHtml = render_release_note_markdown("<script>alert(1)</script> [click](javascript:alert(1))");
rn_assert(strpos($xssHtml, '<script>') === false, 'blocks raw <script> injection');
rn_assert(strpos($xssHtml, '&lt;script&gt;alert(1)&lt;/script&gt;') !== false, 'escapes <script> text');
rn_assert(stripos($xssHtml, 'href="javascript:') === false, 'blocks javascript: links');

// 3. Inline code, Discord channel tags, bold, italic, links, subheadings, nested bullets
$sample = implode("\n", [
    "📡 **PSOBB.io Update — Test Header**",
    "",
    "Thanks to **SilusPSO** (<https://siluspso.com>) and *testers* in <#1571419195713785866>!",
    "",
    "### Section One",
    "- **Top Item** (`engine_limits.asi` & `slow_gibbles.asi`):",
    "  - Nested detail with [link](https://psobb.io/missions)",
    "- Second top item",
]);

$sampleHtml = render_release_note_markdown($sample);
rn_assert(strpos($sampleHtml, 'Test Header') === false, 'strips redundant leading Discord update line');
rn_assert(strpos($sampleHtml, '<h4 class="rn-subheading">Section One</h4>') !== false, 'renders subheading');
rn_assert(strpos($sampleHtml, '<a href="https://siluspso.com" target="_blank" rel="noopener noreferrer">https://siluspso.com</a>') !== false, 'renders <https://...> link');
rn_assert(strpos($sampleHtml, '<a href="https://psobb.io/missions" target="_blank" rel="noopener noreferrer">link</a>') !== false, 'renders [label](https://...) link');
rn_assert(strpos($sampleHtml, '<strong>#patch-notes</strong>') !== false, 'converts Discord #patch-notes mention');
rn_assert(strpos($sampleHtml, '<code>engine_limits.asi</code>') !== false, 'preserves underscores inside inline code');
rn_assert(strpos($sampleHtml, '<em>testers</em>') !== false, 'renders italics');
rn_assert(substr_count($sampleHtml, '<ul>') === 2 && substr_count($sampleHtml, '</ul>') === 2, 'balanced nested <ul> tags');
rn_assert(substr_count($sampleHtml, '<li>') === 3 && substr_count($sampleHtml, '</li>') === 3, 'balanced nested <li> tags');

// 4. All exported RN-01..RN-06 render cleanly with balanced lists and zero unresolved Discord mentions
foreach ($notes as $n) {
    $rendered = render_release_note_markdown($n['body']);
    rn_assert($rendered !== '', "{$n['id']} renders non-empty HTML");
    rn_assert(strpos($rendered, '&lt;#') === false, "{$n['id']} has no raw Discord channel ID tags");
    rn_assert(
        substr_count($rendered, '<ul>') === substr_count($rendered, '</ul>'),
        "{$n['id']} has balanced <ul> tags"
    );
    rn_assert(
        substr_count($rendered, '<li>') === substr_count($rendered, '</li>'),
        "{$n['id']} has balanced <li> tags"
    );
}

echo "Release Notes tests: {$passed} passed, {$failed} failed.\n";
exit($failed > 0 ? 1 : 0);
