import './edition.css'
import './shop.css'
import './company.css'
import './shopping.css'
import './editorial.css'
import { shopping, panel, updateTools } from './shopping'

type Frame = {
  focus?: string
  alt: string
  colour?: string
  asset: string
  src: string
  set: string
  ref: number
  url: string
  name: string
}
const byId = (id: string) => document.getElementById(id)!
const drawer = byId('drawer') as HTMLDialogElement
const motion = matchMedia('(prefers-reduced-motion:reduce)')
const connection = (
  navigator as Navigator & { connection?: EventTarget & { saveData?: boolean } }
).connection
const elements = (el: ParentNode, selector: string) =>
  Array.from(el.querySelectorAll<HTMLElement>(selector))
const conserving = () =>
  motion.matches ||
  Boolean(connection?.saveData) ||
  matchMedia('(prefers-reduced-data:reduce)').matches
const clamp = (v: number) => Math.min(1, Math.max(0, v))
// Landscape phones keep the static chapters: the pinned blocks cannot fit their height.
const short = matchMedia('(orientation:landscape) and (max-height:550px)')
// CR-04: shown progress follows the scroll position at a capped rate, so a fast flick still
// plays the sequence out, finishing about a second later. Scrolling itself is never held.
function follower(apply: (value: number) => void) {
  let shown = -1,
    goal = 0,
    last = 0,
    frame = 0
  function step(now: number) {
    frame = 0
    const dt = Math.min(0.05, Math.max(0, now - last) / 1000)
    last = now
    const gap = goal - shown
    const rate = Math.min(1.25, Math.abs(gap) / 0.1)
    shown =
      Math.abs(gap) < 0.002
        ? goal
        : shown + Math.sign(gap) * Math.min(Math.abs(gap), rate * dt)
    apply(shown)
    if (shown !== goal) frame = requestAnimationFrame(step)
  }
  return {
    to(value: number) {
      goal = value
      if (shown < 0) {
        shown = value
        apply(value)
      } else if (!frame && shown !== goal) {
        last = performance.now()
        frame = requestAnimationFrame(step)
      }
    },
    stop() {
      cancelAnimationFrame(frame)
      frame = 0
      shown = -1
    },
  }
}
// CR-04/DF-02: the section is sized from the pinned block's measured height, so enlarged text or
// page zoom cannot collapse the scroll distance. A block taller than the screen is held with its
// lower edge at the bottom of the screen. The last fifth of the distance holds the finished state.
function pinned(
  section: HTMLElement,
  pin: HTMLElement,
  enabled: () => boolean,
  apply: (progress: number) => void,
  reset: () => void,
) {
  const follow = follower(apply)
  let on = false,
    top = 0,
    travel = 1,
    pad = 0,
    queued = false
  // Never while the drawer locks the page (its scrollbar change would resize the section under
  // the visitor); and the section height is written only when it changes.
  function measure() {
    if (drawer.open) return
    on = enabled() && !short.matches
    if (!on) {
      section.style.removeProperty('height')
      section.style.removeProperty('min-height')
      pin.style.removeProperty('top')
      follow.stop()
      reset()
      return
    }
    const style = getComputedStyle(section)
    pad = parseFloat(style.paddingTop) || 0
    const extra =
      style.boxSizing === 'border-box'
        ? pad + (parseFloat(style.paddingBottom) || 0)
        : 0
    const height = pin.offsetHeight
    pin.style.removeProperty('top')
    top = Math.min(parseFloat(getComputedStyle(pin).top) || 0, innerHeight - height)
    travel = Math.round(innerHeight * 1.1)
    pin.style.top = top + 'px'
    section.style.minHeight = '0'
    const total = height + travel + extra + 'px'
    if (section.style.height !== total) section.style.height = total
    update()
  }
  function update() {
    queued = false
    if (!on) return
    const passed = top - section.getBoundingClientRect().top - pad
    follow.to(clamp(passed / travel / 0.8))
  }
  addEventListener(
    'scroll',
    () => {
      if (!queued) {
        queued = true
        requestAnimationFrame(update)
      }
    },
    { passive: true },
  )
  addEventListener('resize', measure)
  for (const query of [motion, short, connection])
    query?.addEventListener('change', measure)
  new ResizeObserver(measure).observe(pin)
  new MutationObserver(measure).observe(drawer, {
    attributes: true,
    attributeFilter: ['open'],
  })
  return measure
}
function pressed(nodes: HTMLElement[], selected: HTMLElement) {
  for (const node of nodes)
    node.setAttribute('aria-pressed', String(selected === node))
}
function hydrate(el: Element) {
  el.querySelectorAll<HTMLTemplateElement>('template[data-delayed]').forEach(
    (t) => t.replaceWith(t.content),
  )
}
const lazy = new IntersectionObserver(
  (entries) => {
    for (const entry of entries)
      if (entry.isIntersecting) {
        hydrate(entry.target)
        lazy.unobserve(entry.target)
      }
  },
  { rootMargin: '360px' },
)
document
  .querySelectorAll('template[data-delayed]')
  .forEach((t) => lazy.observe(t.parentElement!))
function swap(node: Element, frame: Frame) {
  hydrate(node)
  const image = node.querySelector('img')!
  node.querySelector('source')!.srcset = frame.set
  for (const point of ['top','left','right','bottom','center']) {
    image.classList.toggle('crop-'+point,frame.focus===point)
  }
  image.src = frame.src
  image.alt = frame.alt || ''
  image.dataset.pic = String(frame.ref)
}
function film() {
  const video = byId('film') as HTMLVideoElement
  const section = video.closest<HTMLElement>('.hero')!
  const toggle = byId('play'),
    note = byId('filmNote')
  let visible = false,
    manual = false,
    denied = false,
    chosen = false,
    anim = 0,
    attempt = 0,
    playing = false
  function label(running: boolean) {
    toggle.dataset.playing = String(running)
    toggle.setAttribute(
      'aria-label',
      running ? 'Pause opening film' : 'Play opening film',
    )
  }
  function reveal() {
    cancelAnimationFrame(anim)
    if (motion.matches) {
      section.style.setProperty('--reveal', '1')
      return
    }
    const z = Math.min(1, Math.max(0, (video.currentTime - 0.88) / 0.68))
    section.style.setProperty('--reveal', String(z * z * (3 - 2 * z)))
    if (video.currentTime < 1.6 && !video.paused)
      anim = requestAnimationFrame(reveal)
  }
  function suspend() {
    attempt++
    playing = false
    video.autoplay = false
    video.pause()
    cancelAnimationFrame(anim)
    label(false)
  }
  function fallback() {
    denied = true
    suspend()
    section.classList.add('posterOnly', 'posterRest')
    section.style.setProperty('--reveal', '0')
    note.textContent = 'Film paused. Use play to try again.'
  }
  // CR-01: a conserve preference keeps the poster and shows the play control; the film is
  // requested only after the visitor presses it.
  function sync() {
    toggle.hidden = false
    if (conserving() && !chosen) {
      suspend()
      section.classList.add('posterOnly', 'posterRest')
      section.style.setProperty('--reveal', '0')
      if (video.hasAttribute('src')) {
        video.removeAttribute('src')
        video.load()
      }
      return
    }
    if (!visible || document.hidden || drawer.open || manual || denied) {
      suspend()
      return
    }
    if (playing) return
    playing = true
    const current = ++attempt
    video.muted = true
    video.autoplay = true
    if (!video.hasAttribute('src')) {
      // A film may have one, two or three sizes: the preferred one, else the next larger, else the largest.
      const preferred =
        innerWidth <= 480 && devicePixelRatio <= 1 ? 480 : innerWidth <= 1024 ? 720 : 1080
      const sizes = [480, 720, 1080].filter((width) => video.dataset['film' + width])
      const width = sizes.find((size) => size >= preferred) ?? sizes.at(-1)
      video.src = video.dataset['film' + width]!
    }
    video
      .play()
      .then(() => {
        if (current !== attempt) return
        section.classList.remove('posterOnly', 'posterRest')
        note.textContent = ''
        label(true)
        reveal()
      })
      .catch(() => {
        if (current === attempt) fallback()
      })
  }
  toggle.onclick = () => {
    if (!playing) chosen = true
    manual = playing
    denied = false
    sync()
  }
  video.onpause = () => {
    if (video.paused && playing) {
      manual = true
      suspend()
    }
  }
  video.onerror = () => {
    if (video.hasAttribute('src')) {
      fallback()
      video.removeAttribute('src')
    }
  }
  video.ontimeupdate = () => {
    if (!video.paused) reveal()
  }
  motion.addEventListener('change', sync)
  connection?.addEventListener('change', sync)
  document.addEventListener('visibilitychange', sync)
  new MutationObserver(sync).observe(drawer, {
    attributes: true,
    attributeFilter: ['open'],
  })
  const observe = () =>
    new IntersectionObserver(([entry]) => {
      visible = entry.isIntersecting
      sync()
    }).observe(section)
  if (document.readyState === 'complete') observe()
  else window.addEventListener('load', observe, { once: true })
}
if (byId('film')) film()
const smooth = (v: number) => v * v * (3 - 2 * v)
const company = byId('company')
if (company) {
  const phone = matchMedia('(max-width:720px)')
  const frames = elements(company, '.companyFrames a')
  const enter = (el: HTMLElement) => (value: number) =>
    el.style.setProperty('--enter', smooth(value).toFixed(4))
  const follow = frames.map((el) => follower(enter(el)))
  let frame = 0
  function updateStudio() {
    frame = 0
    const height = window.innerHeight
    const positions = frames.map((el) => el.getBoundingClientRect().top)
    frames.forEach((_, i) =>
      follow[i].to(clamp((positions[i] / height - 0.11) / 0.89)),
    )
  }
  function scheduleStudio() {
    if (!frame) frame = requestAnimationFrame(updateStudio)
  }
  // CR-03: wider screens pin the three frames, which rise into place one after another.
  const remeasure = pinned(
    company,
    company.querySelector<HTMLElement>('.companyPin')!,
    () => !phone.matches && !conserving(),
    (p) =>
      frames.forEach((el, i) =>
        el.style.setProperty(
          '--enter',
          (1 - smooth(clamp((p - i * 0.12) / 0.76))).toFixed(4),
        ),
      ),
    () => frames.forEach((el) => el.style.removeProperty('--enter')),
  )
  let visible = false,
    running = false
  function monitor() {
    const enabled = visible && phone.matches && !conserving()
    if (enabled === running) return
    running = enabled
    follow.forEach((f) => f.stop())
    if (enabled) {
      addEventListener('scroll', scheduleStudio, { passive: true })
      addEventListener('resize', scheduleStudio)
      scheduleStudio()
    } else {
      removeEventListener('scroll', scheduleStudio)
      removeEventListener('resize', scheduleStudio)
      cancelAnimationFrame(frame)
      frame = 0
      if (phone.matches)
        frames.forEach((el) => el.style.removeProperty('--enter'))
    }
  }
  new IntersectionObserver(
    ([entry]) => {
      visible = entry.isIntersecting
      monitor()
    },
    { rootMargin: '160px' },
  ).observe(company)
  phone.addEventListener('change', remeasure)
  for (const query of [phone, motion, connection])
    query?.addEventListener('change', monitor)
}
const diamond = byId('diamond')
if (diamond) {
  // CR-02: the right photograph starts at the left one's closest zoom and opens out as the
  // left closes in (edition.css); DF-02: sized by pinned(), so it also runs at 200% zoom.
  pinned(
    diamond,
    diamond.querySelector<HTMLElement>('.pin')!,
    () => !motion.matches,
    (p) => diamond.style.setProperty('--progress', p.toFixed(4)),
    () => diamond.style.removeProperty('--progress'),
  )
  const choices = elements(diamond, '[data-crochet]')
  for (const button of choices)
    button.onclick = () => {
      pressed(choices, button)
      const frame: Frame = JSON.parse(button.dataset.photo!)
      const link = diamond.querySelector<HTMLAnchorElement>('.crochet')!
      swap(link, frame)
      link.href = frame.url + '?frame=' + frame.ref
    }
}
const whole = elements(document, '[data-whole]')
for (const b of whole)
  b.onclick = () => {
    pressed(whole, b)
    byId('material').classList.toggle('whole', b.dataset.whole === '1')
    const link = byId('material').querySelector<HTMLAnchorElement>('a')!
    const url = new URL(link.href)
    url.searchParams.set('frame', b.dataset.whole === '1' ? '202' : '314')
    link.href = url.href
  }
const street = byId('street')
if (street) {
  const shots: Record<number, Frame> = JSON.parse(street.dataset.photos!)
  const refs = [82, 117, 154, 160, 121].filter((k) => shots[k])
  const looks = elements(street, 'button[data-look]')
  let index = 0,
    look = 82
  function render() {
    const frame = shots[index === 0 ? look : refs[index]]
    street.dataset.look = String(look)
    street.dataset.piece = String(
      ({ 82: 5, 117: 4, 154: 9, 160: 10, 121: 11 } as Record<number, number>)[
        refs[index]
      ],
    )
    // DF-01: hidden but still laid out (edition.css), so the arrows never move.
    byId('locationLooks').classList.toggle('off', index !== 0)
    byId('stitle').textContent = frame.name
    byId('scount').textContent = index + 1 + ' / ' + refs.length
    const figure = street.querySelector('figure')!
    swap(figure, frame)
    const image = figure.querySelector('img')!
    image.classList.remove('fadein')
    void image.offsetWidth
    image.classList.add('fadein')
    byId('sopen').setAttribute('href', frame.url + '?frame=' + frame.ref)
  }
  for (const b of looks)
    b.onclick = () => {
      look = Number(b.dataset.look)
      pressed(looks, b)
      render()
    }
  byId('nextStreet').onclick = () => {
    index = (index + 1) % refs.length
    render()
  }
  byId('prevStreet').onclick = () => {
    index = (index + refs.length - 1) % refs.length
    render()
  }
  render()
}

function product(root: HTMLElement) {
  const plate = root.querySelector<HTMLElement>('.imagePlate')!
  const frames = elements(root, '[data-frame]'),
    shades = elements(root, '[data-shade]'),
    options = elements(root, '[data-option]')
  const chart = root.querySelector<HTMLElement>('#chartPlate')!
  const purchase = shopping(root, showPanel)
  const guide = root.querySelector<HTMLButtonElement>('[data-guide-link]')
  if (guide) {
    guide.hidden = false
    guide.onclick = () => {
      frame(active.length - 1)
      plate.focus({ preventScroll: true })
      plate.scrollIntoView({ block: 'center' })
    }
  }
  const parse = (el: HTMLElement): Frame | null => JSON.parse(el.dataset.frame!)
  let active: HTMLElement[] = [],
    current = 0
  function frame(i: number) {
    if (!active.length) return
    current = (i + active.length) % active.length
    const shot = parse(active[current])
    pressed(frames, active[current])
    chart.hidden = !!shot
    plate.dataset.guide = String(!shot)
    if (shot) swap(plate, shot)
    if (!shot && plate.getBoundingClientRect().top < 55)
      plate.scrollIntoView({ block: 'center' })
    root.querySelector('.gbar span')!.textContent =
      current + 1 + ' / ' + active.length
  }
  function select(colour: string, first = false) {
    options.forEach((b) => {
      b.hidden = b.dataset.option !== colour
      b.setAttribute('aria-pressed', 'false')
    })
    elements(root, '[data-measure]').forEach((r) =>
      r.classList.remove('selected'),
    )
    const choices = options.filter((b) => !b.hidden)
    if (choices.length === 1 && choices[0].matches(':enabled'))
      choices[0].click()
    else purchase?.(colour)
    shades.forEach((b) =>
      b.setAttribute('aria-current', String(b.dataset.shade === colour)),
    )
    active = frames.filter((b) => {
      const shot = parse(b)
      b.hidden = !!shot?.colour && shot.colour !== colour
      return !b.hidden
    })
    const inset = chart.querySelector('img')
    const cover = active[0] && parse(active[0])
    if (inset && cover) inset.src = cover.src.replace(/\d+\.jpg$/, '320.webp')
    frame(
      first
        ? Math.max(
            0,
            active.findIndex((b) => parse(b)?.asset === root.dataset.initial),
          )
        : 0,
    )
  }
  for (const b of frames)
    b.onclick = () => {
      frame(active.indexOf(b))
      if (plate.getBoundingClientRect().top < 55)
        plate.scrollIntoView({ block: 'center' })
    }
  for (const b of elements(root, '[data-step]'))
    b.onclick = () => frame(current + Number(b.dataset.step))
  for (const b of shades)
    b.onclick = (e) => {
      e.preventDefault()
      select(b.dataset.shade!)
      const url = new URL(location.href)
      url.searchParams.delete('frame')
      url.searchParams.set('colour', b.dataset.shade!)
      history.replaceState(history.state, '', url)
    }
  for (const b of options)
    b.onclick = () => {
      pressed(options, b)
      purchase?.(b.dataset.option!, b)
      elements(root, '[data-measure]').forEach((r) =>
        r.classList.toggle('selected', r.dataset.measure === b.dataset.size),
      )
    }
  root.onkeydown = (e) => {
    if (
      !(e.target as Element).closest('.imagePlate, .frameStrip, .gbar') ||
      (e.target as Element).closest('.compare')
    )
      return
    if (e.key === 'ArrowLeft' || e.key === 'ArrowRight') {
      e.preventDefault()
      frame(current + (e.key === 'ArrowRight' ? 1 : -1))
    }
  }
  let start = 0,
    y = 0
  plate.ontouchstart = (e) => {
    start = e.touches[0].clientX
    y = e.touches[0].clientY
  }
  plate.ontouchend = (e) => {
    const dx = e.changedTouches[0].clientX - start
    if (
      !(e.target as Element).closest('.compare') &&
      Math.abs(dx) > 40 &&
      Math.abs(dx) > Math.abs(e.changedTouches[0].clientY - y)
    )
      frame(current + (dx > 0 ? -1 : 1))
  }
  select(root.dataset.colour || '', true)
}
let trigger: HTMLElement | null = null,
  scroll = 0,
  sequence = 0
let closeMenu: (restoreFocus?: boolean) => void = () => {}
const detail = document.querySelector<HTMLElement>('[data-piece-page]')
if (detail) product(detail)
const tools = document.querySelector<HTMLElement>('.tools')
if (tools) {
  tools.hidden = false
  updateTools()
  for (const button of elements(tools, '[data-panel]'))
    button.onclick = () => showPanel(button.dataset.panel!)
  addEventListener('pageshow', updateTools)
  if (location.hash === '#bag') {
    history.replaceState(null, '', location.pathname + location.search)
    showPanel('bag')
  }
  addEventListener('storage', () => {
    updateTools()
    if (drawer.open && history.state?.panel)
      showPanel(history.state.panel, false)
  })
}
function showPanel(name: string, push = true) {
  closeMenu(false)
  const ticket = ++sequence
  if (!drawer.open) {
    trigger = document.activeElement as HTMLElement
    scroll = scrollY
  }
  if (push) {
    const url = drawer.open ? history.state.returnTo : location.href
    const state = { panel: name, returnTo: url }
    if (drawer.open) history.replaceState(state, '', url)
    else history.pushState(state, '', url)
  }
  drawer.setAttribute(
    'aria-label',
    name === 'bag' ? 'Shopping bag' : 'Favourites',
  )
  const content = drawer.querySelector<HTMLElement>('.content')!
  content.textContent = 'Checking the collection…'
  drawer.showModal()
  drawer.scrollTop = 0
  drawer.querySelector<HTMLButtonElement>('.close')!.focus()
  document.body.classList.add('locked')
  void panel(content, name, () => ticket === sequence)
}
async function openPiece(url: string, push: boolean) {
  closeMenu(false)
  const ticket = ++sequence
  try {
    const response = await fetch(url, { credentials: document.body.hasAttribute('data-preview') ? 'same-origin' : 'omit' })
    if (ticket !== sequence) return
    if (!response.ok) throw new Error()
    const content = await response.text()
    if (ticket !== sequence) return
    const template = document.createElement('template')
    template.innerHTML = content
    const article =
      template.content.querySelector<HTMLElement>('[data-piece-page]')
    if (!article) throw new Error()
    drawer.querySelector('.content')!.replaceChildren(article)
    if (push)
      history.pushState({ piece: true, returnTo: location.href }, '', url)
    drawer.setAttribute('aria-label', 'Piece details')
    drawer.showModal()
    drawer.scrollTop = 0
    document.body.classList.add('locked')
    product(article)
  } catch {
    if (ticket === sequence) location.assign(url)
  }
}
document.addEventListener('click', (event) => {
  const a = (event.target as Element).closest<HTMLAnchorElement>(
    'a[data-quick]',
  )
  if (
    !a ||
    event.ctrlKey ||
    event.metaKey ||
    event.shiftKey ||
    event.altKey ||
    event.button !== 0
  )
    return
  event.preventDefault()
  trigger = a
  scroll = scrollY
  void openPiece(a.href, true)
})
drawer.querySelector<HTMLButtonElement>('.close')!.onclick = () =>
  history.back()
drawer.oncancel = (e) => {
  e.preventDefault()
  history.back()
}
window.addEventListener('popstate', () => {
  sequence++
  if (history.state?.piece) {
    void openPiece(location.href, false)
    return
  }
  if (history.state?.panel) {
    showPanel(history.state.panel, false)
    return
  }
  if (!drawer.open) return
  drawer.close()
  drawer.querySelector('.content')!.replaceChildren()
  document.body.classList.remove('locked')
  requestAnimationFrame(() => {
    scrollTo(0, scroll)
    trigger?.focus({ preventScroll: true })
  })
})
const menu = document.getElementById('menu')
const explore = document.getElementById('explore')
const hideMenu = document.getElementById('hideMenu')
if (menu && explore && hideMenu) {
  explore.dataset.enhanced = '1'
  let priorHash = location.hash === '#explore' ? '' : location.hash
  const isMenuOpen = () => explore.classList.contains('open')
  const syncMenu = (open: boolean) => {
    explore.classList.toggle('open', open)
    menu.setAttribute('aria-expanded', String(open))
  }
  const clearExploreHash = () => {
    if (location.hash === '#explore') {
      history.replaceState(
        history.state,
        '',
        location.pathname + location.search + priorHash,
      )
    }
  }
  const openMenu = (moveFocus: boolean) => {
    if (location.hash !== '#explore') priorHash = location.hash
    syncMenu(true)
    if (moveFocus) hideMenu.focus({ preventScroll: true })
  }
  closeMenu = (restoreFocus = false) => {
    if (!isMenuOpen() && location.hash !== '#explore') return
    syncMenu(false)
    clearExploreHash()
    if (restoreFocus) menu.focus({ preventScroll: true })
  }
  syncMenu(location.hash === '#explore')
  menu.addEventListener('click', (e) => {
    if (e.ctrlKey || e.metaKey || e.shiftKey || e.altKey || e.button !== 0)
      return
    e.preventDefault()
    if (isMenuOpen()) closeMenu(true)
    else openMenu(true)
  })
  hideMenu.addEventListener('click', (e) => {
    e.preventDefault()
    closeMenu(true)
  })
  explore.addEventListener('click', (e) => {
    const link = (e.target as Element).closest('a')
    if (link && link !== hideMenu) closeMenu(false)
  })
  document.addEventListener('click', (e) => {
    if (
      isMenuOpen() &&
      !explore.contains(e.target as Node) &&
      !menu.contains(e.target as Node)
    )
      closeMenu(false)
  })
  document.addEventListener('keydown', (e) => {
    if (e.key === 'Escape' && isMenuOpen() && !drawer.open) {
      e.preventDefault()
      closeMenu(true)
    }
  })
  window.addEventListener('hashchange', () => {
    if (location.hash === '#explore') {
      openMenu(true)
    } else {
      priorHash = location.hash
      if (isMenuOpen()) syncMenu(false)
    }
  })
  window.addEventListener('pageshow', (e) => {
    if (e.persisted && location.hash !== '#explore') syncMenu(false)
  })
}
