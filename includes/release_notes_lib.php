<?php
/**
 * PSOBB Release Notes Loader & XSS-Safe Markdown Renderer
 *
 * Loads structured release notes exported from Discord #patch-notes and safely
 * renders headings, nested bullet lists, inline code, emphasis, and https links.
 */

if (!function_exists('load_release_notes')) {
    /**
     * Load release notes from JSON sorted newest-first.
     *
     * @return array<int, array<string, mixed>>
     */
    function load_release_notes(?string $jsonPath = null): array
    {
        $path = $jsonPath ?? (dirname(__DIR__) . '/api/data/release_notes.json');
        if (!is_file($path)) {
            return [];
        }
        $raw = @file_get_contents($path);
        if (!is_string($raw) || $raw === '') {
            return [];
        }
        $decoded = json_decode($raw, true);
        if (!is_array($decoded)) {
            return [];
        }

        $notes = [];
        foreach ($decoded as $entry) {
            if (!is_array($entry)) {
                continue;
            }
            $id = trim((string) ($entry['id'] ?? ''));
            $title = trim((string) ($entry['title'] ?? ''));
            $body = trim((string) ($entry['body'] ?? ''));
            if ($id === '' || $title === '' || $body === '') {
                continue;
            }
            $notes[] = [
                'id'                 => $id,
                'title'              => $title,
                'posted_at'          => isset($entry['posted_at']) ? (string) $entry['posted_at'] : '',
                'discord_message_id' => isset($entry['discord_message_id']) ? (string) $entry['discord_message_id'] : '',
                'body'               => $body,
            ];
        }

        usort($notes, static function (array $a, array $b): int {
            $ta = $a['posted_at'] !== '' ? @strtotime($a['posted_at']) : false;
            $tb = $b['posted_at'] !== '' ? @strtotime($b['posted_at']) : false;
            $va = ($ta !== false) ? (int) $ta : 0;
            $vb = ($tb !== false) ? (int) $tb : 0;
            if ($va !== $vb) {
                return $vb <=> $va;
            }
            return strnatcasecmp($b['id'], $a['id']);
        });

        return $notes;
    }
}

if (!function_exists('format_release_note_date')) {
    /**
     * Format an ISO-8601 UTC timestamp for display (e.g. "December 19, 2026").
     */
    function format_release_note_date(?string $isoTimestamp): string
    {
        $tsStr = trim((string) $isoTimestamp);
        if ($tsStr === '') {
            return '';
        }
        $ts = @strtotime($tsStr);
        if ($ts === false) {
            return '';
        }
        return gmdate('F j, Y', $ts);
    }
}

if (!function_exists('render_release_note_inline')) {
    /**
     * Safely render inline Markdown on raw text (escapes HTML first).
     */
    function render_release_note_inline(string $text): string
    {
        $escaped = htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

        // Protect inline code spans first so underscores inside identifiers are not italicized
        $codeTokens = [];
        $escaped = preg_replace_callback('/`([^`]+)`/', static function (array $m) use (&$codeTokens): string {
            $key = "\x01CODE" . count($codeTokens) . "\x02";
            $codeTokens[$key] = '<code>' . $m[1] . '</code>';
            return $key;
        }, $escaped);

        // Replace Discord #patch-notes channel mention cleanly
        $escaped = str_replace('&lt;#1571419195713785866&gt;', '<strong>#patch-notes</strong>', $escaped);

        // Protect generated <a> tags so bare-URL pass does not double-link them
        $linkTokens = [];
        $makeLink = static function (string $url, string $labelHtml) use (&$linkTokens): string {
            $key = "\x01LINK" . count($linkTokens) . "\x02";
            $linkTokens[$key] = '<a href="' . $url . '" target="_blank" rel="noopener noreferrer">' . $labelHtml . '</a>';
            return $key;
        };

        // 1) Markdown links [label](https://...)
        $escaped = preg_replace_callback(
            '/\[([^\]]+)\]\((https?:\/\/[^\s)]+)\)/i',
            static function (array $m) use ($makeLink): string {
                return $makeLink($m[2], $m[1]);
            },
            $escaped
        );

        // 2) Discord angle-bracket links <https://...>
        $escaped = preg_replace_callback(
            '/&lt;(https?:\/\/[^&\s<>]+)&gt;/i',
            static function (array $m) use ($makeLink): string {
                return $makeLink($m[1], $m[1]);
            },
            $escaped
        );

        // 3) Remaining bare https://... URLs (trimming trailing punctuation outside URLs)
        $escaped = preg_replace_callback(
            '/(https?:\/\/[^\s<]+)/i',
            static function (array $m) use ($makeLink): string {
                $url = $m[1];
                $trailing = '';
                while ($url !== '' && preg_match('/[.,!?;:\)]$/', $url, $pm)) {
                    $trailing = $pm[0] . $trailing;
                    $url = substr($url, 0, -1);
                }
                if ($url === '') {
                    return $m[0];
                }
                return $makeLink($url, $url) . $trailing;
            },
            $escaped
        );

        // Bold and italic emphasis
        $escaped = preg_replace('/\*\*([^\*]+?)\*\*/', '<strong>$1</strong>', $escaped);
        $escaped = preg_replace('/(?<!\*)\*([^\*\n]+?)\*(?!\*)/', '<em>$1</em>', $escaped);

        if ($linkTokens !== []) {
            $escaped = strtr($escaped, $linkTokens);
        }
        if ($codeTokens !== []) {
            $escaped = strtr($escaped, $codeTokens);
        }

        return $escaped;
    }
}

if (!function_exists('render_release_note_markdown')) {
    /**
     * Render release-note Markdown (headings, nested bullets, paragraphs) into safe HTML.
     */
    function render_release_note_markdown(string $markdown): string
    {
        $normalized = str_replace(["\r\n", "\r"], "\n", trim($markdown));
        if ($normalized === '') {
            return '';
        }

        $lines = explode("\n", $normalized);

        // Strip redundant leading Discord banner line ("📡 **PSOBB.io Update — ...**")
        while ($lines !== [] && trim($lines[0]) === '') {
            array_shift($lines);
        }
        if ($lines !== []) {
            $first = trim($lines[0]);
            if (strpos($first, '📡') !== false && stripos($first, 'PSOBB.io Update') !== false) {
                array_shift($lines);
            }
        }

        $html = [];
        $listDepth = 0; // 0 = none, 1 = top-level <ul>, 2 = nested <ul> inside open top-level <li>
        $paragraphLines = [];

        $flushParagraph = static function () use (&$paragraphLines, &$html): void {
            if ($paragraphLines === []) {
                return;
            }
            $rendered = array_map('render_release_note_inline', $paragraphLines);
            $html[] = '<p>' . implode('<br>', $rendered) . '</p>';
            $paragraphLines = [];
        };

        $closeLists = static function () use (&$listDepth, &$html): void {
            if ($listDepth === 2) {
                $html[] = '</li></ul>';
                $listDepth = 1;
            }
            if ($listDepth === 1) {
                $html[] = '</li></ul>';
                $listDepth = 0;
            }
        };

        foreach ($lines as $rawLine) {
            $trimmed = trim($rawLine);

            if ($trimmed === '') {
                $flushParagraph();
                $closeLists();
                continue;
            }

            if (preg_match('/^#{2,4}\s+(.+)$/', $trimmed, $hm)) {
                $flushParagraph();
                $closeLists();
                $html[] = '<h4 class="rn-subheading">' . render_release_note_inline($hm[1]) . '</h4>';
                continue;
            }

            if (preg_match('/^(\s*)[-•]\s+(.+)$/', $rawLine, $bm)) {
                $flushParagraph();
                $indent = strlen(str_replace("\t", '    ', $bm[1]));
                $content = render_release_note_inline($bm[2]);

                if ($indent >= 2 && $listDepth >= 1) {
                    if ($listDepth === 1) {
                        $html[] = '<ul>';
                        $listDepth = 2;
                    } else {
                        $html[] = '</li>';
                    }
                    $html[] = '<li>' . $content;
                } else {
                    if ($listDepth === 2) {
                        $html[] = '</li></ul></li>';
                        $listDepth = 1;
                    } elseif ($listDepth === 1) {
                        $html[] = '</li>';
                    } else {
                        $html[] = '<ul>';
                        $listDepth = 1;
                    }
                    $html[] = '<li>' . $content;
                }
                continue;
            }

            // Plain paragraph text line
            $closeLists();
            $paragraphLines[] = $trimmed;
        }

        $flushParagraph();
        $closeLists();

        return implode("\n", $html);
    }
}
