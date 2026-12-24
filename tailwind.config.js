module.exports = {
  content: [
    './templates/**/*.html.twig',
    './src/**/*.php',
  ],
  // Built from flash message types in base.html.twig.
  safelist: ['notice-success', 'notice-warning', 'notice-error'],
  theme: {
    extend: {
      colors: {
        'r2as-primary': '#2a1c69',
        'r2as-secondary': '#4a3c89',
      },
    },
  },
}
