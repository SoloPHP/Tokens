import { readFileSync } from 'node:fs'
import { defineConfig } from 'vitepress'

const description = 'Tokens for reset links, invitations and sessions: random secrets stored only as hashes, in Redis or in memory.'
const changelog = readFileSync(new URL('../../CHANGELOG.md', import.meta.url), 'utf8')
const version = changelog.match(/^## (\d+\.\d+\.\d+) — \d{4}-\d{2}-\d{2}$/m)?.[1]
if (!version) {
  throw new Error('No released version found in CHANGELOG.md')
}
const releaseTag = `v${version}`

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
      { text: releaseTag, link: `https://github.com/SoloPHP/Tokens/releases/tag/${releaseTag}` },
    ],

    sidebar: [
      {
        text: 'Solo Tokens · 2.0',
        items: [
          { text: 'Getting started', link: '/guide/' },
          { text: 'Upgrading from 1.x', link: '/guide/#upgrade' },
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
