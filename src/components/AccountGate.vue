<template>
  <main class="gate">
    <!-- Behind it the app at work: the watercolour as numbered areas mixed from three paints, then
         the samples in turn; the recipe of a colour follows the pointer. Each photo fades in over
         the last rendering, then gives way to its own. Until the first rendering is there, the
         watercolour itself pulses: the picture, and the same one turned almost upside down and
         multiplied onto it. -->
    <div class="gate__backdrop" aria-hidden="true">
      <img class="gate__layer" :src="background" alt="" />
      <img class="gate__layer gate__layer--turned" :src="background" alt="" />
      <PaintingCanvas v-if="showing" class="gate__map" :class="{ 'gate__map--shown': mapShown }" backdrop />
      <!-- Always in the page, so that every photo fades in, the first one too. -->
      <img class="gate__photo" :class="{ 'gate__photo--shown': photoShown }" :src="photo ?? undefined" alt="" />
    </div>
    <section class="card panel gate__card" :class="{ 'gate__card--sent': sent }" aria-labelledby="gate-title">
      <!-- The language, before anything else is read. Each under its own name. -->
      <div class="gate__languages" role="group" :aria-label="t('Language')">
        <button
          v-for="language in ['en', 'de']"
          :key="language"
          class="gate__language"
          :class="{ 'gate__language--active': preferences.locale === language }"
          type="button"
          :lang="language"
          :aria-pressed="preferences.locale === language"
          :title="language === 'de' ? 'Deutsch' : 'English'"
          @click="preferences.set({ language })"
        >
          {{ language.toUpperCase() }}
        </button>
      </div>

      <div class="gate__main">
        <!-- The logo in the colour of the text, so it reads in light and dark. -->
        <span class="gate__logo" role="img" :aria-label="APP_NAME" v-html="logo"></span>
        <p v-if="account.notice" class="gate__notice" :class="{ 'gate__notice--error': account.notice.kind === 'error' }">
          {{ account.notice.text }}
        </p>

        <!-- Who was signed in here before most likely still is: not the first screen for a moment. -->
        <p v-if="!account.loaded && account.returning" id="gate-title" class="gate__text">{{ t('One moment…') }}</p>

        <!-- Signed in: the two statements the app needs before it opens. -->
        <template v-else-if="account.user">
          <h1 id="gate-title" class="gate__title gate__title--small">{{ t('Signed in as') }} {{ account.user.email }}</h1>
          <label class="checkbox gate__check">
            <input v-model="privacy" type="checkbox" />
            <span>
              {{ t('I have read the') }} <a :href="legalPage('privacy')" target="_blank" rel="noopener">{{ t('privacy policy') }}</a> {{ t('and the') }}
              <a :href="legalPage('terms')" target="_blank" rel="noopener">{{ t('terms') }}</a> {{ t('and agree to them.') }}
            </span>
          </label>
          <label class="checkbox gate__check">
            <input v-model="local" type="checkbox" />
            <span>
              {{
                t(
                  "I understand that my pictures, paint boxes and collection are stored only in this browser on this device and not in the cloud. They are not part of my account, and they are gone if I clear the browser's data.",
                )
              }}
            </span>
          </label>
          <div class="gate__actions">
            <button class="button button--secondary" type="button" :disabled="!privacy || !local || account.busy" @click="account.agree()">{{ t('Continue') }}</button>
            <button class="button button--ghost" type="button" :disabled="account.busy" @click="account.signOut()">{{ t('Sign out') }}</button>
          </div>
          <p v-if="account.error" class="gate__error" role="alert">{{ account.error }}</p>
        </template>

        <!-- The form: to sign in, or to sign up for a photo of one's own. -->
        <template v-else-if="account.signInAt">
          <h1 id="gate-title" class="gate__title gate__title--small">{{ account.signInAt === 'own' ? t('Get recipes for your own photo') : t('Sign in') }}</h1>
          <p v-if="account.signInAt === 'own' && !account.sentTo" class="gate__text">
            {{ t('Free: a 12-colour starter set, sample photos and one photo of your own with all image tools, including your own colours. No credit card needed.') }}
          </p>
          <p v-if="!account.loaded" class="gate__text">{{ t('One moment…') }}</p>
          <SignInForm v-else />
          <button v-if="!account.sentTo" class="gate__link gate__back" type="button" @click="account.showForm(null)">{{ t('Back') }}</button>
        </template>

        <!-- What it is for, the way there in four steps, and a sample without an account. -->
        <template v-else>
          <h1 id="gate-title" class="gate__title">{{ t('Find watercolour mix recipes for painting from a photo') }}</h1>
          <ol class="gate__steps">
            <li class="gate__step">{{ t('Upload a photo') }}</li>
            <li class="gate__step">{{ t('Choose which colours to use') }}</li>
            <li class="gate__step">{{ t('Adapt settings for best results') }}</li>
            <li class="gate__step">{{ t('Find the colour mix recipes') }}</li>
          </ol>
          <div class="gate__start">
            <button class="button button--secondary gate__cta" type="button" @click="account.tryOut()">{{ t('See a sample recipe') }}</button>
            <button class="button gate__cta" type="button" @click="account.showForm('own')">{{ t('Try my own photo') }}</button>
          </div>
          <p class="gate__reassurance">{{ t('Open samples without an account. Your photo never leaves your device.') }}</p>
          <p class="gate__signin">
            <button class="gate__link" type="button" @click="account.showForm('signin')">{{ t('Sign in') }}</button>
          </p>
          <template v-if="account.error">
            <p class="gate__error" role="alert">{{ account.error }}</p>
            <p class="gate__actions">
              <button class="button button--ghost" type="button" @click="account.refresh()">{{ t('Try again') }}</button>
            </p>
          </template>
        </template>
      </div>

      <!-- The proof: an area of a sample and its recipe, as the app shows them. -->
      <figure v-if="!sent" class="gate__proof">
        <img class="gate__image" :src="proof" width="1040" height="1040" :alt="t('The sample photo Rooftops at dusk as numbered colour areas, and the recipe of one of them')" />
        <figcaption class="gate__caption">{{ t('Which paints to use, how to combine them and how much water.') }}</figcaption>
      </figure>

      <!-- Below both columns, in one row. -->
      <footer class="gate__footer">
        <a :href="legalPage('pricing')">{{ t('Prices') }}</a>
        <a :href="legalPage('manual')">{{ t('Manual') }}</a>
        <a :href="legalPage('about')">{{ t('About') }}</a>
        <a :href="legalPage('privacy')">{{ t('Privacy') }}</a>
        <a :href="legalPage('terms')">{{ t('Terms') }}</a>
        <a :href="legalPage('imprint')">{{ t('Imprint') }}</a>
        <button v-if="consent.available" class="gate__settings" type="button" @click="consent.review()">{{ t('Cookies') }}</button>
        <DebugMenu link />
      </footer>
    </section>
  </main>
</template>

<script setup>
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import { useAccountStore } from '../stores/account.js'
import { useAnalysisStore, SAMPLES } from '../stores/analysis.js'
import { usePaintsStore } from '../stores/paints.js'
import { showcasePaints } from '../data/showcase.js'
import PaintingCanvas from './PaintingCanvas.vue'
import DebugMenu from './DebugMenu.vue'
import SignInForm from './SignInForm.vue'
import { APP_NAME } from '../config.js'
import logoSvg from '../../resources/logo.svg?raw'
import background from '../../resources/background.webp'
import proofEn from '../../resources/howto/proof-en.webp'
import proofDe from '../../resources/howto/proof-de.webp'
import { useConsentStore } from '../stores/consent.js'
import { usePreferencesStore } from '../stores/preferences.js'
import { useText } from '../i18n/index.js'

const { t, legalPage } = useText()
const consent = useConsentStore()
const preferences = usePreferencesStore()
// A screenshot of the app in each language (docs/manual/tools/proof.mjs).
const proof = computed(() => (preferences.locale === 'de' ? proofDe : proofEn))

const account = useAccountStore()
const logo = logoSvg.replace(/fill="black"/g, 'fill="currentColor"')
// Once the link is sent, the card is only the logo, the message and the links at the bottom.
const sent = computed(() => Boolean(account.sentTo && account.signInAt && !account.user))
const privacy = ref(false)
const local = ref(false)

// The showcase: a rendering, a few seconds to look at it, the next photo fading in over it, and
// that photo giving way to its own rendering. It runs while the gate is open for somebody who is
// not signed in or has not agreed yet; signing in ends it, and the app opens its own sample with
// the user's paints (App.vue).
const DWELL = 6000 // a rendering on its own
const FADE = 2500 // as long as the fades in gate.scss
const HOLD = 1240 // the photo fully there, at the least
const analysis = useAnalysisStore()
const paints = usePaintsStore()
const showing = ref(false)
const mapShown = ref(false)
const photo = ref(null)
const photoShown = ref(false)
let running = false
let timer = null

const shuffled = (list) => {
  const copy = [...list]
  for (let i = copy.length - 1; i > 0; i--) {
    const j = Math.floor(Math.random() * (i + 1))
    ;[copy[i], copy[j]] = [copy[j], copy[i]]
  }
  return copy
}
const pause = (ms) => new Promise((resolve) => (timer = setTimeout(resolve, ms)))
// Until what has just changed is on screen.
const painted = () => new Promise((resolve) => requestAnimationFrame(() => requestAnimationFrame(resolve)))
// A photo is shown only once it is loaded, so that it fades in whole.
const ready = (url) => new Promise((resolve) => {
  const img = new Image()
  img.onload = img.onerror = () => resolve()
  img.src = url
})

async function showcase() {
  running = true
  showing.value = true
  paints.startShowcase(showcasePaints)
  analysis.settings.mode = 'mix'
  // The first rendering takes over from the pulsing watercolour.
  await analysis.loadFromSource(background, 'Watercolour', { sample: true, hash: null })
  if (!running) return
  mapShown.value = true
  let previous = background
  while (running) {
    // The samples of the site in an order of their own each round, the watercolour among them again.
    const round = shuffled([{ url: background, name: 'Watercolour' }, ...SAMPLES.filter((s) => !s.local)])
    for (const picture of round) {
      if (picture.url === previous) continue
      await pause(DWELL)
      if (!running) return
      await ready(picture.url)
      photo.value = picture.url
      // The new source has to be in place before the fade starts.
      await painted()
      photoShown.value = true
      // The rendering before stays under the photo until the photo covers it completely; only
      // then is the new one made, and the photo gives way once it is drawn, not before HOLD.
      await pause(FADE)
      if (!running) return
      await Promise.all([pause(HOLD), analysis.loadFromSource(picture.url, picture.name, { sample: true, hash: null }).then(painted)])
      if (!running) return
      photoShown.value = false
      previous = picture.url
    }
  }
}

function stopShowcase() {
  running = false
  clearTimeout(timer)
  if (!paints.showcase) return
  // Its colours name the showcase paints: the picture goes with them.
  analysis.clearPicture()
  paints.endShowcase()
}

// Only once it is known who is there: a signed-in user goes straight to the app.
watch(
  () => account.loaded && !account.ready,
  (gate) => {
    if (gate && !running) showcase()
  },
  { immediate: true },
)
onBeforeUnmount(stopShowcase)
onMounted(() => account.count('visit'))
</script>
