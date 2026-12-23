// The curated DaisyUI themes, grouped as Settings → Appearance shows them. main.css compiles only these.
// Every group has an even count, so the 2-column grid never ends with an orphan button.

export const DEFAULT_THEME = 'bumblebee'

export const THEME_GROUPS = [
    {
        label: 'Light',
        themes: ['bumblebee', 'light', 'winter', 'nord', 'corporate', 'emerald', 'caramellatte', 'silk'],
    },
    { label: 'Dark', themes: ['dark', 'dim', 'night', 'dracula', 'sunset', 'coffee'] },
    { label: 'Fun', themes: ['synthwave', 'halloween', 'aqua', 'valentine'] },
]

export const ALLOWED_THEMES = THEME_GROUPS.flatMap((group) => group.themes)

const THEME_LABELS = {
    caramellatte: 'Caramel Latte',
}

/** A saved or requested theme that is no longer shipped falls back to the default. */
export const normalizeTheme = (theme) => (ALLOWED_THEMES.includes(theme) ? theme : DEFAULT_THEME)

export const themeLabel = (theme) => THEME_LABELS[theme] ?? theme.charAt(0).toUpperCase() + theme.slice(1)
