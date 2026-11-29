/**
 * ReeferON PWA install helper — desktop Chrome/Edge + Android.
 * iOS Safari: shows Add to Home Screen steps (no beforeinstallprompt).
 */
(function () {
  'use strict';

  var deferredPrompt = null;
  var installed = false;

  function isStandalone() {
    return window.matchMedia('(display-mode: standalone)').matches
      || window.navigator.standalone === true
      || document.referrer.indexOf('android-app://') === 0;
  }

  function isIos() {
    var ua = window.navigator.userAgent || '';
    return /iPad|iPhone|iPod/.test(ua) || (navigator.platform === 'MacIntel' && navigator.maxTouchPoints > 1);
  }

  function isSecureContextOk() {
    // localhost / 127.0.0.1 allowed without HTTPS for install testing
    var h = location.hostname;
    return window.isSecureContext || h === 'localhost' || h === '127.0.0.1';
  }

  function setButtonState(btn, state) {
    if (!btn) return;
    btn.disabled = !!state.disabled;
    if (state.label) {
      var labelEl = btn.querySelector('[data-pwa-label]');
      if (labelEl) {
        labelEl.textContent = state.label;
      } else {
        btn.textContent = state.label;
      }
    }
    if (state.title) btn.title = state.title;
    btn.setAttribute('aria-disabled', state.disabled ? 'true' : 'false');
  }

  function refreshButtons() {
    var buttons = document.querySelectorAll('[data-pwa-install]');
    buttons.forEach(function (btn) {
      if (isStandalone() || installed) {
        setButtonState(btn, {
          disabled: true,
          label: btn.getAttribute('data-label-installed') || 'App installed',
          title: 'ReeferON is already installed on this device'
        });
        return;
      }
      if (!isSecureContextOk()) {
        setButtonState(btn, {
          disabled: false,
          label: btn.getAttribute('data-label-default') || 'Download app',
          title: 'Use HTTPS (or localhost) to install. Tap for tips.'
        });
        return;
      }
      if (deferredPrompt) {
        setButtonState(btn, {
          disabled: false,
          label: btn.getAttribute('data-label-default') || 'Download app',
          title: 'Install ReeferON on this device'
        });
        return;
      }
      if (isIos()) {
        setButtonState(btn, {
          disabled: false,
          label: btn.getAttribute('data-label-default') || 'Download app',
          title: 'Add ReeferON to your Home Screen'
        });
        return;
      }
      setButtonState(btn, {
        disabled: false,
        label: btn.getAttribute('data-label-default') || 'Download app',
        title: 'Install when the browser is ready (Chrome / Edge recommended)'
      });
    });
  }

  function showIosHelp() {
    var msg = 'Install on iPhone / iPad:\n\n'
      + '1. Tap the Share button in Safari\n'
      + '2. Scroll and tap “Add to Home Screen”\n'
      + '3. Tap Add\n\n'
      + 'Then open ReeferON from your Home Screen.';
    window.alert(msg);
  }

  function showGenericHelp() {
    var msg = 'Install ReeferON as an app:\n\n'
      + '• Chrome / Edge (desktop or Android): use the Download app button, or browser menu → Install app / Add to Home screen.\n'
      + '• iPhone / iPad (Safari): Share → Add to Home Screen.\n\n'
      + 'For live install prompts, open the site over HTTPS.';
    window.alert(msg);
  }

  async function runInstall(btn) {
    if (isStandalone() || installed) return;

    if (isIos()) {
      showIosHelp();
      return;
    }

    if (deferredPrompt) {
      try {
        deferredPrompt.prompt();
        var choice = await deferredPrompt.userChoice;
        deferredPrompt = null;
        if (choice && choice.outcome === 'accepted') {
          installed = true;
        }
      } catch (e) {
        showGenericHelp();
      }
      refreshButtons();
      return;
    }

    showGenericHelp();
  }

  window.addEventListener('beforeinstallprompt', function (e) {
    e.preventDefault();
    deferredPrompt = e;
    refreshButtons();
  });

  window.addEventListener('appinstalled', function () {
    installed = true;
    deferredPrompt = null;
    refreshButtons();
  });

  document.addEventListener('click', function (e) {
    var btn = e.target && e.target.closest ? e.target.closest('[data-pwa-install]') : null;
    if (!btn) return;
    e.preventDefault();
    runInstall(btn);
  });

  function registerSw() {
    if (!('serviceWorker' in navigator)) return;
    var swUrl = 'sw.js';
    try {
      // Keep SW at app root so scope covers DF application/
      navigator.serviceWorker.register(swUrl, { scope: './' }).catch(function () { /* ignore */ });
    } catch (e) { /* ignore */ }
  }

  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', function () {
      refreshButtons();
      registerSw();
    });
  } else {
    refreshButtons();
    registerSw();
  }
})();
