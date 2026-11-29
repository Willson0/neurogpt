import { createApp } from 'vue'
import { createPinia } from 'pinia'
import '@fontsource/onest/cyrillic-400.css'
import '@fontsource/onest/cyrillic-600.css'
import '@fontsource/onest/latin-400.css'
import '@fontsource/onest/latin-600.css'
import '@fontsource/unbounded/cyrillic-600.css'
import '@fontsource/unbounded/latin-600.css'
import './styles/app.css'
import App from './App.vue'
import { tg } from './services/telegram'
import { dragScroll } from './services/dragScroll'

import { theme } from './services/theme'

import { adminLink } from './stores/app'
import { hasLinkInQuery, readLink } from './services/deeplink'

// On return from the reader Telegram can still have the old start_param in session storage.
const answer = (location.hash || hasLinkInQuery()) && /^answer-(\d{1,20})$/.exec(readLink())
if (adminLink()) {
  location.replace('/admin.html' + location.search)
} else if (location.pathname === '/answer' || location.pathname === '/answer/') {
  location.replace('/answer.html' + location.search + location.hash)
} else if (answer) {
  location.replace(`/answer?id=${answer[1]}` + location.hash)
} else {
  document.documentElement.classList.add('js')
  theme.restore()
  tg.init()

  createApp(App).use(createPinia()).directive('drag-scroll', dragScroll).mount('#app')
}
