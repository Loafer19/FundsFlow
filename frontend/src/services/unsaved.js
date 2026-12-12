import { ref } from 'vue'

/** True while the Types page holds edits that were not saved (App.vue asks before leaving the page). */
export const typesUnsaved = ref(false)
