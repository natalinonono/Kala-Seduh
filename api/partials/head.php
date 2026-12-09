<?php
/**
 * Partial HTML <head> bersama untuk seluruh halaman Kala Seduh Slow Bar.
 * Menghubungkan Google Fonts (EB Garamond & Manrope), Material Symbols,
 * Tailwind CSS CDN + palet tema Slow Bar (Warm Cream, Deep Espresso, Terracotta).
 */

declare(strict_types=1);

$pageTitle = $pageTitle ?? 'Kala Seduh — Slow Bar & Manual Brew';
$isPrintPage = $isPrintPage ?? false;
?>
<!DOCTYPE html>
<html lang="id">
<head>
  <meta charset="utf-8" />
  <meta name="viewport" content="width=device-width, initial-scale=1.0" />
  <title><?= e($pageTitle) ?></title>
  <link rel="icon" type="image/svg+xml" href="/favicon.svg" />
  <link rel="preconnect" href="https://fonts.googleapis.com" />
  <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin />
  <link rel="preconnect" href="https://images.unsplash.com" crossorigin />
  <link rel="dns-prefetch" href="https://cdn.tailwindcss.com" />
  <link href="https://fonts.googleapis.com/css2?family=EB+Garamond:ital,wght@0,500;1,400;1,500&family=Instrument+Serif:ital@0;1&family=JetBrains+Mono:wght@400;500;600;700&family=Plus+Jakarta+Sans:wght@400;500;600;700;800&display=swap" rel="stylesheet" />
  <link href="https://fonts.googleapis.com/css2?family=Material+Symbols+Outlined:opsz,wght,FILL,GRAD@20..48,300..600,0..1,-50..200" rel="stylesheet" />
  <script src="https://cdn.tailwindcss.com"></script>
  <script>
    tailwind.config = {
      theme: {
        extend: {
          colors: {
            cream: '#F7F4EE',
            paper: '#FFFFFF',
            surface: '#FCFBF8',
            'surface-low': '#F3EFE6',
            'surface-mid': '#EDE7DC',
            'surface-high': '#E5DDD0',
            espresso: '#1D1512',
            'espresso-dark': '#120C09',
            terracotta: '#C86D51',
            'terracotta-dark': '#AC553B',
            'terracotta-soft': '#FCEEE9',
            sage: '#5E6F64',
            'sage-soft': '#E6F1EC',
            'sage-text': '#2F6853',
            sand: '#E4DDD0',
            muted: '#5D534C',
            outline: '#8C8178',
          },
          fontFamily: {
            serif: ['"Instrument Serif"', '"EB Garamond"', 'Georgia', 'serif'],
            sans: ['"Plus Jakarta Sans"', 'system-ui', '-apple-system', 'sans-serif'],
            mono: ['"JetBrains Mono"', 'ui-monospace', 'monospace'],
          },
          boxShadow: {
            ambient: '0 16px 40px -12px rgba(29, 21, 18, 0.10), 0 4px 14px -2px rgba(29, 21, 18, 0.04)',
            float: '0 20px 45px -10px rgba(18, 12, 9, 0.25)',
          },
        },
      },
    };
  </script>
  <style>
    @layer base {
      html {
        scroll-behavior: smooth;
        scroll-padding-top: 5.5rem;
      }
      body {
        background-color: #F7F4EE;
        color: #1D1512;
        font-family: 'Plus Jakarta Sans', system-ui, -apple-system, sans-serif;
        -webkit-font-smoothing: antialiased;
      }
    }
    .font-editorial {
      font-family: 'Instrument Serif', 'EB Garamond', Georgia, serif;
      letter-spacing: -0.015em;
    }
    .font-mono-tech {
      font-family: 'JetBrains Mono', ui-monospace, monospace;
      font-variant-numeric: tabular-nums;
    }
    .tabular-nums {
      font-variant-numeric: tabular-nums;
    }
    .no-scrollbar::-webkit-scrollbar {
      display: none;
    }
    .no-scrollbar {
      -ms-overflow-style: none;
      scrollbar-width: none;
    }
  </style>
  <?php if ($isPrintPage): ?>
  <link rel="stylesheet" href="/css/print.css" />
  <?php endif; ?>
</head>
