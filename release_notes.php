<?php
/**
 * PSOBB Website: Release Notes Archive
 *
 * Displays the full chronological archive of server, quest, client, and portal
 * release notes mirrored from Discord #patch-notes.
 */
require_once __DIR__ . '/api/config.php';
require_once __DIR__ . '/includes/release_notes_lib.php';

$page_title = __('Release Notes - PSOBB Private Server');
$current_page = 'release_notes';
include 'includes/header.php';

$releaseNotes = load_release_notes();
?>

    <main class="container">
        <div class="section-header" style="display:flex; justify-content:space-between; align-items:flex-end; gap:1rem; flex-wrap:wrap;">
            <div>
                <h2><?= __('Release Notes') ?></h2>
                <p style="margin:0.35rem 0 0 0; color:rgba(255,255,255,0.72); font-size:0.95rem;">
                    <?= __('Server, client plugin, quest, and portal changelog synced from Discord #patch-notes.') ?>
                </p>
            </div>
            <span class="rn-count-pill">
                <i class="fas fa-scroll"></i> <?= sprintf(__('%d Releases'), count($releaseNotes)) ?>
            </span>
        </div>

        <section class="rn-controls-panel">
            <div class="rn-search-row">
                <i class="fas fa-search" style="color:var(--pso-blue);"></i>
                <input type="text" id="rn-search-input" class="rn-search-input"
                    placeholder="<?= __('Search release notes (e.g. Auto-Bank, Bounties, Winter Solstice, Tekker)...') ?>"
                    aria-label="<?= __('Search release notes') ?>">
                <button type="button" id="rn-search-clear" class="rn-clear-btn" style="display:none;"><?= __('Clear') ?></button>
            </div>
            <?php if (!empty($releaseNotes)): ?>
            <div class="rn-jump-bar">
                <?php foreach ($releaseNotes as $idx => $note):
                    $anchorId = 'rn-' . preg_replace('/[^a-z0-9_-]+/i', '-', strtolower($note['id']));
                    $dateStr = format_release_note_date($note['posted_at'] ?? '');
                ?>
                    <a href="#<?= htmlspecialchars($anchorId) ?>" class="rn-jump-pill<?= $idx === 0 ? ' is-latest' : '' ?>">
                        <span><?= htmlspecialchars($note['id']) ?></span>
                        <?php if ($dateStr !== ''): ?>
                            <span style="opacity:0.7;">· <?= htmlspecialchars($dateStr) ?></span>
                        <?php endif; ?>
                    </a>
                <?php endforeach; ?>
            </div>
            <?php endif; ?>
        </section>

        <section class="rn-archive-list" id="rn-archive-list">
            <?php if (empty($releaseNotes)): ?>
                <article class="news-item">
                    <h3><?= __('No Release Notes Yet') ?></h3>
                    <p><?= __('Check back soon or join our Discord community for upcoming server updates.') ?></p>
                </article>
            <?php else: ?>
                <?php foreach ($releaseNotes as $idx => $note):
                    $anchorId = 'rn-' . preg_replace('/[^a-z0-9_-]+/i', '-', strtolower($note['id']));
                    $dateStr = format_release_note_date($note['posted_at'] ?? '');
                    $searchHaystack = strtolower($note['id'] . ' ' . $note['title'] . ' ' . $note['body']);
                ?>
                <article id="<?= htmlspecialchars($anchorId) ?>" class="news-item rn-card<?= $idx === 0 ? ' rn-card-latest' : '' ?>"
                    data-rn-search="<?= htmlspecialchars($searchHaystack) ?>">
                    <div class="rn-card-meta">
                        <div style="display:flex; align-items:center; gap:8px; flex-wrap:wrap;">
                            <?php if ($idx === 0): ?>
                                <span class="rn-badge rn-badge-latest"><?= __('LATEST') ?></span>
                            <?php endif; ?>
                            <span class="rn-badge rn-badge-id"><?= htmlspecialchars($note['id']) ?></span>
                            <?php if ($dateStr !== ''): ?>
                                <span class="rn-date"><i class="far fa-calendar-alt"></i> <?= htmlspecialchars($dateStr) ?></span>
                            <?php endif; ?>
                        </div>
                        <a href="#<?= htmlspecialchars($anchorId) ?>" class="rn-permalink" title="<?= __('Permalink') ?>">#<?= htmlspecialchars($note['id']) ?></a>
                    </div>
                    <h3><?= htmlspecialchars($note['title']) ?></h3>
                    <div class="rn-body">
                        <?= render_release_note_markdown($note['body']) ?>
                    </div>
                </article>
                <?php endforeach; ?>
                <article id="rn-no-results" class="news-item" style="display:none;">
                    <h3><?= __('No Matching Release Notes') ?></h3>
                    <p><?= __('No archived release notes matched your filter. Try a different keyword or clear the search box.') ?></p>
                </article>
            <?php endif; ?>
        </section>
    </main>

    <script>
    (function () {
        const input = document.getElementById('rn-search-input');
        const clearBtn = document.getElementById('rn-search-clear');
        const noResults = document.getElementById('rn-no-results');
        const cards = Array.from(document.querySelectorAll('#rn-archive-list .rn-card'));
        if (!input || cards.length === 0) return;

        function applyFilter() {
            const q = input.value.trim().toLowerCase();
            let shown = 0;
            cards.forEach(card => {
                const hay = card.getAttribute('data-rn-search') || '';
                const match = q === '' || hay.includes(q);
                card.style.display = match ? '' : 'none';
                if (match) shown++;
            });
            if (clearBtn) clearBtn.style.display = q !== '' ? 'inline-block' : 'none';
            if (noResults) noResults.style.display = (shown === 0 && q !== '') ? '' : 'none';
        }

        input.addEventListener('input', applyFilter);
        if (clearBtn) {
            clearBtn.addEventListener('click', function () {
                input.value = '';
                applyFilter();
                input.focus();
            });
        }
    })();
    </script>

<?php include 'includes/footer.php'; ?>
