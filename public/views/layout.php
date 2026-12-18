<?php
declare(strict_types=1);

use Project1960\Nav;
use Project1960\View;

/** @var string $content */
/** @var string $title */
/** @var string $currentPath */
$title = $title ?? 'Project 1960';
$currentPath = $currentPath ?? '/';
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= View::e($title) ?></title>
    <link rel="preconnect" href="https://api.fontshare.com">
    <link rel="preconnect" href="https://cdn.fontshare.com">
    <!-- Same split as rizzn.net: Fontshare drops the other families when Sharpie shares a request -->
    <link href="https://api.fontshare.com/v2/css?f[]=sharpie@700&display=swap" rel="stylesheet">
    <link href="https://api.fontshare.com/v2/css?f[]=technor@400,600,700&f[]=satoshi@400,500,700&display=swap" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.10.0/font/bootstrap-icons.css" rel="stylesheet">
    <link href="/assets/css/app.css" rel="stylesheet">
</head>
<body class="site-exterior">
    <a class="skip-link" href="#main">Skip to content</a>

    <header class="masthead">
        <nav class="navbar navbar-expand-lg" aria-label="Site">
            <div class="masthead-inner">
                <a class="brand navbar-brand" href="/">Project 1960</a>
                <button class="navbar-toggler nav-burger" type="button" data-bs-toggle="collapse" data-bs-target="#navbarNav" aria-controls="navbarNav" aria-expanded="false" aria-label="Toggle navigation">
                    <span></span><span></span><span></span>
                </button>
                <div class="collapse navbar-collapse" id="navbarNav">
                    <ul class="navbar-nav navlinks ms-auto">
                        <?php foreach (Nav::items() as $item): ?>
                            <?php $isActive = Nav::isActive($item['href'], $currentPath); ?>
                            <li class="nav-item">
                                <a class="nav-link<?= $isActive ? ' active' : '' ?>" href="<?= View::e($item['href']) ?>"<?= $isActive ? ' aria-current="page"' : '' ?>><?= View::e($item['label']) ?></a>
                            </li>
                        <?php endforeach; ?>
                    </ul>
                </div>
            </div>
        </nav>
    </header>

    <main id="main" class="site-main" tabindex="-1">
        <?= $content ?>
    </main>

    <footer class="site-footer ledger-footer">
        <div class="container footer-inner colophon">
            <p class="colophon-mark">
                <span class="colophon-logo">Project 1960</span>
                <span class="colophon-issue">An independent 18 U.S.C. § 1960 docket</span>
            </p>
            <nav class="footer-navlinks" aria-label="Footer">
                <a href="/cases">Cases</a>
                <a href="/patterns">Patterns</a>
                <a href="/enrichment">Enrichment</a>
                <a href="/about">About</a>
                <a href="https://ledger.rizzn.net/" target="_blank" rel="noopener">Ledger</a>
                <a href="https://rizzn.net/" target="_blank" rel="noopener">rizzn.net</a>
                <a href="https://www.decisionsciencecorp.com/" target="_blank" rel="noopener">DSC</a>
            </nav>
            <div class="colophon-meta">
                <div class="footer-dsc">
                    <a class="dsc-lockup" href="https://www.decisionsciencecorp.com/" target="_blank" rel="noopener" aria-label="Decision Science Corp">
                        <span class="dsc-lockup-primary">
                            <img class="dsc-lockup-img" src="/assets/dsc-logo.svg" alt="" width="180" height="44">
                            <span class="dsc-lockup-name">Decision Science Corp</span>
                        </span><span class="dsc-lockup-tag">powered deep research.</span>
                    </a>
                </div>
                <p class="footer-license">
                    Content on this site is licensed under
                    <a href="https://creativecommons.org/licenses/by-sa/4.0/" target="_blank" rel="license noopener">CC BY-SA 4.0</a>
                    unless a page says otherwise.
                </p>
            </div>
        </div>
    </footer>

    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
</body>
</html>
