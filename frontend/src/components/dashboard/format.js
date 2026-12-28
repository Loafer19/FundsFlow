import { formatDate } from '../../services/formatters.js'

// Format a card/tracker ISO date using the user's preferred date format.
export const dmy = (date) => (date ? formatDate(date) : '')
