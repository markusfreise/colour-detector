<template>
  <!-- Signing in and signing up are the same: a provider, or a link by e-mail, which makes the
       account when there is none. On the first screen (AccountGate.vue) and, for a guest, over the
       app (SignUpDialog.vue). -->
  <div class="signin">
    <template v-if="account.sentTo">
      <p v-if="account.testLink" class="signin__text">
        {{ t('Local test, no mail sent. The sign-in link for') }} <strong>{{ account.sentTo }}</strong>:
        <a :href="account.testLink">{{ account.testLink }}</a>
      </p>
      <p v-else class="signin__text">
        {{ t('A sign-in link is on its way to') }} <strong>{{ account.sentTo }}</strong>{{ t('. Open it on this device; it works for 15 minutes.') }}
      </p>
      <div class="signin__actions">
        <button class="button" type="button" @click="account.sentTo = ''">{{ t('Use different address') }}</button>
      </div>
    </template>

    <template v-else>
      <div v-if="buttons.length" class="signin__providers">
        <button v-for="p in buttons" :key="p.id" class="button signin__provider" type="button" @click="account.signInWith(p.id)">
          <span v-if="p.id !== 'meta'" :class="['signin__mark', `signin__mark--${p.id}`]" aria-hidden="true"></span>
          {{ t('Continue with {name}', { name: p.name }) }}
        </button>
        <p class="signin__or">{{ t('Or sign in via e-mail') }}</p>
      </div>
      <form class="signin__form" @submit.prevent="account.sendLink(email, code)">
        <input v-model.trim="email" class="input signin__email" type="email" required autocomplete="email" :aria-label="t('Your e-mail address')" :placeholder="t('Your e-mail address')" />
        <!-- Optional: a code unlocks everything for good. Few have one, so it is asked for on request. -->
        <label v-if="withCode" class="field">
          <span class="field__label">{{ t('Invitation code (optional)') }}</span>
          <input v-model.trim="code" class="input" type="text" autocomplete="off" autocapitalize="characters" spellcheck="false" />
        </label>
        <button class="button button--secondary signin__submit" type="submit" :disabled="account.busy">{{ t('Email me the link') }}</button>
        <p class="signin__note">{{ t('The same link opens or creates your account, with no password needed.') }}</p>
        <button v-if="account.invitation && !withCode" class="signin__link" type="button" @click="withCode = true">{{ t('I have an invitation code') }}</button>
      </form>
    </template>

    <p v-if="account.error" class="signin__error" role="alert">{{ account.error }}</p>
  </div>
</template>

<script setup>
import { computed, ref } from 'vue'
import { useAccountStore } from '../stores/account.js'
import { useText } from '../i18n/index.js'

const { t } = useText()
const account = useAccountStore()
const email = ref('')
const code = ref('')
const withCode = ref(false)

const NAMES = { google: 'Google', apple: 'Apple', meta: 'Facebook' }
// The providers the server has keys for, in a fixed order.
const buttons = computed(() => ['google', 'apple', 'meta'].filter((id) => account.providers.includes(id)).map((id) => ({ id, name: NAMES[id] })))
</script>
