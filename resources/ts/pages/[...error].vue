<script setup lang="ts">
definePage({
  alias: '/pages/misc/not-found/:error(.*)',
  meta: {
    layout: 'blank',
    public: true,
  },
})

const route = useRoute()
</script>

<template>
  <div class="nx-auth">
    <VCard
      flat
      :max-width="460"
      class="nx-auth__card"
    >
      <div class="nx-auth__brand">
        <img
          src="/favicon-next.svg"
          alt=""
        >Nodus
      </div>

      <div class="nx-auth__step">
        Error 404
      </div>
      <h4 class="mb-1">
        This page does not exist
      </h4>
      <p class="text-medium-emphasis mb-5">
        Nothing is at <code class="nx-auth__path">{{ route.path }}</code>. The link may be old, or the address was typed wrong.
      </p>

      <VBtn
        to="/"
        block
      >
        Go to the dashboard
      </VBtn>
    </VCard>
  </div>
</template>
