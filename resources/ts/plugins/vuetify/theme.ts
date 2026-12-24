import type { ThemeDefinition } from 'vuetify'

/**
 * UI accent — blue.
 *
 * The T568B green (#2BA24E) is still the brand: it stays on the mark and it stays as
 * the colour of "up". What it stopped being is the interface accent, because a green
 * that also means "circuit healthy" cannot simultaneously mean "this control is
 * primary" — severity is load-bearing in this app, so the accent has to sit outside
 * the red/amber/green vocabulary entirely.
 *
 * Blue rather than indigo: the indigo carried a purple cast that read as a product
 * accent rather than infrastructure software.
 */
export const staticPrimaryColor = '#2563EB'
export const staticPrimaryDarkenColor = '#1D4ED8'

/**
 * The accent of the next-generation look: lime on the dark ground, a deep green on
 * the light one. It marks the active control and the main action. Severity keeps its
 * own red, amber and green; the lime is brighter and yellower than the "up" green,
 * and it never appears on a status.
 */
export const nxAccent = { dark: '#B9F03C', darkDarken: '#A3D62F', light: '#4F9A12', lightDarken: '#427F0F' }

/** The brand green, kept for the mark and for anything that means "healthy". */
export const brandGreen = '#2BA24E'

export const themes: Record<string, ThemeDefinition> = {
  light: {
    dark: false,
    colors: {
      'primary': nxAccent.light,
      'on-primary': '#fff',
      'primary-darken-1': nxAccent.lightDarken,
      'secondary': '#6B7590',
      'secondary-darken-1': '#5A6478',
      'on-secondary': '#fff',
      'success': '#16A34A',
      'success-darken-1': '#12833C',
      'on-success': '#fff',
      'info': '#0EA5E9',
      'info-darken-1': '#0C93D1',
      'on-info': '#fff',
      'warning': '#D97706',
      'warning-darken-1': '#C26A05',
      'on-warning': '#fff',
      'error': '#E5484D',
      'error-darken-1': '#CE3F44',
      'on-error': '#fff',
      // Cool off-white ground with white cards lifted off it. The ground is what
      // gives the elevated look somewhere to sit — a white page under white cards
      // has nothing to separate them but shadow, which reads muddy.
      'background': '#EEF1F5',
      'on-background': '#1A2233',
      'surface': '#FFFFFF',
      'on-surface': '#1A2233',
      'grey-50': '#FAFAFA',
      'grey-100': '#F5F5F5',
      'grey-200': '#EEEEEE',
      'grey-300': '#E0E0E0',
      'grey-400': '#BDBDBD',
      'grey-500': '#9E9E9E',
      'grey-600': '#757575',
      'grey-700': '#616161',
      'grey-800': '#424242',
      'grey-900': '#212121',
      'perfect-scrollbar-thumb': '#dbdade',
      'skin-bordered-background': '#fff',
      'skin-bordered-surface': '#fff',
      'expansion-panel-text-custom-bg': '#fafafa',
      'track-bg': '#FAFAFD',
      'chat-bg': '#F7F6FA',
    },

    variables: {
      'code-color': '#d400ff',
      'overlay-scrim-background': '#262B43',
      'tooltip-background': '#282A42',
      'overlay-scrim-opacity': 0.5,
      'hover-opacity': 0.06,
      'focus-opacity': 0.1,
      'selected-opacity': 0.08,
      'activated-opacity': 0.16,
      'pressed-opacity': 0.14,
      'dragged-opacity': 0.1,
      'disabled-opacity': 0.4,
      'border-color': '#1A2233',
      'border-opacity': 0.1,
      'table-header-color': '#FAFBFD',
      'high-emphasis-opacity': 0.9,
      'medium-emphasis-opacity': 0.7,

      // 👉 shadows
      // Two-layer, low-opacity elevation. The old values were heavy enough that
      // cards read as stamped onto the page; the lift should be felt, not seen.
      'shadow-key-umbra-color': '#101828',
      'shadow-xs-opacity': '0.04',
      'shadow-sm-opacity': '0.06',
      'shadow-md-opacity': '0.08',
      'shadow-lg-opacity': '0.10',
      'shadow-xl-opacity': '0.12',
    },
  },

  dark: {
    dark: true,
    colors: {
      'primary': nxAccent.dark,
      'on-primary': '#10140A',
      'primary-darken-1': nxAccent.darkDarken,
      'secondary': '#6B7590',
      'secondary-darken-1': '#5A6478',
      'on-secondary': '#fff',
      // Severity is the Terminal palette — the same three values as
      // `utils/severity.ts`, which is what the chart paths use where a CSS
      // variable cannot reach. These were #16A34A / #D97706, inherited from the
      // pre-Terminal palette and never updated, so the theme disagreed with the
      // documented severity colours and with every page that hardcoded them.
      // Amber also gains real contrast on the near-black ground: #D97706 is
      // 6.06:1 against #0B0E14 where #F5A623 is 9.53:1 (WCAG, measured). That
      // matters because amber is the "degraded" signal on a wall display and has
      // to read from across the room. Green is a wash on contrast — #16A34A is
      // 5.86:1 and #2BA24E is 5.87:1 — so that swap is about agreeing with the
      // documented palette, nothing else.
      'success': '#2BA24E',
      'success-darken-1': '#25883F',
      'on-success': '#fff',
      'info': '#0EA5E9',
      'info-darken-1': '#0C93D1',
      'on-info': '#fff',
      'warning': '#F5A623',
      'warning-darken-1': '#D18D1D',
      'on-warning': '#0B0E14',
      'error': '#E5484D',
      'error-darken-1': '#CE3F44',
      'on-error': '#fff',
      // Terminal ground. Near-black, cool, one shade of surface above it and a
      // hairline between — the whole visual system is rules, not cards.
      'background': '#0A0D13',
      'on-background': '#D7DCE4',
      'surface': '#131924',
      'on-surface': '#D7DCE4',
      'grey-50': '#1B2029',
      'grey-100': '#232833',
      'grey-200': '#4A5072',
      'grey-300': '#5E6692',
      'grey-400': '#7983BB',
      'grey-500': '#8692D0',
      'grey-600': '#AAB3DE',
      'grey-700': '#B6BEE3',
      'grey-800': '#CFD3EC',
      'grey-900': '#E7E9F6',
      'perfect-scrollbar-thumb': '#2E3540',
      'skin-bordered-background': '#20252E',
      'skin-bordered-surface': '#20252E',
      'expansion-panel-text-custom-bg': '#262C36',
      'track-bg': '#2A303B',
      'chat-bg': '#242A34',
    },

    variables: {
      'code-color': '#d400ff',
      'overlay-scrim-background': '#0C0F14',
      'tooltip-background': '#F5F5F5',
      'overlay-scrim-opacity': 0.6,
      'hover-opacity': 0.06,
      'focus-opacity': 0.1,
      'selected-opacity': 0.08,
      'activated-opacity': 0.16,
      'pressed-opacity': 0.14,
      'disabled-opacity': 0.4,
      'dragged-opacity': 0.1,
      // Exact hairline, not a translucent guess — every rule in the Terminal
      // system is this one colour.
      'border-color': '#1E242E',
      'border-opacity': 1,
      'table-header-color': '#0E1219',
      'high-emphasis-opacity': 0.9,
      'medium-emphasis-opacity': 0.7,

      // 👉 Shadows
      'shadow-key-umbra-color': '#101121',
      'shadow-xs-opacity': '0.20',
      'shadow-sm-opacity': '0.24',
      'shadow-md-opacity': '0.26',
      'shadow-lg-opacity': '0.28',
      'shadow-xl-opacity': '0.30',
    },
  },
}

export default themes
