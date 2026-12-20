<template>
  <!-- A guest wants something that comes with the account: a photo of their own, saving, the
       collection. Over the app, so that the sample is still there when it is closed. -->
  <dialog ref="dialog" class="card panel signup" aria-labelledby="signup-title" @close="account.signUpOpen = false">
    <h2 id="signup-title" class="signup__title">{{ t('Get recipes for your own photo') }}</h2>
    <p class="signup__text">
      {{ t('Free: a 12-colour starter set, sample photos and one photo of your own with all image tools, including your own colours. No credit card needed.') }}
    </p>
    <SignInForm />
    <div class="signup__actions">
      <button class="button button--ghost" type="button" @click="dialog.close()">{{ t('Not now') }}</button>
    </div>
  </dialog>
</template>

<script setup>
import { ref, watch } from 'vue'
import SignInForm from './SignInForm.vue'
import { useAccountStore } from '../stores/account.js'
import { useText } from '../i18n/index.js'

const { t } = useText()
const account = useAccountStore()
const dialog = ref(null)

watch(
  () => account.signUpOpen,
  (open) => {
    if (open && !dialog.value.open) dialog.value.showModal()
    else if (!open && dialog.value.open) dialog.value.close()
  },
)
</script>
