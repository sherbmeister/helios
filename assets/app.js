(() => {
  const biometrics = window.Capacitor?.Plugins?.HeliosBiometrics;
  const appInfo = window.Capacitor?.Plugins?.HeliosAppInfo;
  const receiptScanner = window.Capacitor?.Plugins?.HeliosReceiptScanner;
  const isMobileApp = Boolean(biometrics || appInfo || receiptScanner || window.Capacitor?.getPlatform?.() === 'android');

  const showUpdatePrompt = (installed, available) => {
    const key = `heliosUpdatePrompt:${available.versionCode}`;
    try {
      if (sessionStorage.getItem(key)) return false;
      sessionStorage.setItem(key, '1');
    } catch (error) {
      // If storage is blocked, showing the prompt is still harmless.
    }

    const shell = document.createElement('div');
    shell.className = 'app-update-popup';
    shell.innerHTML = '<div class="app-update-card" role="alertdialog" aria-live="polite"><img src="/assets/heliostracker-logo-ui.png" alt=""><p class="alert-kicker">Update available</p><h2>Helios update available</h2><p class="muted"></p><div class="app-update-actions"><button class="btn btn-primary" type="button" data-update-now>Open Quantum Appstore</button><button class="btn btn-secondary" type="button" data-update-later>Later</button></div></div>';
    const detail = shell.querySelector('.muted');
    if (detail) detail.textContent = `Installed ${installed.versionName || installed.versionCode}. Available ${available.versionName}.`;
    const close = () => shell.remove();
    shell.querySelector('[data-update-later]')?.addEventListener('click', close);
    shell.querySelector('[data-update-now]')?.addEventListener('click', async () => {
      try {
        if (appInfo?.openAppstore) await appInfo.openAppstore();
        else window.location.href = 'intent://appstore.quantumnet.space/#Intent;scheme=https;package=com.myname.mystore;S.browser_fallback_url=https%3A%2F%2Fappstore.quantumnet.space%2F;end';
      } catch (error) {
        window.location.href = 'https://appstore.quantumnet.space/';
      }
      close();
    });
    document.body.appendChild(shell);
    window.setTimeout(() => shell.classList.add('show'), 30);
    return true;
  };

  const checkForAppUpdate = async () => {
    if (!isMobileApp) return;
    try {
      const response = await fetch('https://appstore.quantumnet.space/api/apps.json?t=' + Date.now(), { cache: 'no-store' });
      if (!response.ok) return;
      const catalogue = await response.json();
      const installed = appInfo?.getInfo
        ? await appInfo.getInfo()
        : { packageName: 'com.myname.helios', versionName: 'older app', versionCode: 0 };
      const app = (catalogue.apps || []).find((item) => item.package_name === installed.packageName);
      if (!app || Number(app.version_code) <= Number(installed.versionCode || 0)) return;
      const shown = showUpdatePrompt(installed, { versionName: app.version, versionCode: app.version_code });
      if (shown && appInfo?.notifyUpdateAvailable) {
        try {
          await appInfo.notifyUpdateAvailable({
            id: 99000 + (Number(app.version_code) % 1000),
            title: 'Helios update available',
            body: `Version ${app.version} is ready in Quantum Appstore.`
          });
        } catch (error) {
          // The in-app update prompt remains visible if native notifications are disabled.
        }
      }
    } catch (error) {
      // Update checks should never block the finance workspace.
    }
  };

  checkForAppUpdate();
  document.addEventListener('visibilitychange', () => {
    if (!document.hidden) checkForAppUpdate();
  });
  window.setInterval(checkForAppUpdate, 6 * 60 * 60 * 1000);

  if (isMobileApp) {
    document.querySelectorAll('[data-mobile-app-field]').forEach((field) => {
      field.value = '1';
    });
    document.querySelectorAll('[data-auth-form]').forEach((form) => {
      form.addEventListener('submit', () => {
        try {
          sessionStorage.setItem('heliosMobileUnlocked', String(Date.now()));
        } catch (error) {
          // Session storage is only a convenience; server trust uses the secure token cookie.
        }
      });
    });
  }

  const rememberMobileUnlock = () => {
    try {
      sessionStorage.setItem('heliosMobileUnlocked', String(Date.now()));
    } catch (error) {
      // Non-critical; this just prevents repeated prompts while already using the app.
    }
  };

  const authenticate = async (title, subtitle) => {
    if (!biometrics) throw new Error('Fingerprint unlock is not available in this app version.');
    const availability = await biometrics.isAvailable();
    if (!availability?.available) throw new Error('Fingerprint or device unlock is not available on this device.');
    const result = await biometrics.authenticate({ title, subtitle });
    if (!result?.authenticated) throw new Error('Authentication was not completed.');
    return true;
  };

  const postUnlock = async (url, csrf) => {
    const response = await fetch(url, {
      method: 'POST',
      credentials: 'same-origin',
      headers: { 'Content-Type': 'application/x-www-form-urlencoded;charset=UTF-8' },
      body: new URLSearchParams({ csrf: csrf || '' }),
    });
    const payload = await response.json();
    if (!response.ok || !payload.ok) throw new Error(payload.message || 'Mobile unlock failed.');
    rememberMobileUnlock();
    window.location.href = payload.redirect || '/dashboard';
  };

  const runMobileSessionLock = async () => {
    if (!isMobileApp || !biometrics || !document.body.matches('[data-mobile-session-lock]')) return;
    if (document.hidden || document.querySelector('.mobile-lock-overlay')) return;
    const unlockedAt = Number(sessionStorage.getItem('heliosMobileUnlocked') || '0');
    if (unlockedAt && Date.now() - unlockedAt < 3 * 60 * 1000) {
      rememberMobileUnlock();
      return;
    }
    const overlay = document.createElement('div');
    overlay.className = 'mobile-lock-overlay';
    overlay.innerHTML = '<div class="mobile-lock-card"><img src="/assets/heliostracker-logo-ui.png" alt=""><h2>Unlock Helios</h2><p class="muted">Use fingerprint or device unlock to open the app.</p><button type="button" class="btn btn-primary btn-block biometric-button">Unlock</button><form method="post" action="/logout"><input type="hidden" name="csrf" value=""><button class="btn btn-secondary btn-block" type="submit">Sign out</button></form><p class="muted field-help" data-lock-status></p></div>';
    const button = overlay.querySelector('.biometric-button');
    const status = overlay.querySelector('[data-lock-status]');
    const csrfInput = overlay.querySelector('input[name="csrf"]');
    if (csrfInput) csrfInput.value = document.body.dataset.mobileLockCsrf || '';
    document.body.appendChild(overlay);
    const unlock = async () => {
      button.disabled = true;
      if (status) status.textContent = 'Waiting for fingerprint or device unlock.';
      try {
        await authenticate('Unlock Helios', 'Use fingerprint or device unlock to open the app.');
        rememberMobileUnlock();
        overlay.remove();
      } catch (error) {
        if (status) status.textContent = error.message || 'Fingerprint unlock failed.';
        button.disabled = false;
      }
    };
    button.addEventListener('click', unlock);
    window.setTimeout(unlock, 250);
  };

  runMobileSessionLock();
  window.addEventListener('focus', () => window.setTimeout(runMobileSessionLock, 100));
  window.addEventListener('pageshow', () => window.setTimeout(runMobileSessionLock, 100));
  document.addEventListener('visibilitychange', () => {
    if (!document.hidden) window.setTimeout(runMobileSessionLock, 100);
  });

  document.querySelectorAll('[data-mobile-biometric]').forEach(async (panel) => {
    const button = panel.querySelector('[data-biometric-login]');
    const status = panel.querySelector('[data-biometric-status]');
    if (!button || !biometrics) return;
    try {
      const availability = await biometrics.isAvailable();
      if (!availability?.available) return;
      panel.hidden = false;
    } catch (error) {
      return;
    }
    button.addEventListener('click', async () => {
      button.disabled = true;
      if (status) status.textContent = 'Waiting for fingerprint or device unlock.';
      try {
        await authenticate('Unlock Helios', 'Use fingerprint or device unlock instead of your 2FA code.');
        await postUnlock('/mobile-biometric-login', button.dataset.csrf);
      } catch (error) {
        if (status) status.textContent = error.message || 'Mobile fingerprint login failed.';
        button.disabled = false;
      }
    });
  });

  document.querySelectorAll('[data-mobile-trusted-unlock]').forEach(async (panel) => {
    const button = panel.querySelector('[data-mobile-unlock]');
    const status = panel.querySelector('[data-mobile-unlock-status]');
    if (!button || !biometrics || !isMobileApp) return;
    try {
      const availability = await biometrics.isAvailable();
      if (!availability?.available) return;
      panel.hidden = false;
    } catch (error) {
      return;
    }
    const unlock = async () => {
      button.disabled = true;
      if (status) status.textContent = 'Waiting for fingerprint or device unlock.';
      try {
        await authenticate('Unlock Helios', 'Use fingerprint or device unlock instead of signing in again.');
        await postUnlock('/mobile-unlock', button.dataset.csrf);
      } catch (error) {
        if (status) status.textContent = error.message || 'Mobile unlock failed.';
        button.disabled = false;
      }
    };
    button.addEventListener('click', unlock);
    window.setTimeout(unlock, 350);
  });

  document.querySelectorAll('.table-scroll table').forEach((table) => {
    const labels = Array.from(table.querySelectorAll('thead th'), (cell) => cell.textContent.trim());
    table.querySelectorAll('tbody tr').forEach((row) => {
      row.querySelectorAll('td').forEach((cell, index) => {
        if (labels[index]) cell.dataset.label = labels[index];
      });
    });
  });

  const parseReceiptText = (text) => {
    const lines = String(text || '')
      .split(/\r?\n/)
      .map((line) => line.replace(/\s+/g, ' ').trim())
      .filter((line) => line.length >= 2);
    const noisy = /\b(vat|tax|subtotal|sub total|change|cash|card|visa|mastercard|auth|approved|balance|invoice|receipt|tel|phone|date|time|qty|total items?)\b/i;
    const amountPattern = /(?:£|gbp)?\s*([0-9]{1,5}[.,][0-9]{2})\b/gi;
    const hasAmount = (line) => /(?:£|gbp)?\s*[0-9]{1,5}[.,][0-9]{2}\b/i.test(line);
    const amounts = [];
    const itemLines = [];

    lines.forEach((line) => {
      const matches = [...line.matchAll(amountPattern)].map((match) => Number(match[1].replace(',', '.'))).filter(Number.isFinite);
      if (!matches.length) return;
      const highest = Math.max(...matches);
      const lower = line.toLowerCase();
      amounts.push({ line, amount: highest, keyword: /\b(total|amount due|balance due|to pay|grand total)\b/i.test(line), weak: /\b(subtotal|sub total|change|cash|card|visa|mastercard|vat|tax)\b/i.test(line) });
      if (/[a-z]/i.test(line) && !noisy.test(lower)) {
        const label = line.replace(amountPattern, '').replace(/[^\p{L}\p{N} .,'&/@+-]/gu, '').trim();
        if (label.length >= 2) itemLines.push(`${label} - ${highest.toFixed(2)}`);
      }
    });

    const totalCandidates = amounts.filter((entry) => entry.keyword && !entry.weak);
    const total = (totalCandidates.length ? totalCandidates : amounts).sort((a, b) => b.amount - a.amount)[0]?.amount || null;
    const vendor = lines.find((line) => /[a-z]{2}/i.test(line) && !noisy.test(line) && !hasAmount(line) && line.length <= 70) || '';
    return {
      vendor: vendor.replace(/[^\p{L}\p{N} .,'&/@+-]/gu, '').trim(),
      total,
      items: itemLines.slice(0, 18),
      raw: lines.slice(0, 80).join('\n'),
    };
  };

  document.querySelectorAll('[data-receipt-scan]').forEach((button) => {
    const form = button.closest('[data-expense-form]');
    const status = form?.querySelector('[data-receipt-scan-status]');
    const captured = form?.querySelector('[data-captured-receipt]');
    if (!form || !status || !captured || !receiptScanner || !isMobileApp) {
      button.hidden = true;
      return;
    }
    const setStatus = (message, type = 'info') => {
      status.hidden = !message;
      status.textContent = message;
      status.dataset.type = type;
    };
    button.addEventListener('click', async () => {
      button.disabled = true;
      setStatus('Opening camera...');
      try {
        const result = await receiptScanner.scanReceipt();
        const parsed = parseReceiptText(result?.text || '');
        if (result?.imageDataUrl) captured.value = result.imageDataUrl;
        if (parsed.vendor) form.elements.merchant.value = parsed.vendor.slice(0, 140);
        if (parsed.total) form.elements.amount.value = parsed.total.toFixed(2);
        const notes = [];
        if (parsed.items.length) notes.push(`Receipt items:\n${parsed.items.join('\n')}`);
        if (parsed.raw) notes.push(`OCR text:\n${parsed.raw}`);
        if (notes.length) form.elements.notes.value = notes.join('\n\n').slice(0, 2000);
        setStatus(parsed.total || parsed.vendor ? 'Receipt scanned. Check the filled details, then save.' : 'Receipt captured, but I could not confidently read the total. Check the notes before saving.', parsed.total || parsed.vendor ? 'success' : 'warning');
      } catch (error) {
        setStatus(error.message || 'Receipt scan failed.', 'error');
      } finally {
        button.disabled = false;
      }
    });
  });

  const sidebar = document.querySelector('#sidebar');
  const setMenu = (open) => {
    sidebar?.classList.toggle('open', open);
    document.body.classList.toggle('menu-open', open);
    document.querySelector('.mobile-menu')?.setAttribute('aria-expanded', open ? 'true' : 'false');
  };
  document.querySelectorAll('[data-menu]').forEach((button) => button.addEventListener('click', () => setMenu(!sidebar?.classList.contains('open'))));
  sidebar?.querySelectorAll('nav a').forEach((link) => link.addEventListener('click', () => setMenu(false)));
  document.addEventListener('keydown', (event) => {
    if (event.key === 'Escape') setMenu(false);
  });

  document.querySelectorAll('[data-dismiss]').forEach((button) => {
    button.addEventListener('click', () => button.closest('.flash')?.remove());
  });

  document.querySelectorAll('form[data-confirm]').forEach((form) => {
    form.addEventListener('submit', (event) => {
      if (!window.confirm(form.dataset.confirm || 'Are you sure?')) event.preventDefault();
    });
  });

  document.querySelectorAll('.upload-zone input[type="file"]').forEach((input) => {
    input.addEventListener('change', () => {
      const zone = input.closest('.upload-zone');
      const title = zone?.querySelector('strong');
      if (input.files?.length && title) {
        title.textContent = input.files[0].name;
        zone.classList.add('has-file');
      }
    });
  });

  const privateValues = [...document.querySelectorAll('[data-private-value]')];
  privateValues.forEach((value) => {
    value.addEventListener('click', (event) => {
      event.preventDefault();
      event.stopPropagation();
      if (value.classList.contains('revealed')) return;
      value.classList.add('revealed');
      value.removeAttribute('title');
      value.setAttribute('aria-label', 'Financial value revealed');
      value.blur();
    });
  });

  if (privateValues.length >= 2) {
    const topbar = document.querySelector('.topbar');
    const spacer = topbar?.querySelector('.topbar-spacer');
    if (topbar && spacer) {
      let privacyOn = true;
      const toggle = document.createElement('button');
      toggle.type = 'button';
      toggle.className = 'btn btn-secondary btn-sm privacy-toggle';
      toggle.setAttribute('aria-pressed', 'true');
      toggle.textContent = 'Privacy On';
      toggle.addEventListener('click', () => {
        privacyOn = !privacyOn;
        privateValues.forEach((value) => {
          value.classList.toggle('revealed', !privacyOn);
          value.setAttribute('aria-label', privacyOn ? 'Reveal hidden financial value' : 'Financial value revealed');
          if (privacyOn) value.setAttribute('title', 'Click to reveal');
          else value.removeAttribute('title');
        });
        toggle.textContent = privacyOn ? 'Privacy On' : 'Privacy Off';
        toggle.setAttribute('aria-pressed', privacyOn ? 'true' : 'false');
      });
      spacer.insertAdjacentElement('afterend', toggle);
    }
  }
})();
