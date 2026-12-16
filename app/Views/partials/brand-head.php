<?php /** Brand head tags shared by every layout: favicon, app icons, manifest, theme colour, social image. */ ?>
<link rel="icon" href="<?= e(asset('brand/favicon.svg')) ?>" type="image/svg+xml">
<link rel="icon" href="<?= e(asset('brand/favicon-32.png')) ?>" type="image/png" sizes="32x32">
<link rel="apple-touch-icon" href="<?= e(asset('brand/apple-touch-icon.png')) ?>">
<link rel="manifest" href="<?= e(asset('brand/manifest.webmanifest')) ?>">
<meta name="theme-color" content="#FF5A2E">
<meta property="og:title" content="Order Karo">
<meta property="og:description" content="Order from your campus cafe, skip the queue.">
<meta property="og:image" content="<?= e(asset('brand/social.png')) ?>">
