<!DOCTYPE html>
<html lang="en">

<head>
  <meta charset="UTF-8" />
  {{--
    Favicons. The ?v= is deliberate: browsers cache favicons far more aggressively
    than ordinary assets (Safari and Firefox keep them well past a hard refresh),
    so a corrected icon is invisible without a new URL. Bump it whenever the
    artwork changes.

    Coverage: .ico with sizes="any" is what Safari and Edge reach for, and it now
    carries BMP-encoded 16/32/48/64 entries — a lone PNG-payload 16x16 is silently
    skipped by both. The SVG is preferred by Chrome and Firefox. apple-touch-icon
    is opaque because iOS applies its own mask and mishandles alpha.
  --}}
  {{-- The next interface carries its own tab icon (lime ground, dark knot), so a tab
       on it is told apart from a tab on the released one at a glance. --}}
  @php($fav = ($uiNext ?? false) ? 'favicon-next' : 'favicon')
  {{-- Both interfaces live on the same addresses, and Safari keeps one icon per site,
       so the next one gets its own version tag and its own touch icon (the one
       Safari uses for favourites and pinned tabs). --}}
  @php($favV = ($uiNext ?? false) ? 'n4' : '2')
  <link rel="icon" href="{{ asset($fav.'.ico') }}?v={{ $favV }}" sizes="any" />
  <link rel="icon" href="{{ asset($fav.'.svg') }}?v={{ $favV }}" type="image/svg+xml" />
  <link rel="icon" href="{{ asset($fav.'-32x32.png') }}?v={{ $favV }}" sizes="32x32" type="image/png" />
  <link rel="icon" href="{{ asset($fav.'-16x16.png') }}?v={{ $favV }}" sizes="16x16" type="image/png" />
  <link rel="apple-touch-icon" href="{{ asset(($uiNext ?? false) ? 'apple-touch-icon-next.png' : 'apple-touch-icon.png') }}?v={{ $favV }}" sizes="180x180" />
  <link rel="manifest" href="{{ asset(($uiNext ?? false) ? 'site-next.webmanifest' : 'site.webmanifest') }}?v={{ $favV }}" />
  {{-- Launch colour: matches the app's ground so the splash does not flash a
       different dark before the shell paints. --}}
  <meta name="theme-color" content="#0B0E14" />

  {{-- iOS home-screen install. Safari ignores the web manifest's display mode, so
       these are what make it open as an app with no browser chrome; the title is
       what appears under the icon. --}}
  <meta name="apple-mobile-web-app-capable" content="yes" />
  <meta name="apple-mobile-web-app-status-bar-style" content="black-translucent" />
  <meta name="apple-mobile-web-app-title" content="Nodus" />
  {{-- Keeps content clear of the notch / home indicator once the browser chrome is
       gone, paired with the safe-area padding in styles.scss. --}}
  <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover" />
  <meta name="robots" content="noindex, nofollow" />
  <title>Nodus</title>
  <link rel="stylesheet" type="text/css" href="{{ asset('loader.css') }}" />
  @vite(['resources/ts/main.ts'])
</head>

<body>
  <div id="app">
    <div id="loading-bg">
      <div class="loading-logo">
        <!-- Nodus mark -->
        <img src="{{ asset('favicon.svg') }}" width="64" height="64" alt="Nodus" />
      </div>
      <div class=" loading">
        <div class="effect-1 effects"></div>
        <div class="effect-2 effects"></div>
        <div class="effect-3 effects"></div>
      </div>
    </div>
  </div>
  
  <script @isset($cspNonce) nonce="{{ $cspNonce }}" @endisset>
    const loaderColor = localStorage.getItem('materialize-initial-loader-bg') || '#FFFFFF'
    const primaryColor = localStorage.getItem('materialize-initial-loader-color') || '#2BA24E'

    if (loaderColor)
      document.documentElement.style.setProperty('--initial-loader-bg', loaderColor)
    if (loaderColor)
      document.documentElement.style.setProperty('--initial-loader-bg', loaderColor)

    if (primaryColor)
      document.documentElement.style.setProperty('--initial-loader-color', primaryColor)
  </script>
</body>

</html>
