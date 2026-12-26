/*
 * Dental Arena panel: confirmation before deleting, the phone menu closing on a click outside,
 * focus on the error list, and no double sending of a form.
 */
(function () {
  "use strict";
  document.addEventListener("submit", function (e) {
    var form = e.target;
    var submitter = e.submitter;
    var ask = (submitter && submitter.getAttribute("data-confirma")) || form.getAttribute("data-confirma");
    if (ask && !window.confirm(ask)) {
      e.preventDefault();
      return;
    }
    if (form.method.toLowerCase() === "post") {
      // Re-sending the same form while it is on its way would save twice.
      if (form.getAttribute("data-trimis")) {
        e.preventDefault();
        return;
      }
      form.setAttribute("data-trimis", "1");
      setTimeout(function () {
        form.removeAttribute("data-trimis");
      }, 8000);
    }
  });
  // „Copiați” (data-copiaza="#id"): the text of the element goes to the clipboard.
  document.addEventListener("click", function (e) {
    var btn = e.target.closest && e.target.closest("[data-copiaza]");
    if (!btn) return;
    var src = document.querySelector(btn.getAttribute("data-copiaza"));
    if (!src) return;
    var text = ("value" in src ? src.value : src.textContent).trim();
    var done = function () {
      var old = btn.lastChild.textContent;
      btn.lastChild.textContent = "Copiat";
      setTimeout(function () { btn.lastChild.textContent = old; }, 2000);
    };
    var fallback = function () {
      var r = document.createRange();
      r.selectNodeContents(src);
      var sel = window.getSelection();
      sel.removeAllRanges();
      sel.addRange(r);
      try { if (document.execCommand("copy")) done(); } catch (err) { /* the text stays selected: Ctrl+C */ }
    };
    if (navigator.clipboard && window.isSecureContext) navigator.clipboard.writeText(text).then(done, fallback);
    else fallback();
  });
  // Social media: the post's image, 1080 × 1350 (Instagram and Facebook), from a photo of the
  // clinic (or one chosen from the computer), with the theme, the title and the logo; downloaded
  // as JPEG (light enough to post from a phone). A new photo or title draws it again.
  var socialImgs = document.querySelectorAll("[data-social-imagine]");
  if (socialImgs.length) {
    var logo = new Image();
    logo.src = "/brand/logo-dental-arena.png";
    var fontsReady = document.fonts && document.fonts.load ? Promise.all([document.fonts.load("96px Forum"), document.fonts.load("600 34px 'Red Hat Text Variable'")]).catch(function () {}) : Promise.resolve();
    var wrap = function (ctx, text, max) {
      var words = text.split(/\s+/), lines = [], line = "";
      words.forEach(function (w) {
        var t = line ? line + " " + w : w;
        if (ctx.measureText(t).width > max && line) { lines.push(line); line = w; } else { line = t; }
      });
      if (line) lines.push(line);
      return lines;
    };
    var draw = function (box) {
      var canvas = box.querySelector("canvas"), ctx = canvas.getContext("2d");
      var W = canvas.width, H = canvas.height, photo = box._photo;
      ctx.fillStyle = "#1F6B4C";
      ctx.fillRect(0, 0, W, H);
      if (photo && photo.naturalWidth) {
        var s = Math.max(W / photo.naturalWidth, H / photo.naturalHeight);
        var pw = photo.naturalWidth * s, ph = photo.naturalHeight * s;
        ctx.drawImage(photo, (W - pw) / 2, (H - ph) / 2, pw, ph);
      }
      var g = ctx.createLinearGradient(0, H * 0.38, 0, H);
      g.addColorStop(0, "rgba(21,48,38,0)");
      g.addColorStop(0.45, "rgba(21,48,38,0.72)");
      g.addColorStop(1, "rgba(21,48,38,0.96)");
      ctx.fillStyle = g;
      ctx.fillRect(0, 0, W, H);
      // The logo on a white plate, top left.
      if (logo.complete && logo.naturalWidth) {
        var lw = 300, lh = lw * logo.naturalHeight / logo.naturalWidth;
        ctx.fillStyle = "rgba(255,255,255,0.94)";
        ctx.beginPath();
        if (ctx.roundRect) ctx.roundRect(56, 56, lw + 56, lh + 40, 28); else ctx.rect(56, 56, lw + 56, lh + 40);
        ctx.fill();
        ctx.drawImage(logo, 84, 76, lw, lh);
      }
      var title = (box._title || "").trim();
      ctx.fillStyle = "#FFFFFF";
      ctx.font = "96px Forum, Georgia, serif";
      var lines = wrap(ctx, title, W - 160).slice(0, 4);
      var y = H - 150 - (lines.length - 1) * 104;
      ctx.font = "600 34px 'Red Hat Text Variable', system-ui, sans-serif";
      ctx.fillStyle = "#7DC9A1";
      ctx.fillText((box.getAttribute("data-tema") || "").toUpperCase(), 80, y - 120);
      ctx.fillStyle = "#FFFFFF";
      ctx.font = "96px Forum, Georgia, serif";
      lines.forEach(function (l, i) { ctx.fillText(l, 80, y + i * 104 - 20); });
      ctx.font = "34px 'Red Hat Text Variable', system-ui, sans-serif";
      ctx.fillStyle = "rgba(255,255,255,0.86)";
      ctx.fillText("dentalarena.ro  ·  Cristești  ·  Luduș", 80, H - 70);
    };
    var load = function (box, url) {
      var img = new Image();
      img.onload = function () { box._photo = img; fontsReady.then(function () { draw(box); }); };
      img.onerror = function () { box._photo = null; draw(box); };
      img.src = url;
    };
    Array.prototype.forEach.call(socialImgs, function (box) {
      var card = box.closest("article") || box.parentNode;
      var sel = box.querySelector("[data-social-foto]");
      var chosen = card.querySelector("[data-social-foto-ales]");
      var titleInput = card.querySelector("[data-social-titlu]");
      box._title = box.getAttribute("data-titlu") || "";
      if (sel) {
        load(box, sel.value);
        sel.addEventListener("change", function () { if (chosen) chosen.value = sel.value; load(box, sel.value); });
      }
      var file = box.querySelector("[data-social-fisier]");
      if (file) file.addEventListener("change", function () { if (file.files && file.files[0]) load(box, URL.createObjectURL(file.files[0])); });
      if (titleInput) titleInput.addEventListener("input", function () { box._title = titleInput.value; draw(box); });
      logo.addEventListener("load", function () { draw(box); });
      var dl = box.querySelector("[data-social-descarca]");
      if (dl) dl.addEventListener("click", function () {
        box.querySelector("canvas").toBlob(function (blob) {
          var a = document.createElement("a");
          a.href = URL.createObjectURL(blob);
          a.download = box.getAttribute("data-fisier") || "dental-arena.jpg";
          document.body.appendChild(a);
          a.click();
          setTimeout(function () { URL.revokeObjectURL(a.href); a.remove(); }, 1000);
        }, "image/jpeg", 0.92);
      });
    });
  }
  var menu = document.querySelector("[data-meniu-panou]");
  if (menu) {
    document.addEventListener("pointerdown", function (e) {
      if (menu.open && !menu.contains(e.target)) menu.open = false;
    });
    menu.addEventListener("keydown", function (e) {
      if (e.key === "Escape") menu.open = false;
    });
  }
  // The calendar's date field goes to the chosen day at once.
  Array.prototype.forEach.call(document.querySelectorAll("[data-trimite-la-schimbare]"), function (input) {
    input.addEventListener("change", function () {
      if (input.form && input.value) input.form.submit();
    });
  });
  // Raport încasări: show the fields of the period chosen (a day, a month, from–to).
  var perioada = document.getElementById("field-perioada");
  if (perioada) {
    var showPeriod = function () {
      Array.prototype.forEach.call(document.querySelectorAll("[data-perioada]"), function (box) {
        box.hidden = box.getAttribute("data-perioada") !== perioada.value;
      });
    };
    perioada.addEventListener("change", showPeriod);
  }
  // „Încasare”: choosing the procedure puts its rest in „Suma” (while the amount was not typed).
  Array.prototype.forEach.call(document.querySelectorAll("form[data-plata-procedura]"), function (form) {
    var pick = form.querySelector("select[name=procedura]");
    var amount = form.querySelector("input[name=amount]");
    if (!pick || !amount) return;
    var auto = amount.value;
    pick.addEventListener("change", function () {
      if (amount.value !== auto) return;
      auto = (pick.value ? form.getAttribute("data-rest-" + pick.value) : form.getAttribute("data-rest-automat")) || "";
      amount.value = auto;
    });
    // „Încasați tot restul”: the whole rest, spread from the oldest.
    var all = form.querySelector("[data-plata-tot]");
    if (all) {
      all.addEventListener("click", function () {
        pick.value = "";
        auto = form.getAttribute("data-rest-automat") || "";
        amount.value = auto;
        amount.focus();
      });
    }
  });
  // Sterilization, a new cycle: „Încă un rând” adds an empty row of pouches (a copy of the last one).
  var addPackRow = function (form) {
    var wrap = form.querySelector("[data-plic-randuri]");
    var all = wrap.querySelectorAll("[data-plic-rand]");
    if (all.length >= 60) {
      alert("Cel mult 60 de rânduri. Măriți numărul la un rând sau înregistrați ciclul.");
      return null;
    }
    var i = all.length;
    var row = all[all.length - 1].cloneNode(true);
    Array.prototype.forEach.call(row.querySelectorAll("input"), function (inp) {
      inp.name = inp.name.replace(/^plic\[\d+\]/, "plic[" + i + "]");
      inp.value = "";
      if (/\[continut\]$/.test(inp.name)) inp.setAttribute("aria-label", "Conținutul plicului " + (i + 1));
    });
    wrap.appendChild(row);
    return row;
  };
  Array.prototype.forEach.call(document.querySelectorAll("[data-plic-adauga]"), function (b) {
    b.addEventListener("click", function () {
      var row = addPackRow(b.closest("form"));
      if (row) row.querySelector("input").focus();
    });
  });
  // A usual content clicked goes in the first empty row (one pouch), or adds one more pouch to the
  // row that has it already; with every row full, a new row is added for it.
  Array.prototype.forEach.call(document.querySelectorAll("[data-plic-continuturi]"), function (box) {
    var form = box.closest("form");
    box.addEventListener("click", function (e) {
      var b = e.target.closest("[data-continut]");
      if (!b) return;
      var name = b.getAttribute("data-continut");
      var rows = Array.prototype.map.call(form.querySelectorAll("input[name$='[continut]']"), function (c) {
        return { c: c, n: form.querySelector("input[name='" + c.name.replace("[continut]", "[nr]") + "']") };
      });
      var row = rows.filter(function (r) { return r.c.value.trim().toLowerCase() === name.toLowerCase(); })[0]
        || rows.filter(function (r) { return r.c.value.trim() === ""; })[0];
      if (!row) {
        var added = addPackRow(form);
        if (!added) return;
        row = { c: added.querySelector("input[name$='[continut]']"), n: added.querySelector("input[name$='[nr]']") };
      }
      row.c.value = name;
      row.n.value = String((parseInt(row.n.value, 10) || 0) + 1);
    });
  });
  // A field shown only for one choice of a select: data-arata-cand="#select-id=value" (the new laboratory).
  Array.prototype.forEach.call(document.querySelectorAll("[data-arata-cand]"), function (field) {
    var rule = field.getAttribute("data-arata-cand").split("=");
    var select = document.querySelector(rule[0]);
    if (!select) return;
    var sync = function () {
      field.hidden = select.value !== rule[1];
      if (!field.hidden) field.focus();
    };
    select.addEventListener("change", sync);
  });
  // A work with the laboratories' costs in the price list (data-laboratoare on its option: lab id →
  // cost): the laboratory select offers only those, each with its cost, the cost is filled in from
  // the one chosen and „Laborator (lei)” is hidden (data-lab-cost-camp). With data-lab-obligatoriu
  // (a procedure) the laboratory must be chosen. Another work: every laboratory, as before.
  Array.prototype.forEach.call(document.querySelectorAll("select[data-laborator-pentru]"), function (labSel) {
    var work = document.querySelector(labSel.getAttribute("data-laborator-pentru"));
    if (!work) return;
    var cost = document.querySelector(labSel.getAttribute("data-lab-cost") || "#nimic");
    var box = cost ? cost.closest("[data-lab-cost-camp]") : null;
    var must = labSel.hasAttribute("data-lab-obligatoriu");
    var label = document.querySelector('label[for="' + labSel.id + '"] span');
    var all = Array.prototype.map.call(labSel.options, function (o) { return [o.value, o.textContent]; });
    var prices = null;
    var setCost = function (value) {
      if (!cost) return;
      cost.value = value;
      cost.setAttribute("data-auto", value);
    };
    var sync = function (first) {
      var opt = work.options[work.selectedIndex];
      var next = null;
      try {
        next = opt && opt.getAttribute("data-laboratoare") ? JSON.parse(opt.getAttribute("data-laboratoare")) : null;
      } catch (e) {
        next = null;
      }
      if (!next && !prices) return;
      var keep = labSel.value;
      var had = prices;
      prices = next;
      labSel.textContent = "";
      var add = function (v, t) {
        var o = document.createElement("option");
        o.value = v;
        o.textContent = t;
        labSel.appendChild(o);
      };
      if (prices) {
        add("", "Alegeți laboratorul…");
        all.forEach(function (a) {
          if (prices[a[0]] !== undefined) add(a[0], a[1] + " · " + prices[a[0]] + " lei");
        });
        var ids = Object.keys(prices);
        labSel.value = prices[keep] !== undefined ? keep : ids.length === 1 ? ids[0] : "";
        // On opening a saved one, its cost stays as written; otherwise the list's.
        if (!(first && labSel.value === keep)) setCost(labSel.value ? prices[labSel.value] : "");
      } else {
        all.forEach(function (a) { add(a[0], a[1]); });
        labSel.value = keep;
        if (had && cost && cost.getAttribute("data-auto") === cost.value) setCost("");
      }
      labSel.required = must && !!prices;
      if (label) label.hidden = labSel.required;
      if (box) box.hidden = !!prices;
      // The new laboratory's name field (data-arata-cand) follows.
      if (!first) labSel.dispatchEvent(new Event("change", { bubbles: true }));
    };
    labSel.addEventListener("change", function () {
      if (prices && cost) setCost(labSel.value ? prices[labSel.value] || "" : "");
    });
    // After the price list's own filling in (fillPrice), which empties the general cost.
    work.addEventListener("change", function () { setTimeout(function () { sync(false); }, 0); });
    sync(true);
  });
  // Print pages: the „Tipăriți” button.
  Array.prototype.forEach.call(document.querySelectorAll("[data-tipareste]"), function (b) {
    b.addEventListener("click", function () {
      window.print();
    });
  });

  // „1.250,50” → 125050 bani; empty or not a number → null.
  function bani(s) {
    s = String(s || "").replace(/\s|lei/g, "");
    if (!s) return null;
    if (/^\d{1,3}(\.\d{3})+(,\d{1,2})?$/.test(s)) s = s.replace(/\./g, "");
    s = s.replace(",", ".");
    var n = Number(s);
    return isFinite(n) && n >= 0 ? Math.round(n * 100) : null;
  }
  function lei(b) {
    var s = (Math.round(b) / 100).toFixed(2).split(".");
    return s[0].replace(/\B(?=(\d{3})+(?!\d))/g, ".") + "," + s[1] + "\u00a0lei";
  }

  // CAS / Medoc (data-total-decont="price,kind,amount"): under the amounts, the work's total — what
  // the patient pays on top plus what CAS / Medoc settles (a proteză: 1.145 + 655 = 1.800 lei).
  Array.prototype.forEach.call(document.querySelectorAll("[data-total-decont]"), function (out) {
    var f = out.getAttribute("data-total-decont").split(",").map(function (q) { return document.querySelector(q); });
    if (!f[0] || !f[1] || !f[2]) return;
    var show = function () {
      if (!f[1].value) {
        out.hidden = true;
        return;
      }
      var who = f[1].options[f[1].selectedIndex].textContent.trim();
      var p = bani(f[0].value.trim());
      var a = bani(f[2].value.trim());
      out.hidden = false;
      out.classList.toggle("text-portocaliu", p === null);
      out.textContent = p === null
        ? "Scrieți la „Prețul” cât plătește pacientul în plus (0 dacă nimic); " + who + " plătește " + (a !== null ? lei(a) : "suma decontată") + "."
        : "Total lucrare: " + lei(p + (a || 0)) + " = pacientul " + lei(p) + " + " + who + " " + lei(a || 0) + ".";
    };
    f.forEach(function (x) { x.addEventListener("input", show); });
    // Filled in by the price list (change of service or clinic): after it.
    document.addEventListener("change", function () { setTimeout(show, 0); });
    show();
  });
  // A service picked from the price list fills in the price and the description (when untouched).
  Array.prototype.forEach.call(document.querySelectorAll("select[data-serviciu]"), function (sel) {
    sel.addEventListener("change", function () {
      var opt = sel.options[sel.selectedIndex];
      if (!opt || !opt.value) return;
      var price = document.getElementById(sel.getAttribute("data-pret-in") || "");
      var name = document.getElementById(sel.getAttribute("data-denumire-in") || "");
      var listPrice = opt.getAttribute("data-pret") || "";
      // CAS / Medoc (data-decont, in a treatment plan): with both prices in the list, the patient's
      // and theirs (data-decont-lista); with one, it is what they settle and the patient pays
      // nothing on top until written. Another service empties what was filled in.
      var kind = document.querySelector(sel.getAttribute("data-decont-tip") || "#nimic");
      var amount = document.querySelector(sel.getAttribute("data-decont-suma") || "#nimic");
      var decont = opt.getAttribute("data-decont") || "";
      var theirs = opt.getAttribute("data-decont-lista");
      if (kind && amount) {
        if (!kind.value || kind.getAttribute("data-auto")) {
          kind.value = decont;
          kind.setAttribute("data-auto", "1");
        }
        if (!amount.value || amount.getAttribute("data-auto")) {
          var settled = theirs !== null ? theirs : listPrice;
          amount.value = decont && !/^0*([.,]0*)?$/.test(settled) ? settled : "";
          amount.setAttribute("data-auto", "1");
        }
        if (decont && kind.value === decont && theirs === null) listPrice = "0";
      }
      if (price && (!price.value || price.getAttribute("data-auto"))) {
        price.value = listPrice;
        price.setAttribute("data-auto", "1");
      }
      // The service's usual laboratory cost (Servicii și prețuri), until typed by hand.
      var lab = document.querySelector(sel.getAttribute("data-lab-in") || "#nimic");
      if (lab && (!lab.value || lab.getAttribute("data-auto"))) {
        lab.value = opt.getAttribute("data-lab") || "";
        lab.setAttribute("data-auto", "1");
      }
      if (name && (!name.value || name.getAttribute("data-auto"))) {
        name.value = opt.getAttribute("data-denumire") || "";
        name.setAttribute("data-auto", "1");
      }
      if (price) price.dispatchEvent(new Event("input", { bubbles: true }));
    });
  });
  Array.prototype.forEach.call(document.querySelectorAll("input, select"), function (i) {
    i.addEventListener("input", function (e) {
      if (e.isTrusted) i.removeAttribute("data-auto");
    });
  });

  // The new invoice: the total as lines are ticked and typed (the server computes it again).
  var inv = document.querySelector("form[data-factura]");
  if (inv) {
    var out = inv.querySelector("[data-total-factura]");
    var recalc = function () {
      var total = 0;
      var vatIn = inv.querySelector("[data-tva]");
      var vat = vatIn ? Number(vatIn.value) || 0 : 0;
      Array.prototype.forEach.call(inv.querySelectorAll("[data-linie-plan]"), function (h) {
        var box = document.getElementById("plan-" + h.getAttribute("data-linie-plan"));
        if (box && box.checked) {
          var net = Number(h.getAttribute("data-valoare")) || 0;
          total += net + Math.round((net * vat) / 100);
        }
      });
      Array.prototype.forEach.call(inv.querySelectorAll("[data-linie-libera]"), function (row) {
        var q = Number((row.querySelector("input[data-cant]") || {}).value) || 0;
        var p = bani((row.querySelector("input[data-pret]") || {}).value) || 0;
        var d = bani((row.querySelector("input[data-reducere]") || {}).value) || 0;
        var net = Math.max(0, q * p - d);
        total += net + Math.round((net * vat) / 100);
      });
      if (out) out.textContent = lei(total);
    };
    inv.addEventListener("input", recalc);
    inv.addEventListener("change", recalc);
    recalc();
  }

  // Dictation for the AI consultation: the browser's speech recognition, in Romanian. Final
  // phrases go into the text box; the phrase being spoken shows below it. Chrome stops after a
  // silence, so it restarts on its own until the doctor presses „Opriți”.
  var dictBtn = document.querySelector("[data-dictare]");
  if (dictBtn) {
    var Rec = window.SpeechRecognition || window.webkitSpeechRecognition;
    var zone = dictBtn.closest("[data-dictare-zona]");
    if (!Rec) {
      dictBtn.hidden = true;
      var missing = zone && zone.querySelector("[data-dictare-lipsa]");
      if (missing) missing.hidden = false;
    } else {
      var box = document.getElementById(dictBtn.getAttribute("data-dictare"));
      var label = dictBtn.querySelector("[data-dictare-eticheta]");
      var state = zone && zone.querySelector("[data-dictare-stare]");
      var interim = document.querySelector("[data-dictare-interim]");
      var rec = null;
      var on = false;
      var setState = function (t) {
        if (state) state.textContent = t;
      };
      var start = function () {
        rec = new Rec();
        rec.lang = "ro-RO";
        rec.continuous = true;
        rec.interimResults = true;
        rec.onresult = function (e) {
          var temp = "";
          for (var i = e.resultIndex; i < e.results.length; i++) {
            var t = e.results[i][0].transcript;
            if (e.results[i].isFinal) {
              var sep = box.value && !/\s$/.test(box.value) ? " " : "";
              box.value += sep + t.trim().replace(/^./, function (c) { return c.toUpperCase(); }) + ".";
            } else {
              temp += t;
            }
          }
          if (interim) interim.textContent = temp;
        };
        rec.onerror = function (e) {
          if (e.error === "not-allowed" || e.error === "service-not-allowed") {
            on = false;
            setState("Browserul nu are voie să folosească microfonul. Permiteți-l din bara de adrese.");
          }
        };
        rec.onend = function () {
          if (on) {
            try { rec.start(); } catch (err) { /* already starting */ }
          } else {
            if (interim) interim.textContent = "";
          }
        };
        rec.start();
      };
      dictBtn.addEventListener("click", function () {
        on = !on;
        if (on) {
          start();
          label.textContent = "Opriți dictarea";
          dictBtn.setAttribute("aria-pressed", "true");
          setState("Ascult… vorbiți clar, în română.");
        } else {
          if (rec) rec.stop();
          label.textContent = "Dictați";
          dictBtn.setAttribute("aria-pressed", "false");
          setState("Dictarea s-a oprit. Verificați textul, apoi „Analizați cu AI”.");
        }
      });
    }
  }

  // A button that shows a waiting text while its form is sent (the AI takes up to a minute).
  document.addEventListener("submit", function (e) {
    var b = e.submitter;
    if (b && b.getAttribute("data-pending") && !e.defaultPrevented) {
      b.setAttribute("aria-busy", "true");
      b.textContent = b.getAttribute("data-pending") + "…";
    }
  });

  // The code for the signing tablet: the page follows the patient (opened, then signed).
  var code = document.querySelector("[data-cod-tableta]");
  if (code && window.fetch) {
    var state = code.querySelector("[data-cod-stare]");
    var opened = false;
    var poll = setInterval(function () {
      if (document.hidden) return;
      fetch(code.getAttribute("data-cod-tableta"), { credentials: "same-origin", cache: "no-store" })
        .then(function (r) {
          return r.ok ? r.json() : null;
        })
        .then(function (d) {
          if (!d) return;
          if (d.status !== "asteptare") {
            clearInterval(poll);
            window.location.reload();
          } else if (d.opened && !opened && state) {
            opened = true;
            state.textContent = "Pacientul semnează acum pe tabletă…";
          }
        })
        .catch(function () {});
    }, 4000);
  }

  // Setări → Actualizare: the archive goes in 1 MB pieces (past the hosting's upload limit).
  var upd = document.querySelector("[data-actualizare]");
  if (upd && window.fetch && window.Blob && window.crypto) {
    upd.addEventListener("submit", function (e) {
      var file = upd.querySelector("input[type=file]").files[0];
      if (!file) return;
      e.preventDefault();
      var url = upd.getAttribute("data-actualizare");
      var bar = upd.querySelector("[data-actualizare-progres]");
      var state = upd.querySelector("[data-actualizare-stare]");
      var btnUp = upd.querySelector("button[type=submit]");
      var token = upd.querySelector("[name=_csrf]").value;
      var bytes = new Uint8Array(12);
      window.crypto.getRandomValues(bytes);
      var id = Array.prototype.map.call(bytes, function (b) { return ("0" + b.toString(16)).slice(-2); }).join("");
      var size = 1024 * 1024;
      var offset = 0;
      var tries = 0;
      bar.hidden = false;
      btnUp.disabled = true;
      var fail = function (msg) {
        state.textContent = msg;
        state.className = "text-mic font-medium text-carmin";
        btnUp.disabled = false;
        upd.removeAttribute("data-trimis");
      };
      var next = function () {
        if (offset >= file.size) {
          state.textContent = "Se verifică arhiva…";
          window.location.href = url + "?pachet=" + id;
          return;
        }
        fetch(url + "?op=bucata", {
          method: "POST",
          credentials: "same-origin",
          headers: { "Content-Type": "application/octet-stream", "X-CSRF-Token": token, "X-Upload-Id": id, "X-Offset": String(offset) },
          body: file.slice(offset, offset + size),
        })
          .then(function (r) {
            return r.json().then(function (d) { return { ok: r.ok, d: d }; });
          })
          .then(function (x) {
            if (!x.ok) return fail(x.d.error || "Încărcarea nu a mers.");
            offset = x.d.size;
            tries = 0;
            bar.firstChild.style.width = Math.round((offset / file.size) * 100) + "%";
            state.textContent = "Se încarcă: " + Math.round((offset / file.size) * 100) + "% din " + (file.size / 1048576).toFixed(1).replace(".", ",") + " MB";
            next();
          })
          .catch(function () {
            if (++tries <= 3) setTimeout(next, 1500 * tries);
            else fail("Conexiunea s-a întrerupt. Încercați din nou.");
          });
      };
      next();
    });
  }

  // Calendar (day): drag an appointment to another time or column, stretch it from the bottom
  // edge; the server answers ok (with the old place for „Anulați”), warn (ask „Mutați oricum?”)
  // or block. A red line marks the time now.
  var cal = document.querySelector("[data-cal]");
  if (cal) {
    var C = JSON.parse(cal.getAttribute("data-cal"));
    var token = document.querySelector("[data-cal-csrf]").value;
    var toast = document.querySelector("[data-cal-anunt]");
    var toastTimer = null;
    var pad = function (n) { return (n < 10 ? "0" : "") + n; };
    var timeOf = function (row) {
      var m = C.start * 60 + row * C.slot;
      return pad(Math.floor(m / 60)) + ":" + pad(m % 60);
    };
    var rowEls = cal.querySelectorAll("[data-cal-row]");
    // The row under a point (by the rows' real positions: they are not all the same height).
    var rowAt = function (rects, y) {
      for (var i = 0; i < rects.length; i++) if (y < rects[i].bottom) return i;
      return rects.length - 1;
    };
    var rowRects = function () {
      return Array.prototype.map.call(rowEls, function (r) { return r.getBoundingClientRect(); });
    };
    // The whole day on one screen (computer, tablet), with elastic rows: the quarter hours that have
    // an appointment (in any column) get the height, up to 40px, and the empty ones shrink to 8px,
    // so short appointments stay large without scrolling. On a phone the day scrolls with the page.
    var fit = function () {
      if (window.matchMedia("(min-width: 768px)").matches) {
        var head = cal.querySelector("[data-cal-col]");
        var headH = head ? head.getBoundingClientRect().height : 32;
        var top = cal.getBoundingClientRect().top + window.scrollY;
        var n = C.rows;
        var H = Math.max(n * 12, window.innerHeight - top - 8 - headH);
        var busy = [];
        Array.prototype.forEach.call(cal.querySelectorAll("[data-randuri]"), function (el) {
          var p = el.getAttribute("data-randuri").split(",");
          for (var r = +p[0]; r < +p[0] + +p[1] && r < n; r++) busy[r] = true;
        });
        var k = busy.filter(Boolean).length;
        var even = H / n;
        var big = k > 0 && k < n ? Math.min(40, (H - (n - k) * 8) / k) : even;
        if (big <= even) big = even;
        var small = big === even ? even : (H - k * big) / (n - k);
        var sizes = [];
        for (var r2 = 0; r2 < n; r2++) sizes.push((busy[r2] ? big : small).toFixed(2) + "px");
        cal.style.gridTemplateRows = "auto " + sizes.join(" ");
        cal.style.height = Math.round(headH + (big === even ? H : k * big + (n - k) * small)) + "px";
      }
      // A short appointment's line grows with its row (11px in a 12px row, 14px from 26px up).
      Array.prototype.forEach.call(cal.querySelectorAll("[data-scurt]"), function (a) {
        var h = a.getBoundingClientRect().height;
        a.style.fontSize = h >= 26 ? "0.875rem" : h >= 19 ? "0.8125rem" : "";
        a.style.lineHeight = h >= 19 ? "1.2" : "";
      });
      // The quarter hours written beside the tall rows.
      Array.prototype.forEach.call(cal.querySelectorAll("[data-sfert]"), function (q) {
        q.hidden = q.parentNode.getBoundingClientRect().height < 20;
      });
      // The reason under the name only when it fits whole (not half a line on a short appointment).
      Array.prototype.forEach.call(cal.querySelectorAll("[data-motiv]"), function (m) {
        m.hidden = false;
        var a = m.parentNode;
        m.hidden = a.scrollHeight > a.clientHeight + 1;
      });
    };
    fit();
    window.addEventListener("resize", fit);
    var colRects = function () {
      return Array.prototype.map.call(cal.querySelectorAll("[data-cal-col]"), function (h) { return h.getBoundingClientRect(); });
    };
    var place = function (el, row, len, col) {
      el.style.gridRow = row + 2 + " / span " + len;
      el.style.gridColumn = String(col + 2);
      el.setAttribute("data-rand", row);
      el.setAttribute("data-lungime", len);
      el.setAttribute("data-randuri", row + "," + len);
      el.setAttribute("data-col", col);
      var t = el.querySelector("[data-ora]");
      if (t) t.textContent = timeOf(row);
      // Outside a drag (dropped, undone, refused) the elastic rows follow the appointments.
      if (!drag) fit();
    };
    var say = function (text, undo) {
      clearTimeout(toastTimer);
      toast.innerHTML = "";
      var span = document.createElement("span");
      span.className = "min-w-0 flex-1";
      span.textContent = text;
      toast.appendChild(span);
      if (undo) {
        var b = document.createElement("button");
        b.type = "button";
        b.className = "shrink-0 rounded-control px-3 py-1.5 font-semibold underline underline-offset-4 hover:bg-white/10";
        b.textContent = "Anulați";
        b.addEventListener("click", function () {
          toast.hidden = true;
          undo();
        });
        toast.appendChild(b);
      }
      toast.hidden = false;
      toastTimer = setTimeout(function () { toast.hidden = true; }, undo ? 6000 : 4000);
    };
    var send = function (fields, force) {
      var fd = new FormData();
      fd.append("_csrf", token);
      Object.keys(fields).forEach(function (k) { fd.append(k, fields[k] === null || fields[k] === undefined ? "" : fields[k]); });
      if (force) fd.append("force", "1");
      return fetch(C.url, { method: "POST", body: fd, credentials: "same-origin" }).then(function (r) {
        return r.json().catch(function () { return { error: "Răspuns neașteptat (" + r.status + ")." }; });
      });
    };
    var move = function (el, row, len, col, old) {
      var id = el.getAttribute("data-appt");
      var fields = { id: id, start: C.date + " " + timeOf(row), minutes: len * C.slot };
      if (C.by === "doctor") fields.doctor = C.cols[col];
      else fields.cabinet = C.cols[col];
      var go = function (force) {
        send(fields, force).then(function (d) {
          if (d.ok) {
            place(el, row, len, col);
            if (C.by === "doctor") el.setAttribute("data-medic", C.cols[col]);
            if (!d.undo) return say("Salvat: " + d.label + ".");
            say("Programarea a fost mutată: " + d.label + ".", function () {
              send({ id: d.undo.id, start: d.undo.start, minutes: d.undo.minutes, doctor: d.undo.doctor, cabinet: d.undo.cabinet, undo: "1" }, true).then(function (u) {
                if (u.ok) {
                  place(el, old.row, old.len, old.col);
                  say("Mutarea a fost anulată. Programarea e la locul ei.");
                } else say(u.error || u.block || "Nu am putut anula mutarea. Reîncărcați pagina.");
              });
            });
          } else if (d.warn) {
            if (window.confirm("Atenție:\n• " + d.warn.join("\n• ") + "\n\nMutați oricum?")) go(true);
            else place(el, old.row, old.len, old.col);
          } else {
            place(el, old.row, old.len, old.col);
            say(d.block || d.error || "Programarea nu a fost mutată.");
          }
        }).catch(function () {
          place(el, old.row, old.len, old.col);
          say("Conexiunea s-a întrerupt; programarea nu a fost mutată.");
        });
      };
      go(false);
    };
    var drag = null;
    cal.addEventListener("pointerdown", function (e) {
      var el = e.target.closest("[data-appt]");
      if (!el || e.button !== 0) return;
      // No native link dragging or text selection while moving an appointment (a click still opens it).
      if (e.pointerType === "mouse") e.preventDefault();
      drag = {
        el: el, x: e.clientX, y: e.clientY, moved: false, resize: !!e.target.closest("[data-trage-jos]"),
        row: +el.getAttribute("data-rand"), len: +el.getAttribute("data-lungime"), col: +el.getAttribute("data-col"),
        rows: rowRects(), rects: colRects(),
      };
    });
    cal.addEventListener("pointermove", function (e) {
      if (!drag) return;
      var dx = e.clientX - drag.x, dy = e.clientY - drag.y;
      if (!drag.moved && Math.abs(dx) + Math.abs(dy) < 6) return;
      if (!drag.moved) {
        drag.moved = true;
        drag.el.setPointerCapture(e.pointerId);
        drag.el.style.zIndex = "30";
        drag.el.style.opacity = "0.85";
      }
      e.preventDefault();
      // The rows keep the heights they had when the drag began (they are re-fitted after the drop).
      var at = rowAt(drag.rows, e.clientY);
      if (drag.grab === undefined) drag.grab = rowAt(drag.rows, drag.y) - drag.row;
      if (drag.resize) {
        drag.nlen = Math.max(1, Math.min(C.rows - drag.row, at - drag.row + 1));
        drag.nrow = drag.row;
        drag.ncol = drag.col;
      } else {
        drag.nrow = Math.max(0, Math.min(C.rows - drag.len, at - drag.grab));
        drag.nlen = drag.len;
        drag.ncol = drag.col;
        drag.rects.forEach(function (r, i) { if (e.clientX >= r.left && e.clientX < r.right) drag.ncol = i; });
      }
      place(drag.el, drag.nrow, drag.nlen, drag.ncol);
    });
    var end = function () {
      if (!drag) return;
      var d = drag;
      drag = null;
      d.el.style.zIndex = "";
      d.el.style.opacity = "";
      if (!d.moved) return;
      // The click after a drag does not open the appointment.
      d.el.addEventListener("click", function stop(ev) { ev.preventDefault(); d.el.removeEventListener("click", stop, true); }, true);
      if (d.nrow === d.row && d.nlen === d.len && d.ncol === d.col) return;
      move(d.el, d.nrow, d.nlen, d.ncol, { row: d.row, len: d.len, col: d.col });
    };
    cal.addEventListener("pointerup", end);
    cal.addEventListener("dragstart", function (e) { e.preventDefault(); });
    cal.addEventListener("pointercancel", function () {
      if (drag) place(drag.el, drag.row, drag.len, drag.col);
      drag = null;
    });
    // The line of the time now.
    var now = cal.querySelector("[data-acum]");
    if (now) {
      // The clinic's time (from the server), not the computer's clock.
      var loaded = Date.now();
      var tick = function () {
        var m = C.now + Math.floor((Date.now() - loaded) / 60000) - C.start * 60;
        if (m < 0 || m >= C.rows * C.slot) {
          now.hidden = true;
          return;
        }
        now.hidden = false;
        now.style.gridRow = String(Math.floor(m / C.slot) + 2);
        now.firstChild.style.top = (m % C.slot) / C.slot * 100 + "%";
        now.lastChild.style.top = "calc(" + (m % C.slot) / C.slot * 100 + "% - 4px)";
      };
      tick();
      setInterval(tick, 60000);
    }
  }

  // „Adaugă procedură”: a click on a tooth of the chart puts it in „Dintele (dinții)”, another click
  // takes it out; what is typed in the field shows on the chart too.
  Array.prototype.forEach.call(document.querySelectorAll("[data-alege-dinti]"), function (box) {
    var input = document.querySelector(box.getAttribute("data-alege-dinti"));
    if (!input) return;
    var teeth = function () { return input.value.split(/[\s,;]+/).filter(Boolean); };
    var toothOf = function (a) { return (a.getAttribute("href") || "").replace("#dinte-", ""); };
    var paint = function () {
      var sel = teeth();
      Array.prototype.forEach.call(box.querySelectorAll("a.dinte"), function (a) {
        var on = sel.indexOf(toothOf(a)) !== -1;
        a.setAttribute("role", "button");
        a.setAttribute("aria-pressed", on ? "true" : "false");
        var r = a.querySelector("rect");
        if (r) r.setAttribute("class", on ? "fill-menta-pal stroke-actiune" : "fill-transparent stroke-transparent");
      });
    };
    box.addEventListener("click", function (e) {
      var a = e.target.closest && e.target.closest("a.dinte");
      if (!a) return;
      e.preventDefault();
      var sel = teeth(), t = toothOf(a), i = sel.indexOf(t);
      if (i === -1) sel.push(t); else sel.splice(i, 1);
      input.value = sel.join(", ");
      paint();
    });
    input.addEventListener("input", paint);
    paint();
  });

  // A box that ticks all the boxes of a list („Ștergeți cererile bifate”).
  Array.prototype.forEach.call(document.querySelectorAll("[data-bifeaza-tot]"), function (all) {
    all.addEventListener("change", function () {
      Array.prototype.forEach.call(document.querySelectorAll("input[type=checkbox][name='" + all.getAttribute("data-bifeaza-tot") + "']:not([data-mobil])"), function (b) {
        b.checked = all.checked;
      });
    });
  });

  // „Sterilizare”, while the QR code is shown: the page reloads when a photo arrives from the phone.
  var poze = document.querySelector("[data-poze-noi]");
  if (poze && window.fetch) {
    var pozeN = Number(poze.getAttribute("data-poze-numar"));
    setInterval(function () {
      if (document.hidden) return;
      fetch(poze.getAttribute("data-poze-noi"), { credentials: "same-origin", headers: { Accept: "application/json" } })
        .then(function (r) { return r.json(); })
        .then(function (d) { if (d.n !== pozeN) location.reload(); })
        .catch(function () {});
    }, 4000);
  }

  // „Sterilizare” of a patient: „Scanați eticheta” reads the QR on the pouches' labels with the camera
  // and notes each pouch on the patient as soon as it is read, one after the other. The reader is
  // the browser's own (BarcodeDetector: Android, Chrome) or, where there is none (Safari on iPhone,
  // Firefox), jsQR (assets/jsqr.min.js), loaded only then. Without a camera the dialog says how to
  // scan with the Camera app instead.
  var scanOpen = document.querySelector("[data-scaner-deschide]");
  var scanDlg = document.querySelector("[data-scaner]");
  if (scanOpen && scanDlg && scanDlg.showModal && window.fetch) {
    var scanUrl = scanOpen.getAttribute("data-scaner-url");
    var scanCsrf = scanOpen.getAttribute("data-scaner-csrf");
    var scanLib = scanOpen.getAttribute("data-scaner-qr");
    var video = scanDlg.querySelector("[data-scaner-video]");
    var frame = scanDlg.querySelector("[data-scaner-cadru]");
    var status = scanDlg.querySelector("[data-scaner-stare]");
    var without = scanDlg.querySelector("[data-scaner-fara]");
    var list = scanDlg.querySelector("[data-scaner-lista]");
    var stream = null;
    var detector = null;
    var timer = null;
    var busy = false;
    var seen = {};
    var added = 0;
    var say = function (t) { status.textContent = t; };
    var stopCamera = function () {
      if (timer) clearTimeout(timer);
      timer = null;
      if (stream) stream.getTracks().forEach(function (t) { t.stop(); });
      stream = null;
      video.srcObject = null;
    };
    var noReader = function (msg) {
      stopCamera();
      frame.hidden = true;
      without.hidden = false;
      say(msg);
    };
    var signal = function (ok) {
      try {
        if (navigator.vibrate) navigator.vibrate(ok ? 80 : [60, 60, 60]);
        var Ctx = window.AudioContext || window.webkitAudioContext;
        if (!Ctx) return;
        var ctx = new Ctx();
        var o = ctx.createOscillator();
        var g = ctx.createGain();
        o.frequency.value = ok ? 1320 : 330;
        g.gain.value = 0.08;
        o.connect(g);
        g.connect(ctx.destination);
        o.start();
        o.stop(ctx.currentTime + (ok ? 0.12 : 0.3));
        o.onended = function () { ctx.close(); };
      } catch (e) {}
    };
    var note = function (ok, msg) {
      var li = document.createElement("li");
      li.className = ok ? "rounded-panou bg-menta-pal p-3 text-cerneala" : "rounded-panou bg-carmin-pal p-3 font-semibold text-carmin";
      li.textContent = msg;
      list.insertBefore(li, list.firstChild);
    };
    var send = function (text) {
      var m = /[A-Z]\d{2}-\d{4}-\d{2}/.exec(String(text).toUpperCase());
      if (!m) {
        say("Codul citit nu e de pe o etichetă de sterilizare.");
        return Promise.resolve();
      }
      var code = m[0];
      // A label held in front of the camera is read many times a second: once is enough.
      if (seen[code]) return Promise.resolve();
      seen[code] = true;
      say("Trec plicul " + code + "…");
      var fd = new FormData();
      [["_csrf", scanCsrf], ["op", "plic"], ["cod", code], ["format", "json"]].forEach(function (x) { fd.append(x[0], x[1]); });
      return fetch(scanUrl, { method: "POST", body: fd, credentials: "same-origin", headers: { Accept: "application/json" } })
        .then(function (r) { return r.json(); })
        .then(function (d) {
          note(d.ok, d.msg);
          signal(d.ok);
          if (d.ok) added++;
          say(d.ok ? "Scanați următorul plic sau apăsați Gata." : "Plicul nu s-a trecut. Scanați următorul sau apăsați Gata.");
        })
        .catch(function () {
          delete seen[code];
          say("Plicul " + code + " nu s-a putut trimite. Verificați internetul; scanați-l din nou.");
        });
    };
    // The browser's own reader when it reads QR codes, otherwise jsQR on frames of the video.
    var nativeReader = function () {
      if (!("BarcodeDetector" in window)) return Promise.resolve(null);
      return window.BarcodeDetector.getSupportedFormats()
        .then(function (formats) { return formats.indexOf("qr_code") === -1 ? null : new window.BarcodeDetector({ formats: ["qr_code"] }); })
        .catch(function () { return null; });
    };
    var jsqrLoad = null;
    var jsqrReader = function () {
      jsqrLoad = jsqrLoad || new Promise(function (resolve, reject) {
        if (window.jsQR) return resolve();
        var sc = document.createElement("script");
        sc.src = scanLib;
        sc.onload = function () { resolve(); };
        sc.onerror = function () { jsqrLoad = null; reject(new Error("fara-qr")); };
        document.head.appendChild(sc);
      });
      return jsqrLoad.then(function () {
        if (!window.jsQR) throw new Error("fara-qr");
        var canvas = document.createElement("canvas");
        var ctx2d = canvas.getContext("2d", { willReadFrequently: true });
        return {
          detect: function (v) {
            // A frame at most 800 pixels wide is enough for a label and quick on a phone.
            var w = v.videoWidth;
            var h = v.videoHeight;
            if (!w || !h) return Promise.resolve([]);
            var k = Math.min(1, 800 / Math.max(w, h));
            canvas.width = Math.round(w * k);
            canvas.height = Math.round(h * k);
            ctx2d.drawImage(v, 0, 0, canvas.width, canvas.height);
            var img = ctx2d.getImageData(0, 0, canvas.width, canvas.height);
            var code = window.jsQR(img.data, img.width, img.height, { inversionAttempts: "dontInvert" });
            return Promise.resolve(code && code.data ? [{ rawValue: code.data }] : []);
          }
        };
      });
    };
    var tick = function () {
      if (!stream) return;
      if (busy || video.readyState < 2) {
        timer = setTimeout(tick, 200);
        return;
      }
      busy = true;
      detector.detect(video)
        .then(function (codes) {
          var p = Promise.resolve();
          codes.forEach(function (c) { p = p.then(function () { return send(c.rawValue); }); });
          return p;
        })
        .catch(function () {})
        .then(function () {
          busy = false;
          if (stream) timer = setTimeout(tick, 250);
        });
    };
    var startCamera = function () {
      frame.hidden = false;
      without.hidden = true;
      say("Pornesc camera…");
      if (!navigator.mediaDevices || !navigator.mediaDevices.getUserMedia) {
        noReader("Acest browser nu poate porni camera.");
        return;
      }
      nativeReader()
        .then(function (r) { return r || jsqrReader(); })
        .then(function (r) {
          detector = r;
          return navigator.mediaDevices.getUserMedia({ video: { facingMode: { ideal: "environment" } }, audio: false });
        })
        .then(function (s) {
          if (!scanDlg.open) {
            s.getTracks().forEach(function (t) { t.stop(); });
            return;
          }
          stream = s;
          video.srcObject = s;
          return video.play().then(function () {
            say("Țineți eticheta în fața camerei.");
            tick();
          });
        })
        .catch(function (err) {
          var name = err && err.name;
          if (name === "NotAllowedError" || name === "SecurityError") {
            stopCamera();
            frame.hidden = true;
            say("Camera nu are voie pe acest site. Permiteți camera din setările browserului (iconița de lângă adresă) și apăsați din nou „Scanați eticheta”.");
          } else if (name === "NotFoundError" || name === "OverconstrainedError") {
            noReader("Nu găsesc nicio cameră pe acest dispozitiv.");
          } else {
            noReader(err && err.message === "fara-qr" ? "Cititorul de coduri nu s-a încărcat. Verificați internetul sau scanați cu aplicația Cameră." : "Camera nu a pornit.");
          }
        });
    };
    scanOpen.addEventListener("click", function () {
      seen = {};
      list.innerHTML = "";
      scanDlg.showModal();
      startCamera();
    });
    scanDlg.querySelector("[data-scaner-gata]").addEventListener("click", function () { scanDlg.close(); });
    scanDlg.addEventListener("close", function () {
      stopCamera();
      // The pouches noted show in the list of the page.
      if (added) location.reload();
    });
  }

  // Calendar: a click on an appointment opens a small menu to mark it at once (confirmed, arrived,
  // did not come…) or open it. A click that ends a drag does not open it (the drag stops it).
  var apptMenu = document.querySelector("[data-meniu-programare]");
  if (apptMenu) {
    var csrfCal = document.querySelector("[data-cal-csrf]");
    var menuFor = null;
    var closeMenu = function () {
      apptMenu.hidden = true;
      if (menuFor) menuFor.focus();
      menuFor = null;
    };
    var TONE = { confirmat: "bg-portocaliu text-fundal hover:opacity-90", sosit: "bg-actiune text-pe-actiune hover:bg-actiune-apasat", neprezentat: "bg-carmin text-fundal hover:opacity-90" };
    document.addEventListener("click", function (e) {
      var a = e.target.closest && e.target.closest("[data-meniu-stare]");
      if (!a) {
        if (!apptMenu.hidden && !apptMenu.contains(e.target)) closeMenu();
        return;
      }
      if (e.defaultPrevented || e.ctrlKey || e.metaKey || e.shiftKey) return;
      e.preventDefault();
      var d = JSON.parse(a.getAttribute("data-meniu-stare"));
      apptMenu.innerHTML = "";
      var h = document.createElement("p");
      h.className = "font-semibold";
      h.textContent = d.ora + " · " + d.nume;
      var st = document.createElement("p");
      st.className = "mb-2 text-mic text-discret";
      st.textContent = "Acum: " + d.stare;
      apptMenu.appendChild(h);
      apptMenu.appendChild(st);
      // „Sunat, nu răspunde”: ticking it makes the appointment blink until the patient confirms.
      if ("nuRaspunde" in d) {
        var nf = document.createElement("form");
        nf.method = "post";
        nf.action = "/admin/programari/" + d.id;
        [["_csrf", csrfCal.value], ["op", "nu-raspunde"], ["inapoi", d.inapoi], ["valoare", "0"]].forEach(function (x) {
          var i = document.createElement("input");
          i.type = "hidden";
          i.name = x[0];
          i.value = x[1];
          nf.appendChild(i);
        });
        var nl = document.createElement("label");
        nl.className = "mb-1 flex min-h-control cursor-pointer items-center gap-2 rounded-control border px-3 font-medium " + (d.nuRaspunde ? "da-alarma border-carmin text-carmin" : "border-linie-control hover:bg-adancit");
        var nc = document.createElement("input");
        nc.type = "checkbox";
        nc.name = "valoare";
        nc.value = "1";
        nc.checked = !!d.nuRaspunde;
        nc.className = "size-5 accent-carmin";
        nc.addEventListener("change", function () { nf.submit(); });
        nl.appendChild(nc);
        nl.appendChild(document.createTextNode(d.nuRaspunde ? "Sunat " + d.nuRaspunde + ", nu răspunde" : "Sunat, nu răspunde"));
        nf.appendChild(nl);
        apptMenu.appendChild(nf);
      }
      Object.keys(d.actiuni).forEach(function (k) {
        var f = document.createElement("form");
        f.method = "post";
        f.action = "/admin/programari/" + d.id;
        [["_csrf", csrfCal.value], ["op", "stare"], ["stare", k], ["inapoi", d.inapoi]].forEach(function (x) {
          var i = document.createElement("input");
          i.type = "hidden";
          i.name = x[0];
          i.value = x[1];
          f.appendChild(i);
        });
        var b = document.createElement("button");
        b.type = "submit";
        b.className = "mt-1.5 flex min-h-control w-full items-center justify-center rounded-control px-3 font-semibold " + (TONE[k] || "border border-linie-control bg-suprafata text-cerneala hover:bg-adancit");
        b.textContent = d.actiuni[k];
        f.appendChild(b);
        apptMenu.appendChild(f);
      });
      if (d.sms) {
        var sf = document.createElement("form");
        sf.method = "post";
        sf.action = "/admin/programari/" + d.id;
        sf.setAttribute("data-confirma", "Trimiteți acum pacientului SMS-ul programării (la " + d.sms + ")?");
        [["_csrf", csrfCal.value], ["op", "sms"], ["inapoi", d.inapoi]].forEach(function (x) {
          var i = document.createElement("input");
          i.type = "hidden";
          i.name = x[0];
          i.value = x[1];
          sf.appendChild(i);
        });
        var sb = document.createElement("button");
        sb.type = "submit";
        sb.className = "mt-1.5 flex min-h-control w-full items-center justify-center rounded-control border border-linie-control bg-suprafata px-3 font-semibold text-cerneala hover:bg-adancit";
        sb.textContent = "Trimiteți SMS acum";
        sf.appendChild(sb);
        apptMenu.appendChild(sf);
      }
      if (d.proceduri) {
        var pr = document.createElement("a");
        pr.href = d.proceduri;
        pr.className = "mt-1.5 flex min-h-control w-full items-center justify-center rounded-control border border-actiune px-3 font-semibold text-actiune hover:bg-menta-pal";
        pr.textContent = "Proceduri efectuate";
        apptMenu.appendChild(pr);
      }
      if (d.alDoilea) {
        var two = document.createElement("a");
        two.href = d.alDoilea;
        two.className = "mt-1.5 flex min-h-control w-full items-center justify-center gap-1 rounded-control border border-linie-control px-3 font-semibold text-cerneala hover:bg-adancit";
        two.textContent = "+ Încă un pacient la aceeași oră";
        apptMenu.appendChild(two);
      }
      var open = document.createElement("a");
      open.href = a.getAttribute("href");
      open.className = "mt-2 flex min-h-control items-center justify-center font-medium text-link underline underline-offset-4";
      open.textContent = "Deschideți programarea";
      apptMenu.appendChild(open);
      apptMenu.hidden = false;
      var r = a.getBoundingClientRect(), mw = apptMenu.offsetWidth, mh = apptMenu.offsetHeight;
      var left = r.right + 8 + mw > window.innerWidth ? Math.max(8, r.left - mw - 8) : r.right + 8;
      apptMenu.style.left = left + "px";
      apptMenu.style.top = Math.max(8, Math.min(window.innerHeight - mh - 8, r.top)) + "px";
      menuFor = a;
      var first = apptMenu.querySelector("button, a");
      if (first) first.focus();
    });
    document.addEventListener("keydown", function (e) {
      if (e.key === "Escape" && !apptMenu.hidden) closeMenu();
    });
    window.addEventListener("scroll", function () { if (!apptMenu.hidden) { apptMenu.hidden = true; menuFor = null; } }, { passive: true });
  }

  // Procedures: choosing one from the price list fills in its price (until the price is typed by
  // hand); a button with data-deschide opens the <details> it names („Adaugă procedură”).
  // The price of the chosen clinic (data-pret-<clinic id>), else the site price; a change of clinic
  // changes it too, until the price is typed by hand.
  var fillPrice = function (sel) {
    var input = document.querySelector(sel.getAttribute("data-pret-sursa"));
    var opt = sel.options[sel.selectedIndex];
    if (!input || !opt) return;
    var clinic = sel.getAttribute("data-pret-clinica") ? document.querySelector(sel.getAttribute("data-pret-clinica")) : null;
    var price = (clinic && clinic.value && opt.getAttribute("data-pret-" + clinic.value)) || opt.getAttribute("data-pret") || "";
    // CAS / Medoc (data-decont): with both prices in the list, the patient's and theirs
    // (data-decont-lista); with one, it is what they pay and the patient pays nothing on top until
    // written. Another service: the CAS / Medoc fields filled in before are emptied.
    var kind = document.querySelector(sel.getAttribute("data-decont-tip") || "#nimic");
    var amount = document.querySelector(sel.getAttribute("data-decont-suma") || "#nimic");
    var decont = opt.getAttribute("data-decont") || "";
    var auto = function (field, value) {
      if (field && (field.value === "" || field.getAttribute("data-auto") === field.value)) {
        field.value = value;
        field.setAttribute("data-auto", field.value);
      }
    };
    var theirs = opt.getAttribute("data-decont-lista");
    if (kind && amount) {
      auto(kind, decont);
      auto(amount, decont ? (theirs !== null ? theirs : price) : "");
      if (decont && theirs === null) price = "0";
    }
    auto(input, price);
    // The service's usual laboratory cost (Servicii și prețuri), until typed by hand.
    auto(document.querySelector(sel.getAttribute("data-lab-in") || "#nimic"), opt.getAttribute("data-lab") || "");
  };
  // A clinic with its own price list (data-liste-clinici): the list shows only its services; the
  // other clinics, the site's. A choice that is not in the list shown is let go.
  var showClinicList = function (sel) {
    var clinic = sel.getAttribute("data-pret-clinica") ? document.querySelector(sel.getAttribute("data-pret-clinica")) : null;
    var lists = (sel.getAttribute("data-liste-clinici") || "").split(",").filter(Boolean);
    if (!clinic || !lists.length) return;
    var own = lists.indexOf(clinic.value) !== -1;
    Array.prototype.forEach.call(sel.querySelectorAll("optgroup"), function (g) {
      var c = g.getAttribute("data-clinica");
      // data-mereu: a list kept only for the panel (Medoc), offered at every clinic.
      var show = g.hasAttribute("data-mereu") || (own ? c === clinic.value : !c);
      g.hidden = !show;
      Array.prototype.forEach.call(g.querySelectorAll("option"), function (o) { o.hidden = !show; o.disabled = !show; });
    });
    var opt = sel.options[sel.selectedIndex];
    if (opt && opt.disabled) sel.value = "";
  };
  Array.prototype.forEach.call(document.querySelectorAll("select[data-liste-clinici]"), showClinicList);
  document.addEventListener("change", function (e) {
    var sel = e.target.closest && e.target.closest("select[data-pret-sursa]");
    if (sel) {
      fillPrice(sel);
      return;
    }
    if (e.target.id) {
      Array.prototype.forEach.call(document.querySelectorAll("select[data-pret-clinica='#" + e.target.id + "']"), function (s) {
        showClinicList(s);
        fillPrice(s);
      });
    }
  });
  document.addEventListener("click", function (e) {
    var b = e.target.closest && e.target.closest("[data-deschide]");
    if (!b) return;
    var d = document.getElementById(b.getAttribute("data-deschide"));
    if (d && d.tagName === "DETAILS") {
      e.preventDefault();
      d.open = true;
      d.scrollIntoView({ behavior: "smooth", block: "start" });
      var f = d.querySelector("select, input:not([type=hidden])");
      if (f) setTimeout(function () { f.focus(); }, 300);
    }
  });

  // A request: why it is lost, only when it is being closed.
  var lost = document.querySelector("[data-motiv-pierdut]");
  if (lost) {
    var showLost = function () {
      var on = document.querySelector("input[name=status]:checked");
      lost.hidden = !on || on.value !== "inchis";
    };
    Array.prototype.forEach.call(document.querySelectorAll("input[name=status]"), function (r) { r.addEventListener("change", showLost); });
    showLost();
  }

  // Absențe: the doctor list only when the absence is a doctor's (not a closed clinic).
  var cineMedic = document.querySelector("[data-cine-medic]");
  if (cineMedic) {
    var cine = document.querySelectorAll("input[name=cine]");
    var showDoctor = function () {
      var on = document.querySelector("input[name=cine]:checked");
      cineMedic.hidden = !!on && on.value === "clinica";
    };
    Array.prototype.forEach.call(cine, function (r) { r.addEventListener("change", showDoctor); });
    showDoctor();
  }

  var focusMe = document.querySelector("[data-autofocus], [role=alert]");
  if (focusMe) focusMe.focus();
})();
