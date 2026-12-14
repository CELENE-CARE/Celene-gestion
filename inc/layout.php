<?php
/* Gabarit des pages hors application : connexion, compte, installation. */
const CELENE_LOGO = '<svg viewBox="0 0 87 24" fill="#1D1D1B" role="img" aria-label="Celene"><path d="M69.2601 1.07264C68.2085 0.557386 67.0581 0.298137 65.8088 0.298137C64.5596 0.298137 63.4108 0.559006 62.3576 1.07264C61.353 1.5636 61.0581 2.00594 60.5525 2.51958V0.387254H57.3524V23.6144H60.5525V9.68458C60.5525 5.22063 63.3946 3.7737 63.9584 3.50311C64.5223 3.23251 65.1396 3.09641 65.8088 3.09641C66.478 3.09641 67.097 3.23251 67.6608 3.50311C68.2247 3.7737 68.667 4.14799 68.9862 4.62436C69.3054 5.10235 69.4253 5.9919 69.4659 6.57683C69.5242 7.41777 69.4659 23.6128 69.4659 23.6128H72.666V6.51688C72.666 5.48474 72.3613 4.07183 71.7521 3.18066C71.1429 2.29112 70.3117 1.5879 69.2601 1.07102V1.07264Z"/><path d="M10.3068 0.774507C9.2552 0.259249 8.10478 0 6.85714 0C5.60951 0 4.45747 0.259249 3.40589 0.774507C2.35431 1.28977 1.52309 1.99298 0.913854 2.88415C0.304618 3.77532 0 4.74912 0 5.80556V18.1928C0 19.2509 0.304618 20.2247 0.913854 21.1159C1.52309 22.0054 2.35431 22.7086 3.40589 23.2255C4.45747 23.7408 5.60789 24 6.85714 24C8.1064 24 9.25682 23.7408 10.3084 23.2255C11.36 22.7102 12.1896 22.0054 12.7988 21.1159C13.408 20.2247 13.7127 19.2509 13.7127 18.1928V15.8693H10.5126V18.1928C10.5126 18.7615 10.3521 19.2833 10.0329 19.7597C9.71375 20.2376 9.2714 20.6119 8.70754 20.8825C8.14367 21.1531 7.52633 21.2892 6.85714 21.2892C6.18796 21.2892 5.569 21.1531 5.00513 20.8825C4.44126 20.6119 3.99892 20.2376 3.67972 19.7597C3.36052 19.2833 3.20011 18.7599 3.20011 18.1928V5.80556C3.20011 5.23846 3.36052 4.7151 3.67972 4.23873C3.99892 3.76236 4.44126 3.38806 5.00513 3.11747C5.569 2.84688 6.18472 2.71078 6.85714 2.71078C7.52957 2.71078 8.14367 2.84688 8.70754 3.11747C9.2714 3.38806 9.71375 3.76236 10.0329 4.23873C10.3521 4.71672 10.5126 5.24008 10.5126 5.80556V8.12909H13.7127V5.80556C13.7127 4.7475 13.408 3.7737 12.7988 2.88253C12.1896 1.99298 11.3584 1.28977 10.3084 0.772887L10.3068 0.774507Z"/><path d="M32.8436 0.387254H29.6435V23.6144H40.2225V20.9036H32.8436V0.387254Z"/><path d="M42.8977 23.6144H53.4767V20.9036H46.0978V13.3546H53.4767V10.6454H46.0978V3.09641H53.4767V0.387254H42.8977V23.6144Z"/><path d="M86.5196 3.09641V0.387254H75.9422V23.6144H86.5196V20.9036H79.1407V13.3546H86.5196V10.6454H79.1407V3.09641H86.5196Z"/><path d="M16.3894 23.6144H26.9668V20.9036H19.5895V13.3546H26.9668V10.6454H19.5895V3.09641H26.9668V0.387254H16.3894V23.6144Z"/></svg>';

function page_open(string $title, bool $wide = false): void {
  security_headers();
  header('Content-Type: text/html; charset=utf-8');
  echo '<!DOCTYPE html><html lang="fr"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">';
  echo '<meta name="robots" content="noindex, nofollow"><title>' . h($title) . ' — Celene</title>';
  echo '<link rel="icon" href="favicon.ico?v=1" sizes="any"><link rel="icon" type="image/svg+xml" href="img/favicon.svg?v=1"><link rel="apple-touch-icon" href="img/apple-touch-icon.png?v=1">';
  echo '<link rel="preconnect" href="https://fonts.googleapis.com"><link href="https://fonts.googleapis.com/css2?family=DM+Sans:opsz,wght@9..40,400;9..40,500;9..40,600;9..40,700&family=Martian+Mono:wght@400;500&display=swap" rel="stylesheet">';
  echo '<link rel="stylesheet" href="css/auth.css?v=' . @filemtime(__DIR__ . '/../css/auth.css') . '"></head><body><main class="auth' . ($wide ? ' wide' : '') . '">';
  echo '<div class="logo">' . CELENE_LOGO . '<span>Gestion du cabinet</span></div>';
}
function page_close(): void { echo '</main></body></html>'; }
function flash_box(?string $ok, ?string $err): void {
  if ($ok) echo '<div class="msg ok" role="status">' . h($ok) . '</div>';
  if ($err) echo '<div class="msg err" role="alert">' . h($err) . '</div>';
}
