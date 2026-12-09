// Appliqué avant l'affichage : évite l'éclair de la mauvaise apparence.
// « light » ou « dark » si la personne a choisi, sinon le réglage de l'iPhone.
(function () {
  var stored = null;
  try { stored = localStorage.getItem('bb.theme'); } catch (e) { /* stockage bloqué */ }
  var dark = stored ? stored === 'dark' : window.matchMedia('(prefers-color-scheme: dark)').matches;
  document.documentElement.dataset.theme = dark ? 'dark' : 'light';
})();
