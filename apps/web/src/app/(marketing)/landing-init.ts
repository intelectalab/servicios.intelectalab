/* eslint-disable @typescript-eslint/no-explicit-any, @typescript-eslint/ban-ts-comment -- script de la landing portado tal cual (sin tipos); se revisa en el navegador. */
// @ts-nocheck
import { apiFetch } from "@/lib/api";

export function initLanding() {
  if (typeof window === "undefined") return;
  // Una sola vez por página: en desarrollo React monta dos veces y cada clic se registraba doble
  // (el chat se abría y se cerraba en el mismo clic).
  const marker = document.getElementById("blocks") || document.body;
  if (marker.dataset.landingInit === "1") return;
  marker.dataset.landingInit = "1";

  const $ = (s: string, r: any = document) => r.querySelector(s);
  const $$ = (s: string, r: any = document) => [...r.querySelectorAll(s)];
  const store = {
    get(k: string) {
      try {
        return localStorage.getItem(k);
      } catch (e) {
        return null;
      }
    },
    set(k: string, v: string) {
      try {
        localStorage.setItem(k, v);
      } catch (e) {}
    },
  };
  let lastFocus: any = null;

  /* Always ensure ms-ok is present so icons render immediately */
  document.documentElement.classList.add("ms-ok");

  /* Icon font guard */
  function msProbe() {
    const s = document.createElement("span");
    s.textContent = "check_circle";
    s.style.cssText =
      'position:absolute;visibility:hidden;font-family:"Material Symbols Outlined";font-size:20px;white-space:nowrap;font-feature-settings:"liga"';
    document.body.appendChild(s);
    const ok = s.offsetWidth < 32;
    s.remove();
    document.documentElement.classList.add("ms-ok");
    return ok;
  }
  try {
    (document.fonts && document.fonts.ready
      ? document.fonts.ready
      : Promise.resolve()
    ).then(() => {
      msProbe();
    });
  } catch (e) {
    msProbe();
  }

  /* Theme Toggle (Claro / Oscuro) - sincronización pasiva con React */
  const themeBtn = $("#theme-toggle");
  function syncThemeAttributes(theme: string) {
    if (themeBtn) {
      themeBtn.setAttribute(
        "title",
        theme === "dark" ? "Cambiar a tema claro" : "Cambiar a tema oscuro"
      );
      themeBtn.setAttribute(
        "aria-label",
        theme === "dark" ? "Cambiar a tema claro" : "Cambiar a tema oscuro"
      );
    }
  }

  const initialTheme =
    document.documentElement.dataset.theme || store.get("theme") || "light";
  syncThemeAttributes(initialTheme);

  /* Mobile nav */
  const burger = $("#burger");
  const mnav = $("#mnav");
  function setNav(o: boolean) {
    if (!mnav || !burger) return;
    mnav.hidden = !o;
    burger.setAttribute("aria-expanded", String(o));
    const icon = burger.querySelector(".ms");
    if (icon) icon.textContent = o ? "close" : "menu";
  }
  if (burger) {
    burger.addEventListener("click", () => setNav(mnav ? mnav.hidden : false));
  }
  $$("#mnav a").forEach((a: any) =>
    a.addEventListener("click", () => setNav(false))
  );

  $$(".lang button").forEach((b: any) =>
    b.addEventListener("click", () =>
      $$(".lang button").forEach((x: any) =>
        x.setAttribute("aria-pressed", String(x === b))
      )
    )
  );

  /* Modals */
  const demoFoot =
    '<button class="btn btn-secondary" type="button" data-close>Cancelar</button><button class="btn btn-orange" type="submit">Solicitar demo</button>';
  const lrFoot =
    '<button class="btn btn-ghost" type="button" data-lr-lookup style="margin-right:auto">Consultar una hoja</button><button class="btn btn-secondary" type="button" data-close>Cancelar</button><button class="btn btn-orange" type="submit">Registrar hoja de reclamación</button>';
  const lrLookupFoot =
    '<button class="btn btn-ghost" type="button" data-lr-back style="margin-right:auto">Registrar una hoja</button><button class="btn btn-secondary" type="button" data-close>Cerrar</button><button class="btn btn-orange" type="button" data-lr-query>Consultar</button>';
  // Hoja registrada o consultada: para la constancia en PDF.
  let lrSheet: any = null;
  function resetForm(f: any, foot: string) {
    f.reset();
    f.querySelector("[data-form]").hidden = false;
    f.querySelector("[data-done]").hidden = true;
    f.querySelector("[data-foot]").innerHTML = foot;
  }
  function finish(f: any) {
    f.querySelector("[data-form]").hidden = true;
    f.querySelector("[data-done]").hidden = false;
    f.querySelector("[data-foot]").innerHTML =
      '<button class="btn btn-orange" type="button" data-close>Cerrar</button>';
  }

  function openModal(id: string) {
    const m = document.getElementById(id);
    if (!m) return;
    $$(".overlay").forEach((o: any) => (o.hidden = true));
    if (id === "m-demo") {
      const f = $("#f-demo");
      if (f && f.querySelector("[data-form]").hidden) resetForm(f, demoFoot);
      // Fecha preferida: desde mañana y hasta 3 meses (lo confirma el consultor).
      const d7: any = $("#d7");
      if (d7) {
        const day = (n: number) => { const d = new Date(); d.setDate(d.getDate() + n); return d.toLocaleDateString("en-CA"); };
        d7.min = day(1);
        d7.max = day(89);
      }
    }
    if (id === "m-lr") {
      const f = $("#f-lr");
      if (f && f.querySelector("[data-form]").hidden) resetForm(f, lrFoot);
      // El número lo asigna el sistema al registrar (correlativo); aquí solo la fecha.
      const numEl = $("#lr-num");
      if (numEl) numEl.textContent = "Se asigna al registrar · " + new Date().toLocaleDateString("es-PE");
      const lookup: any = f && f.querySelector("[data-lookup]");
      if (lookup && !lookup.hidden) { lookup.hidden = true; f.querySelector("[data-form]").hidden = false; f.querySelector("[data-foot]").innerHTML = lrFoot; }
      apiFetch("/v1/public/complaints/info").then((info: any) => {
        const prov: any = $("#lr-prov"); const ruc: any = $("#lr-ruc");
        if (prov && info?.provider?.name) prov.textContent = info.provider.name;
        if (ruc && info?.provider?.ruc) ruc.textContent = info.provider.ruc;
      }).catch(() => undefined);
    }
    lastFocus = document.activeElement;
    m.hidden = false;
    document.body.style.overflow = "hidden";
    const f: any = m.querySelector("input,select,textarea,button");
    if (f) f.focus();
  }

  function closeModals() {
    const clip: any = document.getElementById("clip-v");
    if (clip && !clip.paused) clip.pause();
    $$(".overlay").forEach((o: any) => (o.hidden = true));
    document.body.style.overflow = "";
    if (lastFocus && lastFocus.focus) lastFocus.focus();
  }

  // Tarjetas de videos cortos: cada una abre su video (public/videos/{clave}.mp4) en el mismo modal.
  document.addEventListener("click", (e: any) => {
    const card = e.target?.closest?.("[data-clip]");
    if (!card) return;
    const key = card.dataset.clip;
    const v: any = document.getElementById("clip-v");
    const t: any = document.getElementById("t-clip");
    if (t) t.textContent = card.querySelector("b")?.textContent || "Video";
    if (v && v.dataset.key !== key) {
      v.dataset.key = key;
      v.poster = "/videos/" + key + ".jpg";
      v.src = "/videos/" + key + ".mp4";
    }
    if (v) setTimeout(() => v.play().catch(() => undefined), 150);
  }, true);

  document.addEventListener("click", (e: any) => {
    const o = e.target?.closest?.("[data-open]");
    if (o) {
      e.preventDefault();
      setNav(false);
      openModal(o.dataset.open);
      return;
    }
    const s = e.target?.closest?.("[data-swap]");
    if (s) {
      openModal(s.dataset.swap);
      return;
    }
    if (e.target?.closest?.("[data-close]")) {
      closeModals();
      return;
    }
    if (e.target?.classList?.contains("overlay")) {
      closeModals();
      return;
    }
    const l = e.target?.closest?.("[data-legal]");
    if (l) {
      e.preventDefault();
      openModal("m-legal");
      showTab(l.dataset.legal);
    }
  });

  document.addEventListener("keydown", (e: any) => {
    if (e.key !== "Escape") return;
    if ($$(".overlay").some((o: any) => !o.hidden)) closeModals();
    else if ($("#chatbox") && !$("#chatbox").hidden) toggleChat(false);
  });

  function showTab(k: string) {
    $$("#m-legal [data-tab]").forEach((t: any) =>
      t.setAttribute("aria-selected", String(t.dataset.tab === k))
    );
    $$("#m-legal [data-pane]").forEach(
      (p: any) => (p.hidden = p.dataset.pane !== k)
    );
  }
  $$("#m-legal [data-tab]").forEach((t: any) =>
    t.addEventListener("click", () => showTab(t.dataset.tab))
  );

  // «Solicitar demo»: la solicitud llega a la consola (Solicitudes de demo) y avisa a la plataforma.
  const fDemo: any = $("#f-demo");
  if (fDemo)
    fDemo.addEventListener("submit", async (e: any) => {
      e.preventDefault();
      const field = (id: string) => ((document.getElementById(id) as any)?.value || "").trim();
      const err: any = $("#d-err");
      if (err) err.hidden = true;
      if (!fDemo.reportValidity()) return;
      const submit: any = fDemo.querySelector("[data-foot] button[type=submit]");
      if (submit) submit.disabled = true;
      const mod: any = fDemo.querySelector('input[name="dmod"]:checked');
      try {
        await apiFetch("/v1/public/demo-requests", {
          method: "POST",
          body: JSON.stringify({
            contact_name: field("d1"), company: field("d2"), email: field("d3"), phone: field("d4"),
            team_size: field("d5"), interest: field("d6"), modality: mod ? mod.value : "VIDEO",
            preferred_date: field("d7") || null, preferred_slot: field("d8") || null, message: field("d9"),
            consent: Boolean((document.getElementById("d-ok") as any)?.checked), website: field("d-hp"),
          }),
        });
        finish(fDemo);
      } catch (ex: any) {
        if (err) {
          err.textContent = ex?.status === 429
            ? "Ya recibimos varias solicitudes desde su conexión. Inténtelo de nuevo en unos minutos."
            : ex?.errors ? (Object.values(ex.errors)[0] as any)?.[0] : "No se pudo enviar la solicitud. Inténtelo de nuevo en unos minutos.";
          err.hidden = false;
        }
        if (submit) submit.disabled = false;
      }
    });

  // Libro de Reclamaciones: la hoja se registra en el sistema con su número correlativo (Ley 29571).
  const fLr: any = $("#f-lr");
  const val = (id: string) => ((document.getElementById(id) as any)?.value || "").trim();
  if (fLr) {
    fLr.addEventListener("submit", async (e: any) => {
      e.preventDefault();
      const err: any = $("#lr-err");
      if (err) err.hidden = true;
      if (!fLr.reportValidity()) return;
      const submit: any = fLr.querySelector("[data-foot] button[type=submit]");
      if (submit) submit.disabled = true;
      const kind: any = fLr.querySelector('input[name="tipo"]:checked');
      try {
        const sheet: any = await apiFetch("/v1/public/complaints", {
          method: "POST",
          body: JSON.stringify({
            consumer_name: val("l1"), consumer_document: val("l2"), consumer_email: val("l3"), consumer_phone: val("l4"),
            consumer_address: val("l5"), guardian: val("l5b"), item_type: val("l6"), amount: val("l7").replace(",", ".") || null,
            item_description: val("l8"), kind: kind && kind.value === "Queja" ? "QUEJA" : "RECLAMO", detail: val("l9"), request: val("l10"),
            declared: Boolean((document.getElementById("lr-ok") as any)?.checked), website: val("lr-hp"),
          }),
        });
        lrSheet = sheet;
        const codeEl = $("#lr-code");
        if (codeEl) codeEl.textContent = sheet.code;
        const copy: any = $("#lr-copy");
        if (copy) {
          const due = new Date(sheet.due_date + "T12:00:00-05:00").toLocaleDateString("es-PE");
          copy.textContent = (sheet.copy_sent ? "Enviamos una copia a " + sheet.consumer.email + ". " : "Descargue la constancia: es su copia de la hoja. ")
            + "Le responderemos a más tardar el " + due + ". Conserve el código para el seguimiento.";
        }
        finish(fLr);
      } catch (ex: any) {
        if (err) {
          err.textContent = ex?.errors ? (Object.values(ex.errors)[0] as any)?.[0] : "No se pudo registrar la hoja. Inténtelo de nuevo en unos minutos.";
          err.hidden = false;
        }
        if (submit) submit.disabled = false;
      }
    });
    fLr.addEventListener("click", async (e: any) => {
      if (e.target.closest("[data-lr-pdf]") && lrSheet) {
        const { downloadComplaintPdf } = await import("@/lib/complaint-pdf");
        await downloadComplaintPdf(lrSheet);
      }
      if (e.target.closest("[data-lr-lookup]")) {
        fLr.querySelector("[data-form]").hidden = true;
        fLr.querySelector("[data-done]").hidden = true;
        fLr.querySelector("[data-lookup]").hidden = false;
        fLr.querySelector("[data-foot]").innerHTML = lrLookupFoot;
        (document.getElementById("lr-q-code") as any)?.focus();
      }
      if (e.target.closest("[data-lr-back]")) {
        fLr.querySelector("[data-lookup]").hidden = true;
        fLr.querySelector("[data-form]").hidden = false;
        fLr.querySelector("[data-foot]").innerHTML = lrFoot;
      }
      if (e.target.closest("[data-lr-query]")) {
        const qErr: any = $("#lr-q-err"); const out: any = $("#lr-q-result");
        if (qErr) qErr.hidden = true;
        if (out) out.hidden = true;
        try {
          const sheet: any = await apiFetch("/v1/public/complaints/lookup", { method: "POST", body: JSON.stringify({ code: val("lr-q-code"), document: val("lr-q-doc") }) });
          lrSheet = sheet;
          if (out) {
            out.innerHTML = "";
            const head = document.createElement("b");
            head.textContent = sheet.code + " · " + sheet.kind_label + " · " + (sheet.status === "ANSWERED" ? "Respondida" : "Pendiente de respuesta");
            const meta = document.createElement("span");
            meta.textContent = "Registrada el " + new Date(sheet.created_at).toLocaleDateString("es-PE") + (sheet.status === "ANSWERED" ? "" : " · se responde a más tardar el " + new Date(sheet.due_date + "T12:00:00-05:00").toLocaleDateString("es-PE"));
            out.append(head, meta);
            if (sheet.response) { const r = document.createElement("div"); r.className = "resp"; r.textContent = sheet.response; out.append(r); }
            const pdf = document.createElement("button"); pdf.type = "button"; pdf.className = "btn btn-secondary btn-sm"; pdf.style.marginTop = "10px";
            pdf.setAttribute("data-lr-pdf", ""); pdf.textContent = "Descargar constancia (PDF)";
            out.append(pdf);
            out.hidden = false;
          }
        } catch (ex: any) {
          if (qErr) { qErr.textContent = ex?.status === 404 ? "No encontramos una hoja con ese código y documento." : (ex?.errors ? (Object.values(ex.errors)[0] as any)?.[0] : "No se pudo consultar. Inténtelo de nuevo."); qErr.hidden = false; }
        }
      }
    });
  }

  // Boletín: guarda el correo con su aceptación (Ley 29733); la respuesta no revela si ya estaba.
  const fNews: any = $("#f-news");
  if (fNews)
    fNews.addEventListener("submit", async (e: any) => {
      e.preventDefault();
      const msg: any = fNews.querySelector(".news-msg");
      const btn: any = fNews.querySelector("button[type=submit]");
      const email = (fNews.elements.email?.value || "").trim();
      const consent = Boolean(fNews.elements.consent?.checked);
      const show = (text: string, err = false) => { if (msg) { msg.textContent = text; msg.hidden = false; msg.classList.toggle("err", err); } };
      if (!email || !/^[^@\s]+@[^@\s]+\.[^@\s]+$/.test(email)) return show("Escribe un correo válido.", true);
      if (!consent) return show("Marca la casilla para aceptar recibir el boletín.", true);
      if (btn) btn.disabled = true;
      try {
        const res: any = await apiFetch("/v1/public/blog/newsletter", {
          method: "POST", body: JSON.stringify({ email, consent: true, website: fNews.elements.website?.value || "" }),
        });
        fNews.innerHTML = '<span class="chip ok" style="height:auto;padding:10px 12px"><span class="ms" style="font-size:16px">check</span></span>';
        const chip: any = fNews.querySelector(".chip");
        if (chip) chip.append(res?.message || "Listo: recibirás el boletín una vez al mes.");
      } catch (err: any) {
        show(err?.errors ? (Object.values(err.errors)[0] as any)?.[0] : "No se pudo registrar. Inténtalo de nuevo en unos minutos.", true);
        if (btn) btn.disabled = false;
      }
    });

  /* Module filter */
  $$("[data-f]").forEach((b: any) =>
    b.addEventListener("click", () => {
      const f = b.dataset.f;
      $$("[data-f]").forEach((x: any) =>
        x.setAttribute("aria-pressed", String(x === b))
      );
      $$(".mod").forEach((m: any) => {
        m.hidden = !(f === "all" || m.dataset.cat === f);
      });
    })
  );

  /* FAQ */
  $$(".faq-q").forEach((q: any) =>
    q.addEventListener("click", () => {
      const it = q.parentElement;
      const open = !it.classList.contains("open");
      $$(".faq-item").forEach((i: any) => {
        i.classList.remove("open");
        i.querySelector(".faq-q")?.setAttribute("aria-expanded", "false");
      });
      if (open) {
        it.classList.add("open");
        q.setAttribute("aria-expanded", "true");
      }
    })
  );

  /* Billing */
  $$("[data-bill]").forEach((b: any) =>
    b.addEventListener("click", () => {
      const a = b.dataset.bill === "a";
      const prices = $$(".price b[data-m]");
      const notes = $$("[data-note]");
      $$("[data-bill]").forEach((x: any) =>
        x.setAttribute("aria-pressed", String(x === b))
      );
      prices.forEach((p: any, i: number) => {
        p.textContent = "$" + (a ? p.dataset.a : p.dataset.m);
        if (notes[i]) {
          notes[i].textContent = a
            ? "Pago anual de $" +
              (Number(p.dataset.m) * 10).toLocaleString("en-US") +
              " + IGV"
            : "";
        }
      });
    })
  );

  /* Chat */
  const box = $("#chatbox");
  const fab = $("#fab-chat");
  const body = $("#chat-body");
  function toggleChat(force?: boolean) {
    if (!box || !fab) return;
    const o = typeof force === "boolean" ? force : box.hidden;
    box.hidden = !o;
    const fabLr = $(".fab-lr");
    if (fabLr) fabLr.hidden = o;
    fab.setAttribute("aria-expanded", String(o));
    const fabIc = $("#fab-ic");
    if (fabIc) fabIc.textContent = o ? "close" : "forum";
    fab.classList.toggle("open", o);
    if (o) {
      const chatIn = $("#chat-input");
      if (chatIn) chatIn.focus();
    }
  }

  if (fab) fab.addEventListener("click", () => toggleChat());
  const chatX = $("#chat-x");
  if (chatX) chatX.addEventListener("click", () => toggleChat(false));
  const faqChat = $("#faq-chat");
  if (faqChat) faqChat.addEventListener("click", () => toggleChat(true));
  $$("[data-chat]").forEach((b: any) =>
    b.addEventListener("click", () => toggleChat(true))
  );

  const replies: Record<string, string> = {
    demo: "Con gusto. Puede elegir fecha en el formulario de demo; la sesión dura 30 minutos.",
    precio:
      "Servicios desde $299 y Empresa desde $499 al mes, más IGV. En pago anual, dos meses son gratis.",
    sunat:
      "Emitimos facturas, boletas y notas en UBL 2.1, con CDR y detracciones. Sin cobro por comprobante.",
    migr: "Entregamos plantillas de importación y un consultor acompaña la carga y la cuadra con los saldos de su contabilidad.",
  };

  function add(t: string, who: string) {
    if (!body) return;
    const d = document.createElement("div");
    d.className = "msg " + who;
    d.textContent = t;
    body.appendChild(d);
    body.scrollTop = body.scrollHeight;
  }

  // Canales reales de la plataforma (consola → Configuración). El chat no promete respuestas que no
  // llegan a nadie: lo que no responde al instante sigue por WhatsApp, con la consulta ya escrita.
  let contact: { whatsapp: string | null; email: string | null; schedule: string | null } | null = null;
  let lastQuestion = "";

  function waLink(text: string) {
    if (!contact || !contact.whatsapp) return null;
    const msg = text ? "Hola, vengo de la web de IntelectaERP. " + text : "Hola, vengo de la web de IntelectaERP y quiero más información.";
    return "https://wa.me/" + contact.whatsapp + "?text=" + encodeURIComponent(msg);
  }

  function refreshWhatsApp() {
    const a: any = $("#chat-wa");
    if (!a) return;
    const href = waLink(lastQuestion);
    a.hidden = !href;
    if (href) a.href = href;
  }

  apiFetch("/v1/public/contact")
    .then((data: any) => {
      contact = data && data.contact ? data.contact : null;
      refreshWhatsApp();
      const alt: any = $("#chat-alt");
      if (alt && contact && (contact.email || contact.schedule)) {
        const mail: any = $("#chat-mail");
        const hours: any = $("#chat-hours");
        if (mail) mail.textContent = contact.email || "";
        if (hours) hours.textContent = contact.schedule || "";
        alt.hidden = false;
      }
    })
    .catch(() => undefined);

  function answer(t: string) {
    const l = t.toLowerCase();
    const k = Object.keys(replies).find((key) => l.includes(key));
    lastQuestion = t;
    refreshWhatsApp();
    setTimeout(() => {
      const href = waLink(t);
      add(
        k
          ? replies[k]
          : href
            ? "Para que le responda una persona del equipo, continúe por WhatsApp con el botón de abajo: su consulta ya va escrita."
            : "Para que le responda una persona del equipo, escríbanos al correo de abajo o pida una demo.",
        "bot"
      );
      if (k === "demo" && body) {
        const b = document.createElement("div");
        b.className = "quick";
        b.innerHTML =
          '<button type="button" data-open="m-demo">Abrir formulario de demo</button>';
        body.appendChild(b);
        body.scrollTop = body.scrollHeight;
      }
    }, 450);
  }

  const quick = $("#quick");
  if (quick)
    quick.addEventListener("click", (e: any) => {
      const b = e.target.closest("button");
      if (!b) return;
      add(b.textContent, "me");
      answer(b.textContent);
    });

  const chatForm = $("#chat-form");
  if (chatForm)
    chatForm.addEventListener("submit", (e: any) => {
      e.preventDefault();
      const i = $("#chat-input");
      const v = i ? i.value.trim() : "";
      if (!v) return;
      add(v, "me");
      if (i) i.value = "";
      answer(v);
    });

  /* Cookies */
  const ck = $("#cookie");
  if (ck && !store.get("ie-cookies")) ck.hidden = false;
  $$("[data-cookie]").forEach((b: any) =>
    b.addEventListener("click", () => {
      store.set("ie-cookies", b.dataset.cookie);
      if (ck) ck.hidden = true;
    })
  );

  /* ===== EDITOR DE BLOQUES (SUPERADMIN & MODO EDICIÓN) ===== */
  // El orden y los bloques ocultos los define el superadmin y se guardan en la plataforma: todos los
  // visitantes ven lo mismo. Antes quedaban en el localStorage de quien editaba.
  const host = $("#blocks");
  const DEFAULT = $$("#blocks > [data-block]").map((b: any) => b.dataset.block);
  let blockState = { order: DEFAULT.slice(), hidden: [] };
  let canSave = false;
  let saveTimer: any = null;

  function setSaveStatus(text: string) {
    const el: any = $("#b-status");
    if (el) el.textContent = text;
  }

  function scheduleSave() {
    if (!canSave) return;
    clearTimeout(saveTimer);
    setSaveStatus("Guardando…");
    saveTimer = setTimeout(async () => {
      try {
        await apiFetch("/v1/superadmin/landing-blocks", {
          method: "PUT",
          body: JSON.stringify({ order: blockState.order, hidden: blockState.hidden }),
        });
        setSaveStatus("Guardado: todos los visitantes ven este orden.");
      } catch (e) {
        setSaveStatus("No se pudo guardar. Revisa tu sesión de superadmin e inténtalo de nuevo.");
      }
    }, 600);
  }

  function applyBlocks() {
    if (!host) return;
    const known = new Set(DEFAULT);
    blockState.order = blockState.order.filter((k: string) => known.has(k));
    DEFAULT.forEach((k: string) => {
      if (!blockState.order.includes(k)) blockState.order.push(k);
    });
    blockState.order.forEach((k: string) => {
      const el = host.querySelector('[data-block="' + k + '"]');
      if (el) {
        host.appendChild(el);
        el.hidden = blockState.hidden.includes(k);
      }
    });
    renderBlockList();
  }

  function flashBlock(k: string) {
    if (!host) return;
    const el = host.querySelector('[data-block="' + k + '"]');
    if (!el || el.hidden) return;
    el.classList.add("flash");
    setTimeout(() => el.classList.remove("flash"), 700);
  }

  function moveBlock(k: string, dir: number) {
    const i = blockState.order.indexOf(k);
    const j = i + dir;
    if (j < 0 || j >= blockState.order.length) return;
    [blockState.order[i], blockState.order[j]] = [
      blockState.order[j],
      blockState.order[i],
    ];
    applyBlocks();
    scheduleSave();
    flashBlock(k);
    const btn: any = $(
      '#blist [data-k="' + k + '"] [data-mv="' + dir + '"]'
    );
    if (btn && !btn.disabled) btn.focus();
  }

  let dragKey: any = null;

  function renderBlockList() {
    const ul = $("#blist");
    if (!ul || !host) return;
    ul.innerHTML = "";
    blockState.order.forEach((k: string, i: number) => {
      const el: any = host.querySelector('[data-block="' + k + '"]');
      if (!el) return;
      const off = blockState.hidden.includes(k);
      const li = document.createElement("li");
      li.className = "bitem" + (off ? " off" : "");
      li.draggable = true;
      li.dataset.k = k;
      li.innerHTML =
        '<span class="ms grip">drag_indicator</span><span class="bn"></span><span class="bact"><button type="button" class="ib" data-mv="-1" aria-label="Subir"><span class="ms">arrow_upward</span></button><button type="button" class="ib" data-mv="1" aria-label="Bajar"><span class="ms">arrow_downward</span></button><button type="button" class="ib' +
        (off ? "" : " on") +
        '" data-vis aria-pressed="' +
        (!off) +
        '" aria-label="Mostrar u ocultar"><span class="ms">' +
        (off ? "visibility_off" : "visibility") +
        "</span></button></span>";

      const nameText = document.createTextNode(el.dataset.name || k);
      const smallText = document.createElement("small");
      smallText.textContent = i + 1 + "° bloque" + (off ? " · oculto" : "");
      li.querySelector(".bn")?.append(nameText, smallText);

      const upBtn: any = li.querySelector('[data-mv="-1"]');
      if (upBtn) upBtn.disabled = i === 0;
      const downBtn: any = li.querySelector('[data-mv="1"]');
      if (downBtn) downBtn.disabled = i === blockState.order.length - 1;

      upBtn?.addEventListener("click", () => moveBlock(k, -1));
      downBtn?.addEventListener("click", () => moveBlock(k, 1));

      li.querySelector("[data-vis]")?.addEventListener("click", () => {
        blockState.hidden = off
          ? blockState.hidden.filter((x: string) => x !== k)
          : blockState.hidden.concat(k);
        applyBlocks();
        scheduleSave();
        flashBlock(k);
      });

      li.querySelector(".bn")?.addEventListener("click", () => {
        const target: any = host.querySelector('[data-block="' + k + '"]');
        if (target && !target.hidden) {
          target.scrollIntoView({ behavior: "smooth", block: "start" });
          flashBlock(k);
        }
      });

      li.addEventListener("dragstart", (ev: any) => {
        dragKey = k;
        li.classList.add("dragging");
        try {
          ev.dataTransfer.setData("text/plain", k);
          ev.dataTransfer.effectAllowed = "move";
        } catch (e) {}
      });

      li.addEventListener("dragend", () => {
        li.classList.remove("dragging");
        $$(".bitem.over").forEach((x: any) => x.classList.remove("over"));
      });

      li.addEventListener("dragover", (ev: any) => {
        ev.preventDefault();
        li.classList.add("over");
      });

      li.addEventListener("dragleave", () => li.classList.remove("over"));

      li.addEventListener("drop", (ev: any) => {
        ev.preventDefault();
        if (!dragKey || dragKey === k) return;
        const from = blockState.order.indexOf(dragKey);
        blockState.order.splice(from, 1);
        const to = blockState.order.indexOf(k);
        blockState.order.splice(from <= to ? to + 1 : to, 0, dragKey);
        const moved = dragKey;
        dragKey = null;
        applyBlocks();
        scheduleSave();
        flashBlock(moved);
      });

      ul.appendChild(li);
    });
  }

  const drawer = $("#drawer");
  const efab = $("#edit-fab");

  function setDrawer(o: boolean) {
    if (!drawer || !efab) return;
    drawer.hidden = !o;
    efab.setAttribute("aria-expanded", String(o));
    if (o) {
      renderBlockList();
      const xBtn: any = $("#drawer-x");
      if (xBtn) xBtn.focus();
    }
  }

  if (efab) {
    efab.addEventListener("click", () =>
      setDrawer(drawer ? drawer.hidden : false)
    );
  }

  const drawerX = $("#drawer-x");
  if (drawerX) drawerX.addEventListener("click", () => setDrawer(false));

  const bReset = $("#b-reset");
  if (bReset) {
    bReset.addEventListener("click", () => {
      blockState = { order: DEFAULT.slice(), hidden: [] };
      applyBlocks();
      scheduleSave();
    });
  }

  document.addEventListener("keydown", (e: any) => {
    if (
      e.key === "Escape" &&
      drawer &&
      !drawer.hidden &&
      $$(".overlay").every((o: any) => o.hidden)
    ) {
      setDrawer(false);
    }
  });

  // Detect superadmin or explicit edit mode query parameter (?edit=1 / #editar)
  const isEditMode =
    window.location.hash.includes("editar") ||
    window.location.search.includes("edit=1");

  // Solo con sesión de superadmin (cookie de la consola o usuario guardado): ?edit=1 por sí solo no abre el editor.
  let isSuperadmin = false;
  try {
    const isPlatformCookie = document.cookie
      .split("; ")
      .some((c) => c === "auth_scope=platform");
    if (isPlatformCookie) {
      isSuperadmin = true;
    } else {
      const rawUser =
        store.get("erp_user") ||
        store.get("user") ||
        store.get("auth_user");
      if (rawUser) {
        const parsed = JSON.parse(rawUser);
        if (parsed?.is_super_admin === true || parsed?.role === "SUPERADMIN") {
          isSuperadmin = true;
        }
      }
    }
  } catch (e) {}

  if (efab) {
    // Only show button if user is genuinely superadmin or explicitly requested edit mode
    efab.hidden = !isSuperadmin;
    if (isEditMode && isSuperadmin) {
      setDrawer(true);
    }
  }
  canSave = isSuperadmin;
  if (drawer && isSuperadmin && !$("#b-status")) {
    const status = document.createElement("p");
    status.id = "b-status";
    status.setAttribute("role", "status");
    status.style.cssText = "margin:8px 0 0;font-size:12.5px;opacity:.8";
    status.textContent = "Los cambios se guardan solos y los ven todos los visitantes.";
    ($("#blist")?.parentElement || drawer).appendChild(status);
  }

  applyBlocks();
  // Desde el blog (/blog): «Solicitar demo» llega con #solicitar-demo y abre el formulario.
  if (window.location.hash === "#solicitar-demo") {
    const open: any = document.querySelector('[data-open="m-demo"]');
    if (open) setTimeout(() => open.click(), 300);
  }
  // Lo que definió el superadmin (sin configuración, el orden de siempre).
  apiFetch("/v1/public/landing-blocks")
    .then((data) => {
      const saved = data && data.blocks;
      if (saved && Array.isArray(saved.order)) {
        blockState = { order: saved.order.slice(), hidden: Array.isArray(saved.hidden) ? saved.hidden.slice() : [] };
        applyBlocks();
      }
    })
    .catch(() => undefined);
}
