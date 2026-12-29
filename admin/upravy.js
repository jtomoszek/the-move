/* THE MOVE :: úpravy textů přímo na stránce webu.
 *
 * Načítá se jen přihlášeným v režimu ?upravit=1 (viz stranka.php).
 * Odstavce a nadpisy se píší rovnou na místě, texty odkazů a tlačítek
 * v malém okénku. Uložením se změny pošlou na admin/texty-ulozit.php. */
(function () {
  "use strict";

  var C = window.TEXTY || {};
  var zmeny = {};               // klíč -> nový obsah, nebo null = vrátit původní
  var aktivni = null;

  function prvek(klic) { return document.querySelector('[data-tx="' + klic + '"]'); }
  function jeText(el) { return el.getAttribute("data-tx-typ") === "text"; }
  function el(tag, trida, html) {
    var e = document.createElement(tag);
    if (trida) { e.className = trida; }
    if (html) { e.innerHTML = html; }
    return e;
  }

  /* ---------- Spodní lišta ---------- */
  var lista = el("div", "tx-lista",
    '<div class="tx-lista-in">' +
      '<strong class="tx-nazev">Úpravy textů · ' + (C.nazev || "") + '</strong>' +
      '<span class="tx-napoveda">Klikněte na text a pište. Nový řádek Shift+Enter, tučně ⌘B / Ctrl+B.</span>' +
      '<span class="tx-stav" aria-live="polite"></span>' +
      '<span class="tx-tlacitka">' +
        '<button type="button" class="tx-btn" data-akce="seo">Titulek pro Google</button>' +
        '<button type="button" class="tx-btn tx-btn--hlavni" data-akce="ulozit" disabled>Uložit</button>' +
        '<a class="tx-btn" href="admin/texty.php">Hotovo</a>' +
      '</span>' +
    '</div>');
  document.body.appendChild(lista);
  var stav = lista.querySelector(".tx-stav");
  var btnUlozit = lista.querySelector('[data-akce="ulozit"]');

  function pocet() { return Object.keys(zmeny).length; }
  function obnovStav(zprava, chyba) {
    var n = pocet();
    btnUlozit.disabled = n === 0;
    stav.classList.toggle("tx-chyba", !!chyba);
    stav.textContent = zprava || (n === 0 ? "Vše uloženo"
      : n + (n === 1 ? " neuložená změna" : n < 5 ? " neuložené změny" : " neuložených změn"));
  }

  function zaznamenej(klic, hodnota, e) {
    zmeny[klic] = hodnota;
    if (e) { e.classList.add("tx-zmeneno"); }
    obnovStav();
  }

  /* ---------- Tlačítko „Vrátit původní“ u rozepsaného textu ---------- */
  var mini = el("button", "tx-mini", "↺ Vrátit původní text");
  mini.type = "button";
  mini.hidden = true;
  document.body.appendChild(mini);

  function ukazMini(e) {
    var k = e.getAttribute("data-tx");
    var upraveno = e.hasAttribute("data-tx-upraveno") || (k in zmeny && zmeny[k] !== null);
    if (!upraveno) { mini.hidden = true; return; }
    var r = e.getBoundingClientRect();
    mini.style.top = Math.max(0, window.scrollY + r.top - 36) + "px";
    mini.style.left = Math.max(8, window.scrollX + r.left) + "px";
    mini.setAttribute("data-klic", k);
    mini.hidden = false;
  }
  mini.addEventListener("mousedown", function (ev) { ev.preventDefault(); });
  mini.addEventListener("click", function () {
    var k = mini.getAttribute("data-klic"), e = prvek(k);
    if (!e) { return; }
    if (jeText(e)) { e.textContent = C.puvodni[k]; } else { e.innerHTML = C.puvodni[k]; }
    e.removeAttribute("data-tx-upraveno");
    zaznamenej(k, null, e);
    mini.hidden = true;
  });

  /* ---------- Odstavce a nadpisy: psaní na místě ---------- */
  document.querySelectorAll("[data-tx]").forEach(function (e) {
    if (jeText(e)) { e.setAttribute("tabindex", "0"); e.setAttribute("role", "button"); return; }
    e.setAttribute("contenteditable", "true");
    e.setAttribute("spellcheck", "true");
  });

  document.addEventListener("focusin", function (ev) {
    var e = ev.target.closest && ev.target.closest("[data-tx]");
    if (!e || jeText(e)) { return; }
    aktivni = e;
    ukazMini(e);
  });
  document.addEventListener("focusout", function (ev) {
    if (ev.target === aktivni) { aktivni = null; setTimeout(function () { if (!aktivni) { mini.hidden = true; } }, 150); }
  });
  document.addEventListener("input", function (ev) {
    var e = ev.target.closest && ev.target.closest("[data-tx]");
    if (!e || jeText(e)) { return; }
    zaznamenej(e.getAttribute("data-tx"), e.innerHTML, e);
    ukazMini(e);
  });
  document.addEventListener("keydown", function (ev) {
    var e = ev.target.closest && ev.target.closest('[data-tx]:not([data-tx-typ="text"])');
    if (e) {
      if (ev.key === "Enter" && !ev.shiftKey) { ev.preventDefault(); }
      if (ev.key === "Escape") { e.blur(); }
      return;
    }
    var t = ev.target.closest && ev.target.closest('[data-tx-typ="text"]');
    if (t && (ev.key === "Enter" || ev.key === " ")) { ev.preventDefault(); otevriOkno(t); }
  });
  // Vkládat jen čistý text, ať se do webu nedostane formátování z Wordu.
  document.addEventListener("paste", function (ev) {
    var e = ev.target.closest && ev.target.closest('[data-tx]:not([data-tx-typ="text"])');
    if (!e) { return; }
    ev.preventDefault();
    var text = (ev.clipboardData || window.clipboardData).getData("text/plain").replace(/\s*\n\s*/g, " ");
    document.execCommand("insertText", false, text);
  });
  document.addEventListener("drop", function (ev) {
    if (ev.target.closest && ev.target.closest("[data-tx]")) { ev.preventDefault(); }
  });

  // Odkazy v obsahu stránky při úpravách nikam nevedou; tlačítka u otázek
  // se nerozbalují (odpovědi jsou rozbalené všechny).
  document.addEventListener("click", function (ev) {
    var t = ev.target.closest && ev.target.closest('[data-tx-typ="text"]');
    if (t) { ev.preventDefault(); ev.stopPropagation(); otevriOkno(t); return; }
    if (ev.target.closest && ev.target.closest("main a")) { ev.preventDefault(); }
    if (ev.target.closest && ev.target.closest("main [data-tx]")) { ev.stopPropagation(); }
  }, true);

  /* ---------- Texty odkazů a tlačítek: malé okénko ---------- */
  var okno = el("div", "tx-okno",
    '<label class="tx-popisek">Text odkazu nebo tlačítka</label>' +
    '<input type="text" maxlength="200">' +
    '<div class="tx-okno-akce">' +
      '<button type="button" class="tx-btn tx-btn--hlavni" data-a="ok">Použít</button>' +
      '<button type="button" class="tx-btn" data-a="zpet">Zrušit</button>' +
      '<button type="button" class="tx-btn" data-a="puvodni">Původní text</button>' +
    '</div>');
  okno.hidden = true;
  document.body.appendChild(okno);
  var oknoVstup = okno.querySelector("input");
  var oknoPrvek = null;

  function otevriOkno(t) {
    oknoPrvek = t;
    oknoVstup.value = t.textContent.trim();
    var r = t.getBoundingClientRect();
    okno.hidden = false;
    var sirka = okno.offsetWidth;
    okno.style.top = (window.scrollY + r.bottom + 10) + "px";
    okno.style.left = Math.max(8, Math.min(window.scrollX + r.left, window.scrollX + document.documentElement.clientWidth - sirka - 8)) + "px";
    oknoVstup.focus();
    oknoVstup.select();
  }
  function zavriOkno() { okno.hidden = true; if (oknoPrvek) { oknoPrvek.focus(); } oknoPrvek = null; }
  okno.addEventListener("click", function (ev) {
    var a = ev.target.getAttribute("data-a");
    if (!a || !oknoPrvek) { return; }
    var k = oknoPrvek.getAttribute("data-tx");
    if (a === "ok") {
      var v = oknoVstup.value.replace(/\s+/g, " ").trim();
      if (v && v !== oknoPrvek.textContent.trim()) { oknoPrvek.textContent = v; zaznamenej(k, v, oknoPrvek); }
    } else if (a === "puvodni") {
      oknoPrvek.textContent = C.puvodni[k];
      oknoPrvek.removeAttribute("data-tx-upraveno");
      zaznamenej(k, null, oknoPrvek);
    }
    zavriOkno();
  });
  oknoVstup.addEventListener("keydown", function (ev) {
    if (ev.key === "Enter") { ev.preventDefault(); okno.querySelector('[data-a="ok"]').click(); }
    if (ev.key === "Escape") { zavriOkno(); }
  });
  document.addEventListener("mousedown", function (ev) {
    if (!okno.hidden && !okno.contains(ev.target)) { okno.hidden = true; oknoPrvek = null; }
  });

  /* ---------- Titulek a popis pro Google ---------- */
  var seo = el("div", "tx-seo",
    '<div class="tx-seo-okno" role="dialog" aria-label="Titulek a popis pro Google">' +
      '<h2>Jak stránku uvidí Google</h2>' +
      '<p class="tx-mensi">Titulek je modrý odkaz ve výsledcích hledání, popis je text pod ním. ' +
        'Důležitá slova (fyzioterapie, Ostrava…) patří spíš na začátek.</p>' +
      '<label class="tx-popisek">Titulek <span data-pocet="title"></span></label>' +
      '<input type="text" name="title" maxlength="90">' +
      '<label class="tx-popisek">Popis <span data-pocet="description"></span></label>' +
      '<textarea name="description" rows="4" maxlength="200"></textarea>' +
      '<div class="tx-okno-akce">' +
        '<button type="button" class="tx-btn tx-btn--hlavni" data-a="ok">Použít</button>' +
        '<button type="button" class="tx-btn" data-a="zpet">Zrušit</button>' +
        '<button type="button" class="tx-btn" data-a="puvodni">Původní</button>' +
      '</div>' +
    '</div>');
  seo.hidden = true;
  document.body.appendChild(seo);
  var seoPole = { title: seo.querySelector('[name="title"]'), description: seo.querySelector('[name="description"]') };
  var seoLimit = { title: 60, description: 160 };

  function seoPocty() {
    ["title", "description"].forEach(function (n) {
      var d = seoPole[n].value.length, s = seo.querySelector('[data-pocet="' + n + '"]');
      s.textContent = "· " + d + " / ideálně do " + seoLimit[n] + " znaků";
      s.classList.toggle("tx-chyba", d > seoLimit[n]);
    });
  }
  function seoAktualni(n) {
    var k = "_" + n;
    if (k in zmeny) { return zmeny[k] === null ? C.seo["puvodni" + n.charAt(0).toUpperCase() + n.slice(1)] : zmeny[k]; }
    return C.seo[n];
  }
  lista.querySelector('[data-akce="seo"]').addEventListener("click", function () {
    seoPole.title.value = seoAktualni("title");
    seoPole.description.value = seoAktualni("description");
    seoPocty();
    seo.hidden = false;
    seoPole.title.focus();
  });
  seo.addEventListener("input", seoPocty);
  seo.addEventListener("click", function (ev) {
    var a = ev.target.getAttribute("data-a");
    if (ev.target === seo) { a = "zpet"; }
    if (a === "ok") {
      ["title", "description"].forEach(function (n) {
        var v = seoPole[n].value.replace(/\s+/g, " ").trim();
        if (v && v !== seoAktualni(n)) { zaznamenej("_" + n, v); }
      });
    } else if (a === "puvodni") {
      zaznamenej("_title", null);
      zaznamenej("_description", null);
    }
    if (a) { seo.hidden = true; }
  });

  /* ---------- Uložení ---------- */
  function uloz() {
    if (!pocet()) { return; }
    var odeslane = zmeny;
    zmeny = {};
    btnUlozit.disabled = true;
    obnovStav("Ukládám…");

    fetch("admin/texty-ulozit.php", {
      method: "POST",
      credentials: "same-origin",
      headers: { "Content-Type": "application/json", "X-Texty": "1" },
      body: JSON.stringify({ csrf: C.csrf, stranka: C.stranka, zmeny: odeslane })
    })
      .then(function (r) {
        return r.json().catch(function () { return {}; }).then(function (d) { return { ok: r.ok, d: d }; });
      })
      .then(function (x) {
        if (!x.ok || !x.d.ok) { throw new Error(x.d.chyba || "Uložení se nepovedlo. Zkontrolujte připojení a zkuste to znovu."); }
        if (x.d.csrf) { C.csrf = x.d.csrf; }
        Object.keys(x.d.texty || {}).forEach(function (k) {
          var v = x.d.texty[k];
          if (k === "_title" || k === "_description") {
            C.seo[k.slice(1)] = v.zobrazit;
            if (k === "_title") { document.title = v.zobrazit; }
            return;
          }
          var e = prvek(k);
          if (!e) { return; }
          if (!(k in zmeny) && e !== document.activeElement) {
            if (jeText(e)) { e.textContent = v.zobrazit; } else { e.innerHTML = v.zobrazit; }
          }
          if (!(k in zmeny)) { e.classList.remove("tx-zmeneno"); }
          if (v.upraveno) { e.setAttribute("data-tx-upraveno", ""); } else { e.removeAttribute("data-tx-upraveno"); }
        });
        obnovStav(pocet() ? "" : "Uloženo ✓");
      })
      .catch(function (err) {
        // Neuložené změny vrátit zpátky (novější úpravy mají přednost).
        Object.keys(odeslane).forEach(function (k) { if (!(k in zmeny)) { zmeny[k] = odeslane[k]; } });
        obnovStav(err.message, true);
        btnUlozit.disabled = false;
      });
  }
  btnUlozit.addEventListener("click", uloz);
  document.addEventListener("keydown", function (ev) {
    if ((ev.metaKey || ev.ctrlKey) && ev.key === "s") { ev.preventDefault(); uloz(); }
  });

  window.addEventListener("beforeunload", function (ev) {
    if (pocet()) { ev.preventDefault(); ev.returnValue = ""; }
  });

  // Přechod na jinou stránku webu přes menu zůstane v režimu úprav.
  document.querySelectorAll("header a[href], footer a[href]").forEach(function (a) {
    var h = a.getAttribute("href");
    var m = h && h.match(/^([a-z0-9-]+\.html)(#.*)?$/);
    if (m) { a.setAttribute("href", m[1] + "?upravit=1" + (m[2] || "")); }
  });

  obnovStav();
})();
