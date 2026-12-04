// Applies the saved theme before the page paints (loaded in <head>).
(function () {
  try {
    var theme = localStorage.getItem('erp-theme');
    if (theme === 'light' || theme === 'dark') {
      document.documentElement.setAttribute('data-theme', theme);
    }
  } catch (e) { /* storage unavailable: follow the system theme */ }
})();
