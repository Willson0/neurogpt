// Share one output device across the library. Each media element can only be bound once.
let context
let users = 0

export function createSpectrum(beats) {
  const reduced = window.matchMedia('(prefers-reduced-motion: reduce)')
  let source, analyser, bins, frame, lastTime, edges, levels
  let startedAt
  let bass = 0
  let active = false

  function connect(audio) {
    // A cross-origin media source without CORS would produce silent Web Audio output.
    if (!window.AudioContext || new URL(audio.src).origin !== location.origin) return
    if (!source && reduced.matches) return
    try {
      context ??= new AudioContext()
      if (context.state !== 'running') context.resume().catch(() => {})
      if (source) return
      analyser = context.createAnalyser()
      analyser.fftSize = 2048
      analyser.smoothingTimeConstant = .25
      bins = new Float32Array(analyser.frequencyBinCount)
      source = context.createMediaElementSource(audio)
      users++
      // Tap the signal in parallel so the analyser never changes the playback gain.
      source.connect(context.destination)
      source.connect(analyser)
    } catch {
      // Leave native playback available in webviews without audio analysis.
      analyser = null
    }
  }

  function draw(now) {
    frame = requestAnimationFrame(draw)
    if (now - lastTime < 1000 / 60 - 1) return
    const elapsed = Math.min(now - lastTime, 100)
    lastTime = now
    const bars = beats.value.children
    const n = bars.length
    if (!n) return
    if (levels?.length !== n) {
      // Logarithmic frequency bands spread the bass and midrange over more pixels.
      const hzPerBin = context.sampleRate / analyser.fftSize
      const high = Math.min(16000, context.sampleRate / 2)
      edges = Array.from({ length:n + 1 }, (_, i) => Math.round(45 * (high / 45) ** (i / n) / hzPerBin))
      levels = new Float32Array(n)
    }
    analyser.getFloatFrequencyData(bins)
    const blend = Math.min(1, (now - startedAt) / 360)
    const release = Math.exp(-elapsed / 115)
    let low = 0
    for (let i = 0; i < n; i++) {
      let db = bins[edges[i]]
      for (let j = edges[i] + 1; j < edges[i + 1]; j++) db = Math.max(db, bins[j])
      // A slight treble lift keeps hats and consonants visible alongside a kick.
      const target = Math.min(1, Math.max(0, (db + 76 + 12 * i / n) / 62))
      const level = Math.max(target, levels[i] * release)
      levels[i] = level
      if (i < n * .22) low = Math.max(low, level)
      const rest = blend < 1 ? Number(bars[i].style.getPropertyValue('--rest')) : 0
      const scale = rest + (.12 + .88 * level - rest) * blend
      bars[i].style.transform = 'scaleY(' + scale.toFixed(3) + ')'
    }
    bass = Math.max(low ** 3, bass * release)
    beats.value.closest('.music-player').style.setProperty('--bass', bass.toFixed(3))
  }

  function refresh() {
    cancelAnimationFrame(frame)
    if (active && analyser && !reduced.matches) {
      startedAt = performance.now()
      lastTime = 0
      frame = requestAnimationFrame(draw)
    } else {
      levels = null
      bass = 0
      if (!beats.value) return
      for (const bar of beats.value.children) bar.style.removeProperty('transform')
      beats.value.closest('.music-player').style.removeProperty('--bass')
    }
  }
  reduced.addEventListener('change', refresh)
  return {
    connect,
    start() { active = true; refresh() },
    stop() { active = false; refresh() },
    dispose() {
      reduced.removeEventListener('change', refresh)
      cancelAnimationFrame(frame)
      if (!source) return
      source.disconnect()
      if (--users === 0) {
        context.close().catch(() => {})
        context = null
      }
    },
  }
}
