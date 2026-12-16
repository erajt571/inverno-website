<script setup lang="ts">
import { computed, nextTick, ref, watch } from 'vue'
import Nav from './desk/Nav.vue'
import Arrange from './desk/Arrange.vue'
import SelectPieces from './desk/SelectPieces.vue'
import PhotoShelf from './desk/PhotoShelf.vue'
import Preview from './desk/Preview.vue'
import './catalogue.css'

type Group={key:string; name:string; products:number[]}
type Slot={enabled:boolean; title:string; caption:string; photo:string|null; alt:string; focus:string; products:number[]; film:string|null; poster:string|null; description:string}
type Film={id:string;approved:boolean;decision:number;attempt:number;clip:string|null;status:string;time:string}
const sections={collections:'Collections',looks:'Shop the look'}
const slots={opening:'Opening campaign',feature:'Featured story'}
const pages={about:'About Inverno',contact:'Contact us',help:'Help & FAQs',delivery:'Delivery & payment',exchange:'Returns & exchanges',privacy:'Privacy',terms:'Terms'}
type Site={instagram:string;signoff:string;pages:Record<keyof typeof pages,{en:string;bn:string}>}&Record<keyof typeof slots,Slot>&Record<keyof typeof sections,Group[]>
const props=defineProps<{content:Site;version:number;live:number;products:{id:number;name:string}[];photos:string[];films:Film[];history:{version:number;created_at:string}[]}>()
const draft=ref<Site>(JSON.parse(JSON.stringify(props.content)))
const version=ref(props.version),live=ref(props.live),photos=ref([...props.photos]),films=ref(props.films)
const busy=ref(false),dirty=ref(false),rights=ref(false),approved=ref(false),proof=ref('')
const progress=ref(0),retry=ref<File>(),uploading=ref(false)
const feedback=ref(''),issue=ref(''),notice=ref<HTMLElement>(),reviewPanel=ref<HTMLElement>()
const target=ref('')
const policy=ref<{version:number;inside:number;outside:number}|null>(null)
function incomplete(){
  const content=draft.value
  for(const key of ['collections','looks'] as const){
    const missing=content[key].findIndex(g=>!g.name.trim()||!g.products.length)
    if(missing!==-1)return sections[key]+' · add a name and a published piece to group '+(missing+1)+'.'
  }
  for(const key of ['opening','feature'] as const){
    const slot=content[key]
    if(!slot.enabled)continue
    if(!slot.title.trim()||!slot.photo||!slot.alt.trim()||!slot.products.length)
      return slots[key]+' needs a title, a photo with a description and at least one piece.'
    if(key==='opening'&&(!slot.poster||!slot.description.trim()))
      return 'Choose the opening poster and describe it, even when using a film.'
    if(key==='opening'&&slot.film&&film.value?.status!=='ready')
      return 'Check the opening film status or choose Still poster only.'
    if(key==='opening'&&slot.film&&!film.value?.approved)
      return 'Confirm permission for this film or choose Still poster only.'
  }
  return ''
}
const url=computed(()=>'/content-preview/'+version.value+target.value)
const csrf=document.querySelector<HTMLMetaElement>('meta[name="csrf-token"]')!.content
const key=()=>Array.from(crypto.getRandomValues(new Uint8Array(32)),n=>n.toString(16).padStart(2,'0')).join('')
const film=computed(()=>films.value.find(f=>f.id===draft.value.opening.film))
const status:Record<string,string>={queued:'Waiting to be prepared',processing:'Preparing three sizes',failed:'Could not prepare this film. Retry or choose another clip.',ready:'Ready'}
watch(draft,()=>{
  dirty.value=true
  approved.value=false
  proof.value=''
  feedback.value=''
  issue.value=''
},{deep:true,flush:'sync'})
window.addEventListener('beforeunload',e=>{
  if(dirty.value||busy.value){e.preventDefault();e.returnValue=true}
})
function move(groups:Group[],i:number,delta:number){
  groups.splice(i+delta,0,...groups.splice(i,1))
}
function failure(code:number){
  issue.value=code===409?'This version changed or cannot be used. Open Website in a new tab to check the latest draft.':
    [401,403,419].includes(code)?'Sign in again in another tab, then retry.':
    code===429?'Please wait a minute before retrying.':
    code===413||code===400?'This file or draft is too large. Shorten the text or choose a smaller file.':
    code===415?'Choose a standard JPEG, PNG, WebP, MP4 or MOV file.':
    code===422?'Check the Instagram name and plain text. Each active section needs a title and published pieces. Check photo descriptions, permissions, stock records and film status.':
    'Could not confirm the change. Check your connection and retry.'
  void nextTick(()=>notice.value?.focus())
}
async function send(path:string,body:string,operation:string){
  const response=await fetch(path,{method:'POST',body,headers:{'Content-Type':'application/json','X-CSRF-TOKEN':csrf,'X-Operation':operation,Accept:'application/json'}})
  if(!response.ok)throw response.status
  return response.json()
}
let last='',operation=''
async function change(action:'save'|'restore'|'review'|'publish',edition?:number){
  if(busy.value)return
  if(action==='review'&&incomplete()){
    issue.value=incomplete()
    await nextTick()
    notice.value?.focus()
    return
  }
  if(action==='restore'&&!confirm('Replace the saved draft with this edition? The public website stays unchanged.'))return
  const body=JSON.stringify({action,version:version.value,edition,content:action==='save'?draft.value:undefined,proof:action==='publish'?proof.value:undefined,approved:action==='publish'?approved.value:undefined})
  if(last!==body){last=body;operation=key()}
  busy.value=true
  issue.value=feedback.value=''
  try{
    const result=await send('/content',body,operation)
    last=''
    dirty.value=false
    version.value=result.version
    target.value=''
    if(action==='restore'||action==='publish'){
      busy.value=false
      location.assign('/content?v='+result.version+'#'+(action==='restore'?'restored':'published'))
      return
    }
    if(action==='review'){
      proof.value=result.proof
      policy.value=result.policy
      await nextTick()
      reviewPanel.value?.focus()
    }else{
      feedback.value='Draft saved. The public website is unchanged.'
    }
  }catch(e){failure(Number(e))}
  finally{busy.value=false}
}
const justChanged=new URLSearchParams(location.search).get('v')===String(version.value)&&version.value>0
if(justChanged&&live.value!==version.value&&location.hash==='#restored')feedback.value='Restored to draft. Review it before publishing.'
if(justChanged&&live.value===version.value&&location.hash==='#published')feedback.value='Website published.'
history.replaceState(history.state,'',location.pathname)
async function permission(f:Film){
  if(busy.value||!confirm(f.approved?'Withdraw permission now? Visitors will see the poster instead.':'I have permission to publish this film on the website.'))return
  busy.value=true
  proof.value=''
  approved.value=false
  issue.value=feedback.value=''
  try{
    await send('/films/rights',JSON.stringify({id:f.id,previous:f.decision,approved:!f.approved,confirmed:true}),key())
    await checkFilms()
  }catch(e){failure(Number(e))}
  finally{busy.value=false}
}
async function checkFilms(retryFilm?:Film){
  try{
    if(retryFilm)await send('/films/retry',JSON.stringify({id:retryFilm.id,attempt:retryFilm.attempt}),key())
    const response=await fetch('/films',{headers:{Accept:'application/json'}})
    if(!response.ok)throw response.status
    films.value=await response.json()
    feedback.value='Film status updated.'
  }catch(e){failure(Number(e))}
}
let requestKey=''
function upload(file?:File){
  if(!file||busy.value||!rights.value)return
  const movie=file.type.startsWith('video/')
  if(file.size>(movie?33554432:8388608)){failure(413);return}
  if(retry.value!==file)requestKey=key()
  retry.value=file
  busy.value=uploading.value=true
  progress.value=0
  feedback.value=issue.value=''
  const xhr=new XMLHttpRequest()
  xhr.open('POST',movie?'/films':'/photos')
  xhr.timeout=120000
  xhr.setRequestHeader('X-Operation',requestKey)
  xhr.setRequestHeader('X-CSRF-TOKEN',csrf)
  xhr.setRequestHeader('X-Rights','confirmed')
  xhr.upload.onprogress=e=>{if(e.lengthComputable)progress.value=Math.round(100*e.loaded/e.total)}
  xhr.onloadend=async()=>{
    busy.value=uploading.value=false
    if(xhr.status!==200){failure(xhr.status);return}
    retry.value=undefined
    const data=JSON.parse(xhr.responseText)
    if(movie){
      draft.value.opening.film=data.id
      await checkFilms()
      feedback.value='Film selected for the opening. Check its status before review.'
    }else{
      photos.value=[data.asset,...photos.value.filter(p=>p!==data.asset)]
      feedback.value='Photo ready. Choose it first in the photo library.'
    }
  }
  xhr.send(file)
}
</script>

<template>
  <div class="shell">
    <Nav active="website"/>
    <main>
      <header><strong>Inverno Studio</strong><a href="/website">Products</a></header>
      <div class="content">
        <small>Website · Edition II</small>
        <h1>Storefront</h1>
        <p>{{live?'Published edition '+live:'Original storefront'}} · {{dirty?'Unsaved changes':version!==live?'Private draft '+version:'Up to date'}}</p>
        <p v-if="issue" ref="notice" tabindex="-1" role="alert">{{issue}}</p>
        <fieldset :disabled="busy">
          <details class="card">
            <summary>Store details</summary>
            <label>Instagram username<input v-model.trim="draft.instagram" maxlength="30" autocomplete="off" spellcheck="false"></label>
            <p>Used for contact and help. Enter the name without @.</p>
            <label>Footer note<input v-model="draft.signoff" maxlength="100" placeholder="Optional"></label>
          </details>
          <details v-for="(title,kind) in sections" :key="kind" class="card">
            <summary>{{title}} · {{draft[kind].length}}</summary>
            <p>{{kind==='collections'?'Choose the order of products on a collection page. Its link stays the same when renamed.':'Group pieces on the homepage. Customers choose a size and colour for each piece.'}}</p>
            <section v-for="(group,i) in draft[kind]" :key="group.key" class="group">
              <div class="orderLine"><small>{{kind==='collections'?'Collection':'Look'}} {{i+1}}</small>
              <Arrange :index="i" :total="draft[kind].length" :label="group.name||'group'" @move="move(draft[kind],i,$event)" @remove="draft[kind].splice(i,1)"/></div>
              <label>Name<input v-model="group.name" maxlength="50"></label>
              <SelectPieces v-model="group.products" :products="products" :limit="50"/>
            </section>
            <button v-if="draft[kind].length<12" @click="draft[kind].push({name:'',key:key().slice(0,16),products:[]})">{{kind==='collections'?'Add collection':'Add look'}}</button>
          </details>
          <details class="card">
            <summary>Upload photos &amp; films</summary>
            <p>JPEG, PNG or WebP up to 8 MB. For the opening film choose a 1–20 second MP4 or MOV up to 32 MB. The film will be silent and cropped to portrait.</p>
            <label><input type="checkbox" v-model="rights"> I have permission to use these accurate images or films.</label>
            <label>Choose a file<input type="file" :disabled="!rights" accept="image/jpeg,image/png,image/webp,video/mp4,video/quicktime" @change="upload(($event.target as HTMLInputElement).files?.[0])"></label>
            <progress v-if="uploading" :value="progress" max="100" aria-label="Upload progress"/>
            <button v-if="retry&&!busy" :disabled="!rights" @click="upload(retry)">Retry upload</button>
          </details>
          <details v-for="(title,slot) in slots" :key="slot" class="card">
            <summary>{{title}} · {{draft[slot].enabled?'On':'Off'}}</summary>
            <label><input type="checkbox" v-model="draft[slot].enabled"> {{slot==='opening'?'Use a custom opening':'Show this story'}}</label>
            <p v-if="!draft[slot].enabled">{{slot==='opening'?'Keep the original opening when available.':'Your story stays hidden.'}}</p>
            <template v-if="draft[slot].enabled">
              <label>Title<input v-model="draft[slot].title" maxlength="42"></label>
              <label>Short caption<input v-model="draft[slot].caption" maxlength="90"></label>
              <PhotoShelf label="Choose the main photo" :current="draft[slot].photo" :photos="photos" @pick="draft[slot].photo=$event"/>
              <label>Keep in view<select v-model="draft[slot].focus"><option v-for="f in ['center','left','right','top','bottom']" :key="f" :value="f">{{f}}</option></select></label>
              <div v-if="draft[slot].photo" class="crops">
                <img v-for="ratio in ['phone','wide']" :key="ratio" :class="[ratio,draft[slot].focus]" :src="'/photos/'+draft[slot].photo+'/320.webp'" :alt="ratio+' crop'">
              </div>
              <label>Describe the photo<input v-model="draft[slot].alt" maxlength="160"></label>
              <template v-if="slot==='opening'">
                <PhotoShelf label="Choose the fallback poster" :photos="photos" :current="draft.opening.poster" @pick="draft.opening.poster=$event"/>
                <img v-if="draft.opening.poster" :src="'/photos/'+draft.opening.poster+'/320.webp'" :class="draft.opening.focus" class="poster" alt="Fallback poster">
                <label>Describe the poster and motion<input v-model="draft.opening.description" maxlength="160"></label>
                <label>Film<select v-model="draft.opening.film"><option :value="null">Still poster only</option>
                  <option v-for="f in films" :key="f.id" :value="f.id">{{f.time}} · {{f.status}}</option></select></label>
                <template v-if="film">
                  <p role="status">{{status[film.status]}}</p>
                  <video v-if="film.clip" controls muted playsinline preload="none" :src="'/clips/'+film.clip+'.mp4'" aria-label="Silent opening film"/>
                  <button v-else-if="film.status==='failed'" @click="checkFilms(film)">Retry preparation</button>
                  <button v-else @click="checkFilms()">Check film status</button>
                  <template v-if="film.status==='ready'">
                    <p role="status">{{film.approved?'Permission confirmed. Publish a reviewed draft to show this film.':'Private preview only. Visitors see the poster without permission.'}}</p>
                    <button :disabled="busy" @click="permission(film)">{{film.approved?'Withdraw permission':'Confirm permission to publish'}}</button>
                  </template>
                </template>
              </template>
              <SelectPieces v-model="draft[slot].products" :products="products" :limit="4"/>
            </template>
          </details>
          <details class="card">
            <summary>Help &amp; policy pages</summary>
            <p>Use approved plain text. Leave both fields empty for the original copy. Delivery charges always come from Settings.</p>
            <details v-for="(label,topic) in pages" :key="topic">
              <summary>{{label}}</summary>
              <label>English<textarea v-model="draft.pages[topic].en" maxlength="3200"/></label>
              <label>Bangla<textarea v-model="draft.pages[topic].bn" lang="bn" maxlength="3200"/></label>
            </details>
          </details>
          <details class="card" v-if="history.length">
            <summary>Published history</summary>
            <p>Restore to a private draft. Stock, prices, orders and payments stay as they are.</p>
            <div class="orderLine" v-for="h in history" :key="h.version">
              <span>Edition {{h.version}} · {{h.created_at.slice(0,10)}}</span>
              <button :disabled="dirty" @click="change('restore',h.version)">Restore to draft</button>
            </div>
          </details>
        </fieldset>
        <section class="card" v-if="version&&!dirty" ref="reviewPanel" tabindex="-1">
          <h2>{{proof?'Check before publishing':'Preview'}}</h2>
          <label>Page<select v-model="target">
            <option value="">Homepage</option><option value="/collections">Collections</option>
            <option v-for="g in draft.collections" :key="g.key" :value="'/edits/'+g.key">{{g.name}}</option>
            <option v-for="(title,topic) in pages" :value="'/care/'+topic" :key="topic">{{title}}</option>
          </select></label>
          <Preview :url="url"/>
          <template v-if="proof">
            <p v-if="policy">Current delivery · Tk {{policy.inside/100}} inside Dhaka and Tk {{policy.outside/100}} outside. Page text cannot change these fees.</p>
            <p v-else>Checkout terms are not configured. This publication cannot activate checkout.</p>
            <p>Check each changed page, product and crop. This replaces the public edition.</p>
            <label><input type="checkbox" v-model="approved"> I checked accuracy, rights, disclosures and the approved terms in both languages.</label>
            <button class="primary" :disabled="busy||!approved" @click="change('publish')">Publish website</button>
          </template>
        </section>
        <div class="save" v-if="dirty||busy||feedback||version!==live&&!proof">
          <span role="status">{{feedback || (busy?'Working…':dirty?'Changes stay private until published.':'')}}</span>
          <button v-if="dirty" class="primary" :disabled="busy" @click="change('save')">Save draft</button>
          <button v-else-if="version!==live&&!proof" class="primary" :disabled="busy" @click="change('review')">Review draft</button>
        </div>
      </div>
    </main>
  </div>
</template>
<style scoped>
.group,.orderLine{border-top:1px solid var(--line);padding:12px 0}
:deep(.orderLine){display:flex;flex-wrap:wrap;align-items:center;justify-content:space-between}
.crops{display:grid;grid-template-columns:1fr 2fr;gap:10px;align-items:center}
.wide{aspect-ratio:16/9}
.poster,video{max-width:160px;aspect-ratio:9/16}
.save{flex-wrap:wrap}
.save span{flex:2;min-width:130px}
.save button{min-width:108px}
</style>
