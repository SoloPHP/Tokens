import { defineConfig } from 'vitepress'

const description = 'Tokens for reset links, invitations and sessions: random secrets stored only as hashes, in Redis or in memory.'

export default defineConfig({
  title: 'Solo Tokens',
  description,
  base: '/Tokens/',

  head: [
    ['link', { rel: 'icon', type: 'image/svg+xml', href: '/Tokens/logo.svg' }],
    ['meta', { name: 'theme-color', content: '#10b981' }],
    ['meta', { property: 'og:type', content: 'website' }],
    ['meta', { property: 'og:title', content: 'Solo Tokens' }],
    ['meta', { property: 'og:description', content: description }],
  ],

  themeConfig: {
    logo: '/logo.svg',

    nav: [
      { text: 'Guide', link: '/guide/' },
      { text: 'API', link: '/guide/api' },
      { text: 'Details', link: '/guide/details' },
      { text: 'v1.0.0', link: 'https://github.com/SoloPHP/Tokens/releases' },
    ],

    sidebar: [
      {
        text: 'Solo Tokens · 1.0',
        items: [
          { text: 'Getting started', link: '/guide/' },
          { text: 'API reference', link: '/guide/api' },
          { text: 'Behavior in detail', link: '/guide/details' },
        ],
      },
    ],

    socialLinks: [
      { icon: 'github', link: 'https://github.com/SoloPHP/Tokens' },
    ],

    footer: {
      message: 'MIT licensed.',
      copyright: 'Copyright © 2026 SoloPHP',
    },

    editLink: {
      pattern: 'https://github.com/SoloPHP/Tokens/edit/main/docs/:path',
      text: 'Edit this page on GitHub',
    },

    search: {
      provider: 'local',
    },
  },
})
