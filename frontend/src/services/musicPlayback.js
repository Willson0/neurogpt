import { shallowRef, ref } from 'vue'
import { createSpectrum } from './musicSpectrum'

export const currentSong = shallowRef(null)
let active

export function formatTime(seconds) {
  return Math.floor(seconds / 60) + ':' + String(Math.floor(seconds % 60)).padStart(2, '0')
}

// A library session can outlive its card. File previews always belong to their form.
export function createPlayback({ src, duration, song }) {
  if (song && currentSong.value?.song.key === song.key) return currentSong.value
  const audio = new Audio()
  const beats = shallowRef(null)
  const spectrum = createSpectrum(beats)
  const time = ref(0)
  const length = ref(Number(duration) || 0)
  const paused = ref(true)
  const playing = ref(false)
  const failed = ref(false)
  const volume = ref(1)
  const muted = ref(false)
  const inline = ref(false)
  const events = new AbortController()

  function sync() {
    if (Number.isFinite(audio.duration)) length.value = audio.duration
    time.value = audio.currentTime
  }
  function seek(seconds) {
    audio.currentTime = seconds
    time.value = seconds
  }
  function toggleMute() {
    muted.value = audio.muted = !muted.value
  }
  function adjustVolume(event) {
    const level = event.target.valueAsNumber
    muted.value = audio.muted = level === 0
    if (level) volume.value = audio.volume = level
  }
  function updateSpectrum() {
    if (playing.value && beats.value) spectrum.start()
    else spectrum.stop()
  }
  function on(type, fn) {
    audio.addEventListener(type, fn, { signal: events.signal })
  }
  function stop() {
    paused.value = true
    playing.value = false
    updateSpectrum()
  }
  function close() {
    events.abort()
    audio.pause()
    spectrum.dispose()
    audio.removeAttribute('src')
    audio.load()
    if (active === session) active = null
    if (currentSong.value === session) currentSong.value = null
  }
  function attach(el) {
    beats.value = el
    inline.value = !!el
    updateSpectrum()
    if (!el && (!song || currentSong.value !== session || audio.ended)) close()
  }
  async function toggle() {
    if (failed.value) {
      failed.value = false
      audio.load()
    } else if (!audio.paused) return audio.pause()
    try {
      spectrum.connect(audio)
      await audio.play()
    } catch (error) {
      if (error.name !== 'AbortError') failed.value = true
    }
  }

  const session = { song, inline, time, length, paused, playing, failed, muted, volume,
    seek, toggle, toggleMute, adjustVolume, attach, close, pause: () => audio.pause() }
  on('timeupdate', sync)
  on('durationchange', sync)
  on('play', () => {
    if (active && active !== session) {
      if (active.inline.value) active.pause()
      else active.close()
    }
    active = session
    currentSong.value = song ? session : null
    paused.value = false
  })
  on('playing', () => { playing.value = true; updateSpectrum() })
  on('waiting', () => { playing.value = false; updateSpectrum() })
  on('pause', stop)
  on('error', () => { failed.value = true; stop() })
  on('ended', () => { if (!inline.value) close() })
  audio.preload = 'metadata'
  audio.src = src
  return session
}
