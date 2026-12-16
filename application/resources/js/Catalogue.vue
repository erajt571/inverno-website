<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import './catalogue.css'
import PhotoShelf from './desk/PhotoShelf.vue'
import Preview from './desk/Preview.vue'
import Nav from './desk/Nav.vue'

type Draft = {
  name: string
  category: string
  collection: string
  price: string
  description: string
  basis: string
  kind: string
  verified: boolean
  variants: { size: string; colour: string; count: string | null }[]
  gallery: { asset: string; colour: string; alt: string; focus?:string }[]
  chart: { part: string; size: string; label: string; value: string }[]
}
type Source = {
  suggested?: Draft['chart']
  name: string
  issues: string[]
  fields: Record<string, { label: string; value: string; note: string }>
}
type Entry = {
  id: number
  revision: number
  data: Draft
  needs: string[]
  published: number | null
  archived: boolean
  source: Source | null
  library: number[]
  permissions: Record<string, string>
  history: { id: number; revision: number; created_at: string }[]
}
type Candidate = {
  source: string
  status: string
  worksheet: Source
  data: Draft
}
const { products, selected, photos, templates } = defineProps<{
  photos:string[]
  templates:{name:string;basis:string;chart:Draft['chart']}[]
  products: {
    id: number
    name: string
    status: string
    image: string | null
    ready: boolean
    soldOut: boolean
  }[]
  selected: Entry | null
}>()
function reuseChart(e:Event){
  const target=e.target as HTMLSelectElement
  if(!target.value)return
  const chosen=templates[Number(target.value)]
  form.value.chart=chosen.chart.map(row=>({...row}))
  form.value.basis=chosen.basis
  form.value.verified=false
  target.value=''
}
function pickPhoto(asset:string){
  if(form.value.gallery.some(photo=>photo.asset===asset))return
  permissions.value[asset]='approved'
  form.value.gallery.push({asset,colour:'',alt:''})
  form.value.verified=false
}
const blank = (): Draft => ({
  name: '',
  category: '',
  collection: '',
  price: '',
  description: '',
  basis: '',
  kind: 'single',
  verified: false,
  variants: [{ size: '', colour: '', count: null }],
  chart: [],
  gallery: [],
})
const form = ref<Draft>({
  ...blank(),
  ...JSON.parse(JSON.stringify(selected?.data || {})),
})
const adding = ref(false),
  dirty = ref(false),
  busy = ref(false),
  message = ref(''),
  filter = ref('All'),
  search = ref('')
const sheet = ref(''),
  preview = ref<Candidate[]>([]),
  digest = ref(''),
  progress = ref(0),
  rights = ref(false),
  retry = ref<File>()
const permissions = ref<Record<string, string>>({ ...selected?.permissions })
const attested = ref<string[]>([])
const replacing = ref<string>()
const current = computed(() => (adding.value ? null : selected))
const list = computed(() =>
  products.filter(
    (p) =>
      (filter.value === 'All' ||
        p.status === filter.value ||
        (filter.value === 'Sold out' && p.soldOut)) &&
      p.name.toLowerCase().includes(search.value.toLowerCase()),
  ),
)
const key = () =>
  Array.from(crypto.getRandomValues(new Uint8Array(32)), (n) =>
    n.toString(16).padStart(2, '0'),
  ).join('')
const csrf = document.querySelector<HTMLMetaElement>(
  'meta[name="csrf-token"]',
)!.content
let last = '',
  operation = ''
watch(
  form,
  () => {
    dirty.value = true
  },
  { deep: true },
)
watch(sheet, () => {
  preview.value = []
  digest.value = ''
})
window.addEventListener('beforeunload', (event) => {
  if (dirty.value || busy.value) {
    event.preventDefault()
    event.returnValue = true
  }
})
function start(duplicate = false) {
  if (duplicate) {
    form.value.name += ' copy'
    form.value.verified = false
    form.value.variants.forEach((v) => (v.count = null))
  } else form.value = blank()
  adding.value = true
  message.value = ''
  scrollTo(0, 0)
}
function error(status: number) {
  return status === 409
    ? 'This copy has changed. Keep your entries here and open the latest version in another tab.'
    : status === 401 || status === 403 || status === 419
      ? 'Sign in again in another tab, then retry.'
      : status === 413
        ? 'File or storage limit reached. Try a smaller photo.'
        : status === 415
          ? 'Choose a standard JPEG, PNG or WebP photo. HEIC and films need conversion.'
          : status === 422
            ? 'Check required fields, duplicate combinations, measurements, photo size or worksheet layout.'
            : 'Could not save. Check your connection and retry.'
}
async function submit(action: string, edition?: number) {
  if (busy.value) return
  if (
    ['publish', 'restore', 'archive', 'import', 'clear'].includes(action) &&
    !confirm(
      (
        {
          clear:
            'I have checked permission and product accuracy for the selected photographs. Confirm their use in the Inverno shop? This records my confirmation without publishing.',
          publish: 'Publish this saved version?',
          archive: 'Remove this piece from the shop?',
          restore:
            'Replace the draft with this version? The shop stays unchanged.',
          import: 'Apply only new and updated drafts?',
        } as Record<string, string>
      )[action],
    )
  )
    return
  if (action === 'save') {
    const variants = form.value.variants.map((v) =>
      JSON.stringify([v.size || '', v.colour || '']).toLowerCase(),
    )
    if (new Set(variants).size !== variants.length) {
      message.value = 'Each size and colour combination needs just one row.'
      return
    }
    if (
      form.value.chart.some(
        (r) =>
          r.value &&
          !/^\d{1,3}(\.\d{1,3})?([-–]\d{1,3}(\.\d{1,3})?)?$/.test(r.value),
      )
    ) {
      message.value = 'Use inches such as 34, 34.5 or 34–36.'
      return
    }
  }
  busy.value = true
  message.value = ''
  const worksheet = ['review', 'import'].includes(action)
  const body = JSON.stringify(
    worksheet
      ? {
          text: sheet.value,
          folders: !sheet.value,
          digest: action === 'import' ? digest.value : undefined,
        }
      : {
          id: current.value?.id || 0,
          revision: current.value?.revision || 0,
          action,
          photos: action === 'clear' ? attested.value : undefined,
          confirmed: action === 'clear' ? true : undefined,
          edition,
          data: action === 'save' ? form.value : undefined,
        },
  )
  if (last !== body) {
    operation = key()
    last = body
  }
  try {
    const response = await fetch(worksheet ? '/worksheet' : '/website', {
      method: 'POST',
      body,
      headers: {
        'Content-Type': 'application/json',
        'X-CSRF-TOKEN': csrf,
        'X-Operation': operation,
        Accept: 'application/json',
      },
    })
    if (!response.ok) {
      message.value = action==='archive'&&response.status===409 ? 'Check for a newer version or remove this piece from published collections, looks and campaigns first.' : error(response.status)
      busy.value = false
      return
    }
    const result = await response.json()
    busy.value = false
    if (action === 'review') {
      preview.value = result.preview
      digest.value = result.digest
      return
    }
    dirty.value = false
    location.assign(result.id ? '/website/' + result.id : '/website')
  } catch {
    message.value = error(0)
    busy.value = false
  }
}
let photoKey = ''
function upload(file?: File, target?: string) {
  if (!file || busy.value || !rights.value) return
  if (file.size > 8388608) {
    message.value = error(413)
    return
  }
  if (file !== retry.value) {
    photoKey = key()
    replacing.value = target
  }
  retry.value = file
  busy.value = true
  message.value = ''
  progress.value = 0
  const xhr = new XMLHttpRequest()
  xhr.open('POST', '/photos')
  xhr.timeout = 90000
  xhr.setRequestHeader('X-CSRF-TOKEN', csrf)
  xhr.setRequestHeader('X-Rights', 'confirmed')
  xhr.setRequestHeader('X-Operation', photoKey)
  xhr.upload.onprogress = (e) => {
    if (e.lengthComputable)
      progress.value = Math.round((100 * e.loaded) / e.total)
  }
  xhr.onloadend = () => {
    busy.value = false
    if (xhr.status !== 200) {
      message.value = error(xhr.status)
      return
    }
    const result = JSON.parse(xhr.responseText)
    const asset = result.asset
    permissions.value[asset] = result.rights
    const index = form.value.gallery.findIndex(
      (p) => p.asset === replacing.value,
    )
    if (form.value.gallery.some((p) => p.asset === asset))
      message.value = 'This photo is already in the gallery.'
    else if (replacing.value && index < 0)
      message.value = 'The original was removed. Add the new photo again.'
    else {
      const next = {
        asset,
        colour: form.value.gallery[index]?.colour || '',
        alt: '',
      }
      if (index < 0) form.value.gallery.push(next)
      else form.value.gallery.splice(index, 1, next)
      form.value.verified = false
    }
    replacing.value = undefined
    retry.value = undefined
  }
  xhr.send(file)
}
const transferred = ref(0)
async function restorePhotos() {
  const record = current.value
  if (!record || busy.value) return
  busy.value = true
  message.value = ''
  try {
    for (const ref of record.library.slice(transferred.value)) {
      const response = await fetch('/library', {
        method: 'POST',
        headers: {
          'Content-Type': 'application/json',
          'X-CSRF-TOKEN': csrf,
          'X-Operation': key(),
        },
        body: JSON.stringify({ id: record.id, revision: record.revision, ref }),
      })
      if (!response.ok) {
        message.value = error(response.status)
        return
      }
      const result = await response.json()
      const asset = result.asset
      permissions.value[asset] = result.rights
      if (!form.value.gallery.some((p) => p.asset === asset))
        form.value.gallery.push({ asset, colour: '', alt: '' })
      transferred.value++
    }
  } catch {
    message.value = error(0)
  } finally {
    busy.value = false
  }
}
function move(i: number, offset: number) {
  const items = form.value.gallery
  items.splice(i + offset, 0, ...items.splice(i, 1))
}
function useCheckedChart() {
  const rows = current.value?.source?.suggested
  if (!rows || form.value.chart.length) return
  form.value.chart = rows.map((row) => ({ ...row }))
  form.value.verified = false
}
function addRow() {
  const prev = form.value.chart.at(-1)
  form.value.chart.push({
    part: prev?.part || '',
    size: prev?.size || '',
    label: '',
    value: '',
  })
}
</script>

<template>
  <div class="shell">
    <Nav active="website"/>
    <main>
      <header>
        <a href="/website">All products</a><a href="/content">Storefront &amp; pages ↗</a>
      </header>
      <div class="content">
        <p v-if="message" role="alert">{{ message }}</p>
        <template v-if="!selected && !adding">
          <div class="heading">
            <div>
              <small>Website</small>
              <h1>Products</h1>
              <p>
                {{ products.filter((p) => p.ready).length }} of
                {{ products.length }} ready for publication
              </p>
            </div>
            <button class="primary" @click="start()">Add new product</button>
          </div>
          <details class="card" :open="!products.length">
            <summary>Set up your catalogue</summary>
            <p>
              Start with one piece or bring in your worksheet. You can save a
              draft and finish later. No stock will be added.
            </p>
            <label
              >Paste Product Catalogue columns A–C from row 1 through
              214<textarea v-model="sheet" :disabled="busy" />
            </label>
            <button :disabled="busy" @click="submit('review')">
              {{
                sheet ? 'Review worksheet' : 'Start with Crochet and Crewneck'
              }}
            </button>
            <details v-for="item in preview" :key="item.source">
              <summary>{{ item.worksheet.name }} · {{ item.status }}</summary>
              <p>
                Suggested · {{ item.data.kind || 'Type to check' }} ·
                {{ item.data.chart.length }} measurements ·
                {{ item.data.basis || 'Basis to check' }}
              </p>
              <p>{{ item.data.description }}</p>
              <p v-for="issue in item.worksheet.issues">{{ issue }}</p>
              <p v-for="(cell, refName) in item.worksheet.fields">
                {{ refName }} · {{ cell.label }} — {{ cell.value || 'Unknown' }}
              </p>
              <p v-for="v in item.data.variants">
                {{ v.colour }} {{ v.size }} · suggested
                {{ v.count ?? 'unknown' }}
              </p>
            </details>
            <button
              v-if="digest"
              class="primary"
              :disabled="busy"
              @click="submit('import')"
            >
              Import drafts
            </button>
          </details>
          <div class="pair">
            <label
              >Find a product<input type="search" v-model="search"
            /></label>
            <label
              >Show<select v-model="filter">
                <option
                  v-for="f in [
                    'All',
                    'Draft',
                    'Ready',
                    'Published',
                    'Archived',
                    'Sold out',
                  ]"
                >
                  {{ f }}
                </option>
              </select></label
            >
          </div>
          <div class="card">
            <a
              class="piece"
              v-for="p in list"
              :key="p.id"
              :href="'/website/' + p.id"
            >
              <img
                v-if="p.image"
                :src="'/photos/' + p.image + '/320.webp'"
                alt=""
              /><span
                >{{ p.name
                }}<small
                  >{{ p.status }}{{ p.soldOut ? ' · Sold out' : '' }}</small
                ></span
              ><b>›</b></a
            >
            <p v-if="!list.length">
              {{
                products.length
                  ? 'No matching pieces.'
                  : 'Add your first piece to begin.'
              }}
            </p>
          </div>
        </template>
        <form v-else @submit.prevent="submit('save')">
          <small>Website / Products</small>
          <h1>{{ current?.data.name || 'New product' }}</h1>
          <fieldset :disabled="busy">
            <details v-if="current?.source" class="card" open>
              <summary>From your worksheet</summary>
              <p v-for="note in current.source.issues">{{ note }}</p>
              <details>
                <summary>Review original entries</summary>
                <p v-for="(cell, refName) in current.source.fields">
                  {{ refName }} · {{ cell.label }} —
                  {{ cell.value || 'Unknown' }} {{ cell.note }}
                </p>
              </details>
            </details>
            <section class="card">
              <h2>Details</h2>
              <label
                >Product name<input
                  v-model.trim="form.name"
                  maxlength="100"
                  required
              /></label>
              <div class="pair">
                <label
                  >Type<select v-model="form.kind">
                    <option :value="null">Choose type</option>
                    <option value="single">Single</option>
                    <option value="set">Packed set</option>
                  </select></label
                >
                <label
                  >Price (৳)<input
                    inputmode="decimal"
                    v-model="form.price"
                    pattern="[0-9]{1,9}(\.[0-9]{1,2})?"
                    title="Use taka with up to two decimal places"
                /></label>
              </div>
              <label
                >Category<input v-model.trim="form.category" maxlength="50"
              /></label>
              <label
                >Collection (optional)<input
                  v-model.trim="form.collection"
                  maxlength="50"
              /></label>
              <label
                >Description<textarea
                  v-model.trim="form.description"
                  maxlength="1800"
                />
              </label>
            </section>
            <details class="card" open>
              <summary>Sizes & colours · {{ form.variants.length }}</summary>
              <p>
                One row per combination you sell. Leave size or colour blank if
                it doesn’t apply. A set counts as one. Proposed counts are notes only.
                Save changes before counting physical stock.
                <a v-if="current?.id" :href="'/stock?product='+current.id">Manage stock ↗</a>
              </p>
              <div class="row" v-for="(v, i) in form.variants">
                <label
                  >Colour<input v-model.trim="v.colour" maxlength="40"
                /></label>
                <label
                  >Size<input v-model.trim="v.size" maxlength="24"
                /></label>
                <label
                  >Proposed<input
                    inputmode="numeric"
                    pattern="[0-9]{1,6}"
                    v-model="v.count"
                /></label>
                <button
                  type="button"
                  :aria-label="'Remove combination ' + (i + 1)"
                  @click="form.variants.splice(i, 1)"
                >
                  ×
                </button>
              </div>
              <button
                type="button"
                @click="
                  form.variants.push({ colour: '', size: '', count: null })
                "
              >
                + Combination
              </button>
            </details>
            <details class="card" open>
              <summary>Photos · {{ form.gallery.length }}</summary>
              <label
                ><input type="checkbox" v-model="rights" /> I have permission to
                use my new uploads.</label
              >
              <template v-if="current?.library.length">
                <p>
                  Review the supplied photographs, describe each one and match
                  its colour. Permission checks apply before publication.
                </p>
                <button
                  type="button"
                  @click="restorePhotos"
                  :disabled="transferred === current.library.length"
                >
                  Bring in supplied photos · {{ transferred }} /
                  {{ current.library.length }}
                </button>
              </template>
              <PhotoShelf label="Choose a library photo" :photos="photos.filter(id=>!form.gallery.some(p=>p.asset===id))" @pick="pickPhoto"/>
              <div
                v-for="(photo, i) in form.gallery"
                :key="photo.asset"
                class="photo"
              >
                <img
                  :src="'/photos/' + photo.asset + '/320.webp'"
                  :alt="photo.alt" :class="photo.focus"
                />
                <div>
                  <b>{{ i === 0 ? 'Cover' : 'Photo ' + (i + 1) }}</b>
                  <p v-if="permissions[photo.asset] === 'approved'">
                    Permission confirmed
                  </p>
                  <template v-else>
                    <p>Permission pending</p>
                    <label v-if="current && !dirty"
                      ><input
                        type="checkbox"
                        :value="photo.asset"
                        v-model="attested"
                      />
                      I verified permission and accuracy</label
                    >
                    <p v-else>Save the draft to confirm permission.</p>
                  </template>
                  <details>
                    <summary>Replace photo</summary>
                    <p>
                      Check permission for new uploads above. The new photo
                      keeps this position and colour. Add a fresh description.
                    </p>
                    <input
                      type="file"
                      :aria-label="'Replace photo ' + (i + 1)"
                      :disabled="!rights"
                      accept="image/jpeg,image/png,image/webp"
                      @change="
                        upload(
                          ($event.target as HTMLInputElement).files?.[0],
                          photo.asset,
                        )
                      "
                    />
                  </details>
                  <label>Keep in view<select :value="photo.focus || 'center'" @change="photo.focus=($event.target as HTMLSelectElement).value">
                    <option v-for="f in ['center','left','right','top','bottom']" :key="f" :value="f">{{f}}</option>
                  </select></label>
                  <label
                    >Show for<select v-model="photo.colour">
                      <option :value="photo.colour == null ? null : ''">
                        All colours
                      </option>
                      <option
                        v-for="colour in new Set(
                          form.variants.map((v) => v.colour).filter(Boolean),
                        )"
                      >
                        {{ colour }}
                      </option>
                    </select></label
                  >
                  <label
                    >Describe this photo<input
                      v-model.trim="photo.alt"
                      maxlength="160"
                  /></label>
                  <button
                    type="button"
                    aria-label="Move earlier"
                    :disabled="!i"
                    @click="move(i, -1)"
                  >
                    ↑
                  </button>
                  <button
                    type="button"
                    aria-label="Move later"
                    :disabled="i === form.gallery.length - 1"
                    @click="move(i, 1)"
                  >
                    ↓
                  </button>
                  <button type="button" @click="form.gallery.splice(i, 1)">
                    Remove
                  </button>
                </div>
              </div>
              <button
                v-if="attested.length && current && !dirty"
                type="button"
                @click="submit('clear')"
              >
                Confirm permission · {{ attested.length }} selected
              </button>
              <label
                >Choose a photo · JPEG, PNG or WebP up to 8 MB<input
                  type="file"
                  :disabled="!rights"
                  accept="image/jpeg,image/png,image/webp"
                  @change="
                    upload(($event.target as HTMLInputElement).files?.[0])
                  "
              /></label>
              <button type="button" v-if="retry" @click="upload(retry)">
                Retry photo
              </button>
            </details>
            <progress
              v-if="retry && busy"
              :value="progress"
              max="100"
              aria-label="Photo upload"
            />
            <details
              class="card"
              :open="
                !!form.chart.length || !!current?.source?.suggested?.length
              "
            >
              <summary>Measurements · inches</summary>
              <label v-if="templates.length&&!form.chart.length">Copy a chart to check for this piece
                <select @change="reuseChart"><option value="">Choose a published product</option>
                  <option v-for="(chart,i) in templates" :key="i" :disabled="!chart.chart.length" :value="i">{{chart.name}}</option>
                </select>
              </label>
              <div
                v-if="current?.source?.suggested?.length && !form.chart.length"
              >
                <p>
                  Check this chart against the correct product before using it.
                  {{ current.source.suggested.length }} values are waiting for
                  review.
                </p>
                <details>
                  <summary>Check suggested measurements</summary>
                  <p v-for="row in current.source.suggested">
                    {{ row.part }} {{ row.size }} · {{ row.label }}
                    {{ row.value }}″
                  </p>
                  <button
                    type="button"
                    @click="useCheckedChart"
                  >
                    I checked this chart · Use values
                  </button>
                </details>
              </div>
              <label
                >Measured on<select v-model="form.basis">
                  <option value="">Choose</option>
                  <option value="garment">Garment</option>
                  <option value="body">Body</option>
                </select></label
              >
              <div v-for="(r, i) in form.chart" class="measure">
                <label v-if="form.kind === 'set'"
                  >Part<input v-model.trim="r.part" placeholder="Top"
                /></label>
                <div class="row">
                  <label
                    >Label<input
                      v-model.trim="r.label"
                      placeholder="Chest" /></label
                  ><label>Size<input v-model.trim="r.size" /></label>
                  <label
                    >Inches<input
                      v-model.trim="r.value"
                      placeholder="36–38" /></label
                  ><button
                    type="button"
                    :aria-label="'Remove measurement ' + (i + 1)"
                    @click="form.chart.splice(i, 1)"
                  >
                    ×
                  </button>
                </div>
              </div>
              <button type="button" @click="addRow">+ Measurement</button>
            </details>
            <section class="card">
              <h2>Ready to show?</h2>
              <label
                ><input type="checkbox" v-model="form.verified" /> I checked the
                facts, actual combinations, chart and photo permissions.</label
              >
              <template v-if="current"
                ><p v-if="dirty">Save to refresh the preview and checks.</p>
                <template v-else>
                  <ul>
                    <li v-for="need in current.needs">{{ need }}</li>
                  </ul>
                  <a
                    :href="'/preview/' + current.id"
                    target="_blank"
                    rel="noopener"
                    >Preview saved draft ↗</a
                  >
                  <Preview :url="'/preview/'+current.id"/>
                  <a v-if="form.gallery.length" :href="'/preview/'+current.id+'/card'" target="_blank" rel="noopener">Preview card &amp; quick view ↗</a>
                  <button
                    type="button"
                    class="primary"
                    :disabled="!!current.needs.length"
                    @click="submit('publish')"
                  >
                    Publish
                  </button>
                  <details>
                    <summary>History & other actions</summary>
                    <button type="button" @click="start(true)">
                      Duplicate without counts
                    </button>
                    <button
                      type="button"
                      v-if="!current.archived"
                      @click="submit('archive')"
                    >
                      Archive
                    </button>
                    <p v-for="version in current.history">
                      {{ version.created_at }} UTC
                      <button
                        type="button"
                        @click="submit('restore', version.id)"
                      >
                        Restore as draft
                      </button>
                    </p>
                  </details>
                </template></template
              >
            </section>
            <div class="save">
              <button class="primary" type="submit">
                {{ busy ? 'Working…' : 'Save draft' }}
              </button>
            </div>
          </fieldset>
        </form>
      </div>
    </main>
  </div>
</template>
