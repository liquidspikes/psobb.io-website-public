<?php
/**
 * PSOBB Website: Global Header Layout
 * 
 * Included on every frontend page. Handles HTML document structure, global CSS/JS
 * imports, and navigation bar rendering. Crucially, it injects the CSRF token into 
 * a meta tag for frontend AJAX scripts to utilize securely.
 */
require_once __DIR__ . '/../api/config.php';
require_once __DIR__ . '/../api/theme.php';
start_secure_session();
?>
<!DOCTYPE html>
<html lang="<?= htmlspecialchars($PSO_LANG ?? 'en') ?>">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?php echo isset($page_title) ? htmlspecialchars($page_title) : (htmlspecialchars(get_server_name()) . ' Private Server'); ?></title>
    <meta name="csrf-token" content="<?= $_SESSION['csrf_token'] ?? '' ?>">
    <link rel="icon" type="image/svg+xml" href="/img/favicon.svg">
    <link rel="manifest" href="/api/manifest.php">
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Outfit:wght@300;400;500;600;700;800&family=Share+Tech+Mono&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <link rel="stylesheet" href="/css/style.css?v=<?php echo time(); ?>">
    <?= render_theme_css() ?>
    <script>
        window.PSO_LANG = <?= json_encode($PSO_LANG ?? 'en') ?>;
        window.PSO_I18N = <?= json_encode($I18N[$PSO_LANG ?? 'en'] ?? []) ?>;
        window.__ = function(str, fallback) {
            if (!str) return '';
            if (window.PSO_I18N && window.PSO_I18N[str] !== undefined) {
                return window.PSO_I18N[str];
            }
            return (fallback !== undefined) ? fallback : str;
        };
    </script>
    <script src="/js/pso_utils.js?v=<?php echo time(); ?>"></script>
    <script src="/js/main.js?v=<?php echo time(); ?>" defer></script>
    <script>
        if ('serviceWorker' in navigator) {
            window.addEventListener('load', () => {
                navigator.serviceWorker.register('/sw.js').then(reg => {
                    console.log('[PWA] ServiceWorker registered scope:', reg.scope);
                }).catch(err => {
                    console.warn('[PWA] ServiceWorker registration failed:', err);
                });
            });
        }
    </script>
</head>

<body>
    <div class="scan-lines"></div>
    <header class="animate-fade-in">
        <a href="/" class="logo-text" style="text-decoration:none;"><?= htmlspecialchars(get_server_name()) ?></a>
        <?php if (!empty($_SESSION['user']) && $current_page !== 'login'): ?>
            <a href="/login.php" class="header-portal-btn" style="border: 1px solid #00ffff; color: #00ffff; background: rgba(0, 255, 255, 0.1); padding: 5px 12px; box-shadow: 0 0 5px rgba(0, 255, 255, 0.2); font-family: 'Share Tech Mono', monospace; font-weight: bold; font-size: 0.8rem; border-radius: 4px; display: inline-flex; align-items: center; gap: 6px; text-decoration: none; margin-left: 15px; transition: all 0.2s;"><i class="fas fa-arrow-left"></i> <?= __('Back to Portal') ?></a>
        <?php endif; ?>
        <div class="menu-toggle" id="mobile-menu">
            <span class="bar"></span>
            <span class="bar"></span>
            <span class="bar"></span>
        </div>
        <nav>
            <ul>
                <li><a href="/downloads.php"
                        class="<?php echo ($current_page == 'downloads') ? 'active' : ''; ?>"><?= __('Downloads') ?></a>
                </li>

                <li class="dropdown">
                    <a href="javascript:void(0)"
                        class="dropbtn <?php echo in_array($current_page, ['drops', 'missions', 'lfg', 'top_hunters', 'stats']) ? 'active' : ''; ?>"><?= __('Game Tools') ?>
                        <i class="fas fa-caret-down"></i></a>
                    <div class="dropdown-content">
                        <a href="/drops.php"
                            class="<?php echo ($current_page == 'drops') ? 'active' : ''; ?>"><?= __('Drop Chart') ?></a>

                        <?php if (is_feature_enabled('bounties')): ?>
                        <a href="/missions.php" class="<?php echo ($current_page == 'missions') ? 'active' : ''; ?>"
                            style="color: var(--pso-orange);"><?= __('Bounty Board') ?></a>
                        <?php endif; ?>
                        <?php if (is_feature_enabled('lfg')): ?>
                        <a href="/lfg.php" class="<?php echo ($current_page == 'lfg') ? 'active' : ''; ?>"
                            style="color: #00ffff;"><?= __('Looking for Group') ?></a>
                        <?php endif; ?>
                        <a href="/top_hunters.php"
                            class="<?php echo ($current_page == 'top_hunters') ? 'active' : ''; ?>"><?= __('Top Hunters') ?></a>
                        <a href="/stats.php"
                            class="<?php echo ($current_page == 'stats') ? 'active' : ''; ?>"><?= __('Server Stats') ?></a>
                    </div>
                </li>

                <li class="dropdown">
                    <a href="javascript:void(0)"
                        class="dropbtn <?php echo in_array($current_page, ['team', 'about', 'release_notes']) ? 'active' : ''; ?>"><?= __('Community') ?>
                        <i class="fas fa-caret-down"></i></a>
                    <div class="dropdown-content">
                        <a href="/release_notes.php"
                            class="<?php echo ($current_page == 'release_notes') ? 'active' : ''; ?>"><?= __('Release Notes') ?></a>
                        <a href="/team.php" id="nav-team-link" style="display: none;"
                            class="<?php echo ($current_page == 'team') ? 'active' : ''; ?>"><?= __('Team List') ?></a>
                        <a href="/about.php"
                            class="<?php echo ($current_page == 'about') ? 'active' : ''; ?>"><?= __('About Us') ?></a>
                    </div>
                </li>

                <li class="dropdown">
                    <a href="javascript:void(0)"
                        class="dropbtn <?php echo in_array($current_page, ['mods', 'quest-editor', 'decryption']) ? 'active' : ''; ?>"><?= __('Development') ?>
                        <i class="fas fa-caret-down"></i></a>
                    <div class="dropdown-content">
                        <?php if (is_feature_enabled('mods')): ?>
                        <a href="/mods.php"
                            class="<?php echo ($current_page == 'mods') ? 'active' : ''; ?>"><?= __('Client Mods') ?></a>
                        <?php endif; ?>
                        <?php if (is_feature_enabled('quest_editor')): ?>
                        <a href="/quest-editor"
                            class="<?php echo ($current_page == 'quest-editor') ? 'active' : ''; ?>"><?= __('Quest Editor') ?></a>
                        <?php endif; ?>
                        <?php if (is_feature_enabled('decryption')): ?>
                        <a href="/decryption.php"
                            class="<?php echo ($current_page == 'decryption') ? 'active' : ''; ?>"><?= __('Data Decryption') ?></a>
                        <?php endif; ?>
                        <a href="/development.php"
                            class="<?php echo ($current_page == 'development') ? 'active' : ''; ?>"><?= __('Dev Resources') ?></a>
                    </div>
                </li>

                <?php if (!empty($_SESSION['user']['is_admin'])): ?>
                <li class="dropdown" id="nav-admin-dropdown">
                    <a href="javascript:void(0)"
                        class="dropbtn <?php echo in_array($current_page, ['dashboard', 'telemetry', 'exceptions', 'mission_manager', 'bot_tokens', 'special_deliveries', 'site_settings', 'theme_manager']) ? 'active' : ''; ?>"
                        style="color: #ff5555;"><?= __('Admin') ?> <i class="fas fa-caret-down"></i></a>
                    <div class="dropdown-content">
                        <a href="/admin/dashboard.php"
                            class="<?php echo ($current_page == 'dashboard') ? 'active' : ''; ?>"><?= __('Dashboard') ?></a>
                        <a href="/admin/telemetry.php"
                            class="<?php echo ($current_page == 'telemetry') ? 'active' : ''; ?>"><?= __('Telemetry') ?></a>
                        <a href="/admin/exceptions.php"
                            class="<?php echo ($current_page == 'exceptions') ? 'active' : ''; ?>"><i class="fas fa-exclamation-triangle" style="color:#ff6b6b;margin-right:.35rem;"></i><?= __('Exceptions') ?></a>
                        <a href="/admin/mission_manager.php"
                            class="<?php echo ($current_page == 'mission_manager') ? 'active' : ''; ?>"><?= __('Mission Manager') ?></a>
                        <a href="/admin/special_deliveries.php"
                            class="<?php echo ($current_page == 'special_deliveries') ? 'active' : ''; ?>"><i class="fas fa-gift" style="color:#fb923c;margin-right:.35rem;"></i><?= __('Special Deliveries') ?></a>
                        <a href="/admin/bot_tokens.php"
                            class="<?php echo ($current_page == 'bot_tokens') ? 'active' : ''; ?>"><?= __('Bot Tokens') ?></a>
                        <a href="/admin/site_settings.php"
                            class="<?php echo ($current_page == 'site_settings') ? 'active' : ''; ?>"><i class="fas fa-sliders-h" style="color:#00ffff;margin-right:.35rem;"></i><?= __('Site Settings') ?></a>
                        <a href="/admin/theme_manager.php"
                            class="<?php echo ($current_page == 'theme_manager') ? 'active' : ''; ?>"><i class="fas fa-palette" style="color:var(--pso-blue);margin-right:.35rem;"></i><?= __('Theme Manager') ?></a>
                    </div>
                </li>
                <?php endif; ?>

                <?php if (is_feature_enabled('registration')): ?>
                <li><a href="/register.php"
                        class="<?php echo ($current_page == 'register') ? 'signup-nav-btn active' : 'signup-nav-btn'; ?>"><?= __('Sign Up') ?></a>
                </li>
                <?php endif; ?>
                <li><a href="/login.php"
                        class="<?php echo ($current_page == 'login') ? 'login-nav-btn active' : 'login-nav-btn'; ?>"
                        data-dashboard-text="<?= __('Dashboard') ?>"
                        data-login-text="<?= __('Login') ?>"><?= !empty($_SESSION['user']) ? __('Dashboard') : __('Login') ?></a>
                </li>
                <li class="lang-toggle-nav">
                    <i class="fas fa-globe" style="margin-right: 4px; opacity: 0.7;"></i>
                    <a href="/api/set_lang.php?lang=en&redirect=<?= urlencode($_SERVER['REQUEST_URI'] ?? '/') ?>" class="lang-toggle <?= ($PSO_LANG ?? 'en') === 'en' ? 'active-lang' : '' ?>" title="English">EN</a>
                    <span style="opacity: 0.4; margin: 0 2px;">|</span>
                    <a href="/api/set_lang.php?lang=jp&redirect=<?= urlencode($_SERVER['REQUEST_URI'] ?? '/') ?>" class="lang-toggle <?= ($PSO_LANG ?? 'en') === 'jp' ? 'active-lang' : '' ?>" title="日本語">JP</a>
                    <span style="opacity: 0.4; margin: 0 2px;">|</span>
                    <a href="/api/set_lang.php?lang=ru&redirect=<?= urlencode($_SERVER['REQUEST_URI'] ?? '/') ?>" class="lang-toggle <?= ($PSO_LANG ?? 'en') === 'ru' ? 'active-lang' : '' ?>" title="Русский">RU</a>
                </li>
                <li class="dropdown theme-toggle-nav">
                    <a href="javascript:void(0)" class="dropbtn" id="theme-menu-btn" title="<?= __('Theme') ?>" style="padding: 4px 8px; font-size: 0.85rem; display: flex; align-items: center; gap: 5px;">
                        <i class="fas fa-palette" style="color: var(--pso-blue);"></i> <i class="fas fa-caret-down" style="font-size: 0.7rem;"></i>
                    </a>
                    <div class="dropdown-content align-right theme-dropdown-menu" style="min-width: 190px; right: 0; left: auto; transform: none;">
                        <?php 
                        $themePresets = get_theme_presets();
                        $activeThemeInfo = get_active_theme_vars();
                        $currentThemeId = $activeThemeInfo['preset_id'];
                        foreach ($themePresets as $tId => $tData): 
                        ?>
                            <a href="/api/set_theme.php?theme=<?= urlencode($tId) ?>" class="<?= $currentThemeId === $tId ? 'active' : '' ?>" style="display: flex; align-items: center; gap: 8px;">
                                <span style="display: inline-block; width: 12px; height: 12px; border-radius: 50%; background: <?= htmlspecialchars($tData['primary_color']) ?>; box-shadow: 0 0 6px <?= htmlspecialchars($tData['primary_color']) ?>;"></span>
                                <?= __($tData['name']) ?>
                            </a>
                        <?php endforeach; ?>
                        <div style="border-top: 1px solid rgba(255,255,255,0.1); margin: 4px 0;"></div>
                        <a href="/api/set_theme.php?theme=default" style="font-size: 0.8rem; opacity: 0.8;"><?= __('Reset to Server Default') ?></a>
                    </div>
                </li>
            </ul>
        </nav>
    </header>