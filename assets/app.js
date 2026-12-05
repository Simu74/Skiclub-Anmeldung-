// Kleine Helfer. Die App funktioniert auch ohne JavaScript, nur weniger bequem.
(function () {
  // Fahrer-Plätze nur zeigen, wenn "Ich kann fahren" angekreuzt ist
  document.querySelectorAll('[data-toggle]').forEach(function (cb) {
    cb.addEventListener('change', function () {
      var el = document.getElementById(cb.dataset.toggle);
      if (el) el.hidden = !cb.checked;
    });
  });

  // Auswahllisten speichern sofort (Gruppe wechseln, Leiter, Stufe)
  document.querySelectorAll('select[data-autosubmit], input[data-autosubmit]').forEach(function (s) {
    s.addEventListener('change', function () { s.form.submit(); });
  });

  // Anzahl gewählter Kinder auf dem Senden-Knopf zeigen
  document.querySelectorAll('button[data-count-label]').forEach(function (b) {
    var form = b.form;
    function upd() {
      var n = form.querySelectorAll('input[name="' + (b.dataset.countName || 'kids[]') + '"]:checked').length;
      b.textContent = n ? b.dataset.countLabel + ' (' + n + (n === 1 ? ' Kind)' : ' Kinder)') : (b.dataset.countEmpty || 'Niemand kommt: speichern');
    }
    form.addEventListener('change', upd);
    upd();
  });

  // Hinweis-Fenster «Neues Event» als echtes Popup (mit abgedunkeltem Hintergrund)
  document.querySelectorAll('dialog.popup[open]').forEach(function (d) {
    if (typeof d.showModal === 'function') { d.close(); d.showModal(); }
  });

  // Text kopieren und danach WhatsApp-Gruppe öffnen (Einladungslink der Gruppe)
  document.querySelectorAll('[data-copy-open]').forEach(function (a) {
    a.addEventListener('click', function () {
      var el = document.getElementById(a.dataset.copyOpen);
      if (el && navigator.clipboard) navigator.clipboard.writeText(el.value);
    });
  });

  // Anmeldeschluss automatisch aus Datum und Kategorie (wie default_deadline() in PHP), bis er von Hand geändert wird
  var dlForm = document.querySelector('form[data-deadline-rule]');
  if (dlForm) {
    var dDate = dlForm.querySelector('#date'), dCat = dlForm.querySelector('#category_id'), dDl = dlForm.querySelector('#deadline');
    var manual = false;
    if (dDl) dDl.addEventListener('input', function () { manual = true; });
    var pad = function (n) { return (n < 10 ? '0' : '') + n; };
    var calc = function () {
      if (manual || !dDate || !dDl || !dDate.value) return;
      var p = dDate.value.split('-'), d = new Date(+p[0], +p[1] - 1, +p[2]);
      var days = parseInt(dlForm.dataset.deadlineRule, 10);
      var opt = dCat && dCat.options[dCat.selectedIndex];
      var kind = opt ? opt.dataset.kind : '';
      if (days >= 0) d.setDate(d.getDate() - days);
      else if (kind === 'race') { do { d.setDate(d.getDate() - 1); } while (d.getDay() !== 3); }
      else if (d.getDay() === 3) d.setDate(d.getDate() - 1);
      else d.setDate(d.getDate() - 2);
      dDl.value = d.getFullYear() + '-' + pad(d.getMonth() + 1) + '-' + pad(d.getDate()) + 'T20:00';
    };
    if (dDate) dDate.addEventListener('change', calc);
    if (dCat) dCat.addEventListener('change', calc);
  }

  // Kopieren
  document.querySelectorAll('[data-copy]').forEach(function (b) {
    b.addEventListener('click', function () {
      var el = document.getElementById(b.dataset.copy);
      var done = function () { var t = b.textContent; b.textContent = 'Kopiert ✓'; setTimeout(function () { b.textContent = t; }, 1800); };
      var fallback = function () { el.focus(); el.select(); try { document.execCommand('copy'); done(); } catch (e) {} };
      if (navigator.clipboard) navigator.clipboard.writeText(el.value).then(done, fallback); else fallback();
    });
  });

  // Angepassten WhatsApp-Text in den Link übernehmen
  var src = document.querySelector('[data-wa-source]');
  var wa = document.getElementById('waOpen');
  if (src && wa) {
    src.addEventListener('input', function () { wa.href = 'https://wa.me/?text=' + encodeURIComponent(src.value); });
  }

  // Liste filtern (z.B. Familien suchen)
  document.querySelectorAll('input[data-filter]').forEach(function (inp) {
    var items = document.querySelectorAll(inp.dataset.filter);
    inp.addEventListener('input', function () {
      var q = inp.value.trim().toLowerCase();
      items.forEach(function (it) { it.hidden = q !== '' && (it.dataset.search || '').indexOf(q) === -1; });
    });
  });

  // Aufklapp-Eintrag aus dem Link (#f12) öffnen, z.B. nach dem Speichern
  function openHash() {
    var t = location.hash && document.getElementById(location.hash.slice(1));
    if (t) {
      // Ziel und alle umgebenden Aufklapp-Bereiche öffnen (auch «Weitere Events»)
      for (var d = t; d; d = d.parentElement) { if (d.tagName === 'DETAILS') d.open = true; }
      t.scrollIntoView({ block: 'start' });
    }
  }
  openHash();
  window.addEventListener('hashchange', openHash);

  // Drucken
  // Als App vom Home-Bildschirm oder im Browser von WhatsApp, Instagram usw. gibt es
  // kein Druckfenster. Dann statt des Knopfs einen Hinweis zeigen.
  var noPrint = typeof window.print !== 'function' ||
    window.navigator.standalone === true ||
    (window.matchMedia && (window.matchMedia('(display-mode: standalone)').matches ||
      window.matchMedia('(display-mode: fullscreen)').matches)) ||
    /WhatsApp|FBAN|FBAV|Instagram|Line\/|Snapchat|; wv\)/i.test(navigator.userAgent);
  document.querySelectorAll('[data-print]').forEach(function (b) {
    if (noPrint) { b.hidden = true; return; }
    b.addEventListener('click', function () { window.print(); });
  });
  document.querySelectorAll('[data-print-info]').forEach(function (el) {
    el.hidden = !noPrint;
  });

  // Meldung ausblenden
  var toast = document.querySelector('.toast');
  if (toast) setTimeout(function () { toast.classList.add('hide'); }, 2600);
})();

// Formatierungsknöpfe für Freitext (*fett*, _kursiv_, Aufzählung)
(function () {
  document.querySelectorAll('[data-format-for]').forEach(function (bar) {
    var ta = document.getElementById(bar.dataset.formatFor);
    if (!ta) return;
    bar.addEventListener('click', function (ev) {
      var b = ev.target.closest('button');
      if (!b) return;
      var s = ta.selectionStart, en = ta.selectionEnd, v = ta.value, sel = v.slice(s, en);
      if (b.dataset.wrap) {
        var w = b.dataset.wrap, txt = sel || 'Text';
        ta.value = v.slice(0, s) + w + txt + w + v.slice(en);
        ta.setSelectionRange(s + 1, s + 1 + txt.length);
      } else if (b.hasAttribute('data-list')) {
        var start = v.lastIndexOf('\n', s - 1) + 1;
        var block = v.slice(start, en) || '';
        var lines = block.split('\n').map(function (l) { return /^\s*[-•]\s/.test(l) ? l : '- ' + l; });
        ta.value = v.slice(0, start) + lines.join('\n') + v.slice(en);
      }
      ta.focus();
    });
  });

  // Rückmeldung: Stufen-Auswahl nur bei Art «Stufe»
  document.querySelectorAll('select[data-show-skill]').forEach(function (s) {
    var box = document.getElementById(s.dataset.showSkill);
    var upd = function () { if (box) box.hidden = s.value !== 'skill'; };
    s.addEventListener('change', upd);
    upd();
  });
})();

// ---------- Push-Mitteilungen und Zahl auf dem App-Icon
(function () {
  var base = document.body.getAttribute('data-base') || './';
  var hasSW = 'serviceWorker' in navigator;
  var regP = hasSW ? navigator.serviceWorker.register(base + 'sw.js', { scope: base }).catch(function () { return null; }) : Promise.resolve(null);

  // Zahl auf dem Logo = offene, unbeantwortete Events (Elternseite setzt data-open-count)
  var cnt = document.querySelector('[data-open-count]');
  if (cnt && 'setAppBadge' in navigator && (!window.Notification || Notification.permission === 'granted')) {
    var n = parseInt(cnt.getAttribute('data-open-count'), 10) || 0;
    try { (n > 0 ? navigator.setAppBadge(n) : navigator.clearAppBadge()).catch(function () {}); } catch (e) {}
  }

  var cards = document.querySelectorAll('[data-push]');
  if (!cards.length) return;
  var ua = navigator.userAgent;
  var iOS = /iPhone|iPad|iPod/.test(ua) || (/Macintosh/.test(ua) && navigator.maxTouchPoints > 1);
  var standalone = (window.matchMedia && window.matchMedia('(display-mode: standalone)').matches) || navigator.standalone === true;
  var supported = hasSW && 'PushManager' in window && 'Notification' in window;
  var key = null;
  var b64 = function (s) {
    s = s.replace(/-/g, '+').replace(/_/g, '/'); while (s.length % 4) s += '=';
    var raw = atob(s), a = new Uint8Array(raw.length);
    for (var i = 0; i < raw.length; i++) a[i] = raw.charCodeAt(i);
    return a;
  };
  var api = function (card, action, sub) {
    var body = { action: action, sub: sub ? sub.toJSON() : null };
    if (card.dataset.f) body.f = card.dataset.f; else body.csrf = card.dataset.csrf;
    return fetch(base + 'push.php', { method: 'POST', credentials: 'same-origin', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify(body) })
      .then(function (r) { return r.json(); });
  };
  var msg = function (card, t) { var m = card.querySelector('[data-push-msg]'); if (m) { m.textContent = t || ''; m.hidden = !t; } };
  var show = function (state) {
    cards.forEach(function (card) {
      var prompt = card.dataset.push === 'prompt';
      var dismissed = false;
      try { dismissed = localStorage.getItem('pushPromptDismissed') === '1'; } catch (e) {}
      // Die Einladung oben nur zeigen, wenn es etwas zu tun gibt
      // Auf dem iPhone ohne Home-Bildschirm übernimmt der Installations-Assistent die Einladung
      card.hidden = prompt && (dismissed || !(state === 'off' || (state === 'home' && !document.querySelector('[data-install]'))));
      card.querySelectorAll('[data-state]').forEach(function (el) { el.hidden = el.dataset.state !== state; });
    });
  };
  var refresh = function () {
    if (!supported) return show(iOS && !standalone ? 'home' : 'unsupported');
    if (iOS && !standalone) return show('home');
    if (Notification.permission === 'denied') return show('denied');
    regP.then(function (reg) {
      if (!reg) return show('unsupported');
      return reg.pushManager.getSubscription().then(function (sub) {
        if (sub) {
          // Abo auf dem Server auffrischen (z.B. nach neuer Installation)
          if (Notification.permission === 'granted') api(cards[0], 'subscribe', sub).catch(function () {});
          show('on');
        } else show('off');
      });
    }).catch(function () { show('unsupported'); });
  };
  if (supported) fetch(base + 'push.php').then(function (r) { return r.json(); }).then(function (d) { key = d.key || null; }).catch(function () {});
  refresh();

  cards.forEach(function (card) {
    var on = card.querySelector('[data-push-on]'), off = card.querySelector('[data-push-off]'), dis = card.querySelector('[data-push-dismiss]');
    if (dis) dis.addEventListener('click', function () { try { localStorage.setItem('pushPromptDismissed', '1'); } catch (e) {} card.hidden = true; });
    if (on) on.addEventListener('click', function () {
      msg(card, '');
      if (!key) { msg(card, 'Bitte einen Moment warten und nochmals tippen.'); return; }
      on.disabled = true;
      regP.then(function (reg) {
        return reg.pushManager.subscribe({ userVisibleOnly: true, applicationServerKey: b64(key) });
      }).then(function (sub) { return api(card, 'subscribe', sub); })
        .then(function (r) { if (!r.ok) throw new Error(r.error || ''); refresh(); msg(card, 'Eingeschaltet. Danke!'); })
        .catch(function (e) {
          if (window.Notification && Notification.permission === 'denied') return show('denied');
          msg(card, 'Das hat nicht geklappt. ' + (e && e.message ? e.message : ''));
        })
        .finally(function () { on.disabled = false; });
    });
    if (off) off.addEventListener('click', function () {
      regP.then(function (reg) { return reg.pushManager.getSubscription(); }).then(function (sub) {
        if (!sub) return;
        return api(card, 'unsubscribe', sub).then(function () { return sub.unsubscribe(); });
      }).then(function () { refresh(); msg(card, 'Mitteilungen ausgeschaltet.'); });
    });
  });
})();

// Rennmeldung mit der Mail-App des Handys teilen (Datei als Anhang). Die Datei wird vorab geladen,
// weil iOS das Teilen nur direkt nach dem Antippen erlaubt.
(function () {
  document.querySelectorAll('[data-share-file]').forEach(function (btn) {
    var type = 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet';
    if (!navigator.share || !navigator.canShare || !window.File) return;
    try { if (!navigator.canShare({ files: [new File(['x'], 'test.xlsx', { type: type })] })) return; } catch (e) { return; }
    var file = null;
    fetch(btn.getAttribute('data-share-file'), { credentials: 'same-origin' })
      .then(function (r) { if (!r.ok) throw new Error(); return r.blob(); })
      .then(function (b) { file = new File([b], btn.getAttribute('data-share-name'), { type: type }); btn.hidden = false; })
      .catch(function () {});
    btn.addEventListener('click', function () {
      if (!file) return;
      navigator.share({ files: [file], title: btn.getAttribute('data-share-title'), text: btn.getAttribute('data-share-text') }).catch(function () {});
    });
  });
})();

// Installations-Assistent (Home-Bildschirm). Android/Chrome: echter Installieren-Knopf (beforeinstallprompt),
// iPhone: Schritt-für-Schritt-Anleitung, in WhatsApp & Co.: Hinweis «Im Browser öffnen».
(function () {
  var cards = document.querySelectorAll('[data-install]');
  if (!cards.length) return;
  var ua = navigator.userAgent;
  var iOS = /iPhone|iPad|iPod/.test(ua) || (/Macintosh/.test(ua) && navigator.maxTouchPoints > 1);
  var android = /Android/i.test(ua);
  var inapp = /WhatsApp|FBAN|FBAV|FB_IAB|Instagram|Line\/|Snapchat|LinkedInApp|; wv\)/i.test(ua);
  var standalone = navigator.standalone === true || (window.matchMedia && (window.matchMedia('(display-mode: standalone)').matches || window.matchMedia('(display-mode: fullscreen)').matches));
  var deferred = null;
  var dismissed = false, installed = standalone;
  // Merken, dass die App auf diesem Gerät installiert ist (Android teilt den Speicher mit Chrome,
  // so verschwindet der Assistent auch im normalen Browser)
  var remember = function (v) { try { if (v) localStorage.setItem('appInstalled', '1'); else localStorage.removeItem('appInstalled'); } catch (e) {} };
  try { dismissed = localStorage.getItem('installDismissed') === '1'; installed = installed || localStorage.getItem('appInstalled') === '1'; } catch (e) {}
  if (standalone) remember(true);
  var state = function () {
    if (installed) return 'done';
    if (inapp) return 'inapp';
    if (iOS) return /CriOS|FxiOS|EdgiOS|OPiOS/.test(ua) ? 'ios-other' : 'ios-safari';
    if (android) return deferred ? 'android' : 'android-manual';
    return 'desktop';
  };
  var show = function () {
    var s = state();
    cards.forEach(function (card) {
      var prompt = card.dataset.install === 'prompt';
      // Schon installiert: Assistent ganz weg (auch unter Eltern/Einstellungen)
      card.hidden = s === 'done' || (prompt && (dismissed || s === 'desktop'));
      // Auf dem Computer nur eingeklappt (mit «Anzeigen»), auf dem Handy offen
      var tg = card.querySelector('[data-install-toggle]'), body = card.querySelector('[data-install-body]');
      if (tg && body) {
        tg.hidden = s !== 'desktop';
        if (s !== 'desktop') body.hidden = false;
        else if (!tg.dataset.ready) { body.hidden = true; }
        if (!tg.dataset.ready) {
          tg.dataset.ready = '1';
          tg.addEventListener('click', function () {
            body.hidden = !body.hidden;
            tg.textContent = body.hidden ? 'Anzeigen' : 'Ausblenden';
            tg.setAttribute('aria-expanded', body.hidden ? 'false' : 'true');
          });
        }
      }
      card.querySelectorAll('[data-istate]').forEach(function (el) {
        var states = el.dataset.istate.split(' ');
        el.hidden = states.indexOf(s) < 0;
      });
    });
    document.documentElement.classList.toggle('app-installed', s === 'done');
  };
  // Chrome bietet die Installation nur an, wenn die App (noch) nicht installiert ist
  window.addEventListener('beforeinstallprompt', function (e) { e.preventDefault(); deferred = e; if (!standalone) { installed = false; remember(false); } show(); });
  window.addEventListener('appinstalled', function () { installed = true; remember(true); deferred = null; show(); });
  document.querySelectorAll('[data-install-go]').forEach(function (b) {
    b.addEventListener('click', function () {
      if (!deferred) return;
      deferred.prompt();
      deferred.userChoice.then(function () { deferred = null; show(); });
    });
  });
  document.querySelectorAll('[data-install-dismiss]').forEach(function (b) {
    b.addEventListener('click', function () { try { localStorage.setItem('installDismissed', '1'); } catch (e) {} dismissed = true; show(); });
  });
  show();
})();

// Dateien (PDF, Excel, Anhänge) in der Home-Bildschirm-App auf dem iPhone: iOS öffnet sie dort ohne
// Zurück-Knopf, man sitzt fest. Darum laden wir die Datei selbst und bieten sie im Teilen-Menü an
// (Drucken, In Dateien sichern, Mail …). Kalender (.ics) öffnet die Kalender-App direkt.
(function () {
  var ua = navigator.userAgent;
  var iOS = /iPhone|iPad|iPod/.test(ua) || (/Macintosh/.test(ua) && navigator.maxTouchPoints > 1);
  var standalone = navigator.standalone === true || (window.matchMedia && window.matchMedia('(display-mode: standalone)').matches);
  if (!iOS || !standalone || !window.fetch) return;
  var sel = 'a[href*="pdf=1"], a[href*="ics=1"], a[href*="download.php"], a[href*="export="], a[href*="meldung=1"], a[href*="csv="], a[href*="?datei="], a[data-file]';
  var dlg = null;
  var popup = function (html) {
    if (!dlg) { dlg = document.createElement('dialog'); dlg.className = 'popup'; document.body.appendChild(dlg); }
    dlg.innerHTML = html;
    if (!dlg.open) dlg.showModal();
    var c = dlg.querySelector('[data-close]');
    if (c) c.addEventListener('click', function () { dlg.close(); });
    return dlg;
  };
  var esc = function (s) { return String(s).replace(/[&<>"]/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' }[c]; }); };
  document.addEventListener('click', function (ev) {
    var a = ev.target.closest && ev.target.closest(sel);
    if (!a || ev.defaultPrevented) return;
    var url = new URL(a.getAttribute('href'), location.href);
    if (url.origin !== location.origin) return;
    ev.preventDefault();
    if (/[?&]ics=1/.test(url.search)) { location.href = 'webcal://' + url.host + url.pathname + url.search; return; }
    popup('<h3>Datei wird geladen …</h3><button type="button" class="btn ghost" data-close>Abbrechen</button>');
    fetch(url.href, { credentials: 'same-origin' }).then(function (r) {
      if (!r.ok) throw new Error();
      var cd = r.headers.get('Content-Disposition') || '';
      var m = /filename\*=UTF-8''([^;]+)/i.exec(cd) || /filename="?([^";]+)"?/i.exec(cd);
      var name = m ? decodeURIComponent(m[1]) : 'Datei';
      return r.blob().then(function (b) { return new File([b], name, { type: b.type || 'application/octet-stream' }); });
    }).then(function (file) {
      var canShare = navigator.canShare && navigator.share && navigator.canShare({ files: [file] });
      var obj = URL.createObjectURL(file);
      var d = popup('<h3>📄 ' + esc(file.name) + '</h3>' +
        (canShare ? '<p class="note">Im nächsten Fenster: drucken, in «Dateien» sichern oder per Mail bzw. WhatsApp senden.</p>' +
          '<button type="button" class="btn" data-share>📤 Teilen, sichern oder drucken</button>'
          : '<a class="btn" href="' + obj + '" download="' + esc(file.name) + '">Herunterladen</a>') +
        '<button type="button" class="btn ghost" data-close>Schliessen</button>');
      var s = d.querySelector('[data-share]');
      if (s) s.addEventListener('click', function () {
        navigator.share({ files: [file], title: file.name }).then(function () { d.close(); }).catch(function () {});
      });
    }).catch(function () {
      popup('<h3>Das hat nicht geklappt</h3><p class="note">Die Datei konnte nicht geladen werden. Bitte nochmals versuchen.</p><button type="button" class="btn ghost" data-close>Schliessen</button>');
    });
  });
})();
