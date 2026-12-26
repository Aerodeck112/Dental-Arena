/*
 * Dental Arena: the little the public site does in the browser. Everything works without it
 * (menus are <details>, „Sunați” and „Meniu” fall back to links); with it:
 *  - header menus close on Esc, on a click outside and after following a link
 *  - „Meniu” and „Sunați” (phone bar) open as dialogs
 *  - the cookie banner (cookie da_consent = {v:1, harti, facebook, statistici, marketing, at}), and
 *    the Google maps, the Facebook posts and the Google codes (Analytics, Tag Manager, Ads; Setări →
 *    Google și SEO) only after consent
 *  - „Cum vă simțiți când vă gândiți la dentist?” on the home page
 *  - the price search on /preturi
 *  - forms: no double sending, focus on the error list or the confirmation
 */
(function () {
  "use strict";

  // ── Menus (<details data-dismiss>) ──────────────────────────────────────────
  var menus = Array.prototype.slice.call(document.querySelectorAll("details[data-dismiss]"));
  menus.forEach(function (details) {
    details.addEventListener("keydown", function (e) {
      if (e.key === "Escape" && details.open) {
        e.preventDefault();
        details.open = false;
        var s = details.querySelector("summary");
        if (s) s.focus();
      }
    });
    details.addEventListener("click", function (e) {
      if (e.target.closest && e.target.closest("a")) details.open = false;
    });
  });
  function closeOutside(e) {
    menus.forEach(function (d) {
      if (d.open && !d.contains(e.target)) d.open = false;
    });
  }
  document.addEventListener("pointerdown", closeOutside);
  document.addEventListener("focusin", closeOutside);

  // ── Dialogs ([data-open-dialog="id"], [data-close-dialog]) ─────────────────
  document.addEventListener("click", function (e) {
    var opener = e.target.closest && e.target.closest("[data-open-dialog]");
    if (opener) {
      var dlg = document.getElementById(opener.getAttribute("data-open-dialog"));
      if (dlg && typeof dlg.showModal === "function") {
        e.preventDefault();
        dlg.showModal();
      }
      return;
    }
    var closer = e.target.closest && e.target.closest("[data-close-dialog]");
    if (closer) {
      var d = closer.closest("dialog");
      if (d) d.close();
    }
  });
  Array.prototype.forEach.call(document.querySelectorAll("dialog"), function (dlg) {
    // A click on the backdrop (the dialog itself, outside its content) closes it.
    dlg.addEventListener("click", function (e) {
      if (e.target === dlg) dlg.close();
      else if (e.target.closest && e.target.closest("a[href]")) dlg.close();
    });
  });

  // ── Cookies ─────────────────────────────────────────────────────────────────
  var COOKIE = "da_consent";
  function readConsent() {
    var parts = document.cookie.split(";");
    for (var i = 0; i < parts.length; i++) {
      var p = parts[i].trim();
      if (p.indexOf(COOKIE + "=") === 0) {
        try {
          var v = JSON.parse(decodeURIComponent(p.slice(COOKIE.length + 1)));
          if (v && v.v === 1 && typeof v.harti === "boolean") return v;
        } catch (err) {
          return null;
        }
      }
    }
    return null;
  }
  // ch: {harti, facebook, statistici, marketing}; a missing one keeps the saved choice.
  function writeConsent(ch) {
    var old = readConsent() || {};
    var pick = function (k) { return typeof ch[k] === "boolean" ? ch[k] : !!old[k]; };
    var state = { v: 1, harti: pick("harti"), facebook: pick("facebook"), statistici: pick("statistici"), marketing: pick("marketing"), at: new Date().toISOString() };
    var secure = location.protocol === "https:" ? "; Secure" : "";
    document.cookie = COOKIE + "=" + encodeURIComponent(JSON.stringify(state)) + "; Path=/; Max-Age=" + 180 * 86400 + "; SameSite=Lax" + secure;
    applyMaps();
    applyFacebook();
    applyGoogle();
  }

  var banner = document.getElementById("cookie-uri");
  var returnFocus = null;
  function showSettings(on) {
    if (!banner) return;
    banner.querySelector("[data-cookie-panel]").hidden = !on;
    banner.querySelector('[data-cookie="save"]').hidden = !on;
    banner.querySelector('[data-cookie="refuse"]').hidden = on;
    banner.querySelector('[data-cookie="settings"]').hidden = on;
  }
  function closeBanner() {
    banner.hidden = true;
    showSettings(false);
    if (returnFocus && document.contains(returnFocus)) returnFocus.focus();
    returnFocus = null;
  }
  // The choices of the banner's boxes (only the groups shown on this site).
  function boxes(all) {
    var out = {};
    ["harti", "facebook", "statistici", "marketing"].forEach(function (k) {
      var i = banner.querySelector('input[name="' + k + '"]');
      if (i) out[k] = all === undefined ? i.checked : all;
    });
    return out;
  }
  if (banner) {
    var saved = readConsent();
    // A Google code added since the visitor chose: they are asked again (Statistici / Marketing).
    if (!saved || (banner.hasAttribute("data-google") && typeof saved.statistici !== "boolean")) banner.hidden = false;
    banner.addEventListener("click", function (e) {
      var b = e.target.closest && e.target.closest("[data-cookie]");
      if (!b) return;
      var what = b.getAttribute("data-cookie");
      if (what === "accept") {
        writeConsent(boxes(true));
        closeBanner();
      } else if (what === "refuse") {
        writeConsent({ harti: false, facebook: false, statistici: false, marketing: false });
        closeBanner();
      } else if (what === "settings") {
        showSettings(true);
      } else if (what === "save") {
        writeConsent(boxes());
        closeBanner();
      }
    });
  }
  document.addEventListener("click", function (e) {
    if (!banner || !(e.target.closest && e.target.closest("[data-cookie-settings]"))) return;
    returnFocus = document.activeElement;
    var c = readConsent() || {};
    Array.prototype.forEach.call(banner.querySelectorAll("[data-cookie-panel] input[type=checkbox]"), function (i) {
      i.checked = !!c[i.name];
    });
    banner.hidden = false;
    showSettings(true);
    banner.focus();
  });

  // Google maps ([data-harta] with data-src): only after consent, or when the visitor asks.
  function loadMap(box) {
    if (box.querySelector("iframe")) return;
    var f = document.createElement("iframe");
    f.src = box.getAttribute("data-src");
    f.title = box.getAttribute("data-title") || "Hartă";
    f.loading = "lazy";
    f.referrerPolicy = "no-referrer-when-downgrade";
    f.className = "absolute inset-0 h-full w-full border-0";
    box.innerHTML = "";
    box.setAttribute("data-loaded", "");
    box.appendChild(f);
  }
  function applyMaps() {
    var c = readConsent();
    if (!c || !c.harti) return;
    Array.prototype.forEach.call(document.querySelectorAll("[data-harta]"), loadMap);
  }
  document.addEventListener("click", function (e) {
    var b = e.target.closest && e.target.closest("[data-incarca-harta]");
    if (!b) return;
    var box = b.closest("[data-harta]");
    if (b.hasAttribute("data-mereu")) writeConsent({ harti: true });
    else if (box) loadMap(box);
  });
  applyMaps();

  // Facebook posts ([data-facebook] with data-src, home page): the Page Plugin, sized to its box,
  // only after consent; „Afișați postările” records that consent.
  function loadFacebook(box) {
    if (box.querySelector("iframe")) return;
    var f = document.createElement("iframe");
    f.src = box.getAttribute("data-src") + "&width=" + Math.max(180, Math.min(500, Math.floor(box.clientWidth)));
    f.title = box.getAttribute("data-title") || "Facebook";
    f.loading = "lazy";
    f.setAttribute("allow", "encrypted-media; clipboard-write; picture-in-picture; web-share");
    f.className = "absolute inset-0 h-full w-full border-0";
    box.innerHTML = "";
    box.setAttribute("data-loaded", "");
    box.appendChild(f);
  }
  function applyFacebook() {
    var c = readConsent();
    if (!c || !c.facebook) return;
    Array.prototype.forEach.call(document.querySelectorAll("[data-facebook]"), loadFacebook);
  }
  document.addEventListener("click", function (e) {
    if (!(e.target.closest && e.target.closest("[data-incarca-facebook]"))) return;
    writeConsent({ facebook: true });
  });
  applyFacebook();

  // Google (Setări → Google și SEO, #da-google): Analytics and Tag Manager after „Statistici”,
  // Ads after „Marketing”, with Google's consent mode set to the visitor's choice. Nothing is loaded
  // before consent. After a booking or a message just sent (cfg.event): the conversion.
  var googleLoaded = false;
  function addScript(src) {
    var sc = document.createElement("script");
    sc.async = true;
    sc.src = src;
    document.head.appendChild(sc);
  }
  function applyGoogle() {
    var el = document.getElementById("da-google");
    if (!el) return;
    var cfg;
    try {
      cfg = JSON.parse(el.textContent);
    } catch (err) {
      return;
    }
    var c = readConsent() || {};
    var stat = !!c.statistici;
    var mkt = !!c.marketing;
    window.dataLayer = window.dataLayer || [];
    var gtag = window.gtag || function () { window.dataLayer.push(arguments); };
    window.gtag = gtag;
    var state = { analytics_storage: stat ? "granted" : "denied", ad_storage: mkt ? "granted" : "denied", ad_user_data: mkt ? "granted" : "denied", ad_personalization: mkt ? "granted" : "denied" };
    if (googleLoaded) {
      gtag("consent", "update", state);
      if (!stat && !mkt) {
        // Consent withdrawn: Google's cookies go too.
        document.cookie.split(";").forEach(function (p) {
          var name = p.split("=")[0].trim();
          if (/^(_ga|_gid|_gat|_gcl)/.test(name)) {
            document.cookie = name + "=; Path=/; Max-Age=0";
            document.cookie = name + "=; Path=/; Max-Age=0; Domain=." + location.hostname.replace(/^www\./, "");
          }
        });
      }
      return;
    }
    var ga = stat && cfg.ga4;
    var ads = mkt && (cfg.ads || (cfg.adsLabel || "").split("/")[0]);
    var gtm = (stat || mkt) && cfg.gtm;
    if (!ga && !ads && !gtm) return;
    googleLoaded = true;
    gtag("consent", "default", { analytics_storage: "denied", ad_storage: "denied", ad_user_data: "denied", ad_personalization: "denied" });
    gtag("consent", "update", state);
    if (ga || ads) {
      gtag("js", new Date());
      if (ga) gtag("config", cfg.ga4);
      if (ads) gtag("config", ads);
      addScript("https://www.googletagmanager.com/gtag/js?id=" + encodeURIComponent(ga || ads));
    }
    if (gtm) {
      window.dataLayer.push({ "gtm.start": new Date().getTime(), event: "gtm.js" });
      addScript("https://www.googletagmanager.com/gtm.js?id=" + encodeURIComponent(cfg.gtm));
    }
    if (cfg.event) {
      if (ga) gtag("event", "generate_lead", { formular: cfg.event });
      if (mkt && cfg.adsLabel && cfg.event === "programare") gtag("event", "conversion", { send_to: cfg.adsLabel });
      if (gtm) window.dataLayer.push({ event: cfg.event === "programare" ? "programare_trimisa" : "mesaj_trimis" });
    }
  }
  applyGoogle();

  // ── „Cum vă simțiți…” (home) ────────────────────────────────────────────────
  var comfort = document.querySelector("[data-confort]");
  if (comfort) {
    var chips = comfort.querySelectorAll("[data-alegere]");
    var SELECTED = ["border-cerneala", "shadow-[0_0_0_1px_var(--da-cerneala)]"];
    Array.prototype.forEach.call(chips, function (chip) {
      chip.setAttribute("role", "button");
      chip.setAttribute("aria-pressed", "false");
      chip.addEventListener("click", function (e) {
        e.preventDefault();
        var value = chip.getAttribute("data-alegere");
        Array.prototype.forEach.call(chips, function (c) {
          var on = c === chip;
          c.setAttribute("aria-pressed", on ? "true" : "false");
          SELECTED.forEach(function (cls) { c.classList.toggle(cls, on); });
          c.classList.toggle("bg-menta", on && value === "fara-emotii");
          c.classList.toggle("bg-mustar", on && value !== "fara-emotii");
          c.classList.toggle("bg-suprafata", !on);
          c.classList.toggle("border-linie-control", !on);
        });
        Array.prototype.forEach.call(comfort.querySelectorAll("[data-raspuns]"), function (r) {
          r.hidden = r.getAttribute("data-raspuns") !== value;
        });
        try {
          sessionStorage.setItem("da-confort", value);
        } catch (err) {
          /* the links carry ?confort= anyway */
        }
      });
    });
  }

  // ── Price search (/preturi): every word must match the price or its group, accents ignored ──
  Array.prototype.forEach.call(document.querySelectorAll("[data-doar-js]"), function (el) {
    el.hidden = false;
  });
  var search = document.querySelector("[data-cauta-pret]");
  if (search) {
    var status = document.getElementById(search.getAttribute("aria-describedby"));
    var none = document.querySelector("[data-niciun-pret]");
    var fold = function (s) {
      return s.toLowerCase().normalize("NFD").replace(/[\u0300-\u036f]/g, "").replace(/\s+/g, " ").trim();
    };
    search.addEventListener("input", function () {
      var terms = fold(search.value).split(" ").filter(Boolean);
      var shown = 0;
      Array.prototype.forEach.call(document.querySelectorAll("[data-grup-pret]"), function (group) {
        var g = fold(group.getAttribute("data-grup-pret"));
        var groupHit = terms.every(function (t) { return g.indexOf(t) !== -1; });
        var any = false;
        Array.prototype.forEach.call(group.querySelectorAll("[data-pret]"), function (row) {
          var r = fold(row.getAttribute("data-pret"));
          var hit = groupHit || terms.every(function (t) { return r.indexOf(t) !== -1 || g.indexOf(t) !== -1; });
          row.hidden = !hit;
          if (hit) {
            any = true;
            shown++;
          }
        });
        group.hidden = !any;
      });
      if (none) none.hidden = !(terms.length && shown === 0);
      if (status) status.textContent = !terms.length || shown === 0 ? "" : shown === 1 ? "Un preț găsit." : shown + " prețuri găsite.";
    });
  }

  // ── Forms ───────────────────────────────────────────────────────────────────
  Array.prototype.forEach.call(document.querySelectorAll("form"), function (form) {
    form.addEventListener("submit", function () {
      var btn = form.querySelector("button[data-pending]");
      if (!btn) return;
      // Disabled after the submit is under way, so the browser still sends the form.
      setTimeout(function () {
        btn.disabled = true;
        btn.textContent = btn.getAttribute("data-pending");
      }, 0);
    });
  });
  var focusMe = document.querySelector("[data-autofocus]");
  if (focusMe) focusMe.focus();
})();
