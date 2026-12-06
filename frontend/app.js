"use strict";

const THEME_STORAGE_KEY = "nimble_ltc_theme_2026_v2";
const LEGACY_THEME_STORAGE_KEY = "inhab_ltc_theme";

function readThemePreference() {
  try {
    const stored = window.localStorage.getItem(THEME_STORAGE_KEY);
    if (stored === "dark" || stored === "light") return stored;
  } catch (_error) {}
  return "dark";
}

function updateThemeToggle(theme) {
  const button = document.getElementById("theme-toggle");
  if (!button) return;
  const isDark = theme === "dark";
  const isDanish = document.documentElement.lang === "da";
  const targetLabel = isDark
    ? (isDanish ? "Skift til lyst tema" : "Switch to light mode")
    : (isDanish ? "Skift til mørkt tema" : "Switch to dark mode");
  button.setAttribute("aria-pressed", isDark ? "true" : "false");
  button.setAttribute("aria-label", targetLabel);
  button.setAttribute("title", targetLabel);
}

function applyTheme(theme, persist = false) {
  const nextTheme = theme === "light" ? "light" : "dark";
  document.documentElement.dataset.ltcTheme = nextTheme;
  document.documentElement.style.colorScheme = nextTheme;
  if (persist) {
    try { window.localStorage.setItem(THEME_STORAGE_KEY, nextTheme); } catch (_error) {}
  }
  const themeColor = document.querySelector('meta[name="theme-color"]');
  if (themeColor) themeColor.setAttribute("content", nextTheme === "dark" ? "#02060d" : "#eef5fb");
  updateThemeToggle(nextTheme);
}

function initThemeToggle() {
  applyTheme(readThemePreference());
  const button = document.getElementById("theme-toggle");
  if (!button || button.dataset.themeBound === "1") return;
  button.dataset.themeBound = "1";
  button.addEventListener("click", () => {
    const current = document.documentElement.dataset.ltcTheme === "light" ? "light" : "dark";
    applyTheme(current === "dark" ? "light" : "dark", true);
  });
}

window.addEventListener("storage", (event) => {
  if (event.key === THEME_STORAGE_KEY && (event.newValue === "dark" || event.newValue === "light")) applyTheme(event.newValue);
});

const isStandaloneApp =
  window.matchMedia?.("(display-mode: standalone)").matches === true ||
  window.navigator.standalone === true;
document.documentElement.classList.toggle("is-standalone", isStandaloneApp);

const config = window.NIMBLE_LTC_CONFIG || {};
/* Vundet, tabt og ikke relevant: en henvendelse ingen skal foretage sig mere ved. */
const LUKKEDE_STATUSSER = ["won", "lost", "not_relevant"];
// Interface language = the user's personal frontend choice (uiLocale),
// independent of the economic locale used for currency/VAT/documents.
const uiLocale = String(config.uiLocale || config.economic?.locale || "en_US");
const isDanishLocale = uiLocale === "da_DK";
// Customer documents (invoices/quotes) follow the economic/document locale,
// which is a separate company setting from the interface language.
const businessIsDanish = String(config.economic?.locale || "en_US") === "da_DK";
const localeText = (english, danish) => isDanishLocale ? danish : english;
let invoicePreviewCollapsed = false;
const uiDateLocale = isDanishLocale ? "da-DK" : "en-GB";
const API = String(config.apiBase || "/wp-json/nimble-ltc/v1").replace(
  /\/+$/,
  "",
);

/*
 * Saet en REST-sti sammen med API-roden - ogsaa naar roden selv er en
 * forespoergselsstreng.
 *
 * rest_url() giver "https://site/wp-json/nimble-ltc/v1" paa et site med paene
 * permalinks, men "https://site/index.php?rest_route=/nimble-ltc/v1" naar
 * permalinks staar paa Plain. I det andet tilfaelde ligger ruten *inde i* en
 * parameter, og saa maa alt efter den haenges paa med & - ikke med ?.
 *
 * Foer blev stien bare limet paa, saa "/customers?per_page=250" gav
 * "...rest_route=/nimble-ltc/v1/customers?per_page=250". Et ? adskiller ikke
 * noget inde i en forespoergselsstreng, saa hele halen blev en del af
 * rutenavnet, WordPress fandt ingen rute ved det navn og svarede 404
 * "No route was found matching the URL and request method."
 *
 * Det ramte praecis de kald der baerer parametre - lister, filtre, datoer -
 * mens kald uden parametre gik igennem. Derfor saa appen ud til at virke
 * halvt. Maalt paa customer1: /accounting (ingen parametre) naaede frem og
 * svarede 422, mens /reports?from=... og /calendar?from=... gav 404.
 */
const API_ROUTE_IS_PARAM = /[?&]rest_route=/.test(API);

function apiUrl(path) {
  const raw = String(path);
  const cut = raw.indexOf("?");
  const route = cut === -1 ? raw : raw.slice(0, cut);
  const query = cut === -1 ? "" : raw.slice(cut + 1);
  if (!query) return API + route;
  return API + route + (API_ROUTE_IS_PARAM ? "&" : "?") + query;
}
const DOCUMENT_BASE = String(
  config.documentBase || "/nimble-ltc/invoices",
).replace(/\/+$/, "");
const UI_PRO_ACTIVE = Boolean(config.addon?.proActive);
const CSRF_STORAGE_KEY = "nimble_ltc_csrf";
const LEGACY_CSRF_STORAGE_KEY = "inhab_ltc_csrf";
let csrf =
  localStorage.getItem(CSRF_STORAGE_KEY) ||
  sessionStorage.getItem(CSRF_STORAGE_KEY) ||
  localStorage.getItem(LEGACY_CSRF_STORAGE_KEY) ||
  sessionStorage.getItem(LEGACY_CSRF_STORAGE_KEY) ||
  "";
if (csrf) {
  localStorage.setItem(CSRF_STORAGE_KEY, csrf);
  sessionStorage.setItem(CSRF_STORAGE_KEY, csrf);
  localStorage.removeItem(LEGACY_CSRF_STORAGE_KEY);
  sessionStorage.removeItem(LEGACY_CSRF_STORAGE_KEY);
}
let leads = [];
/*
 * De to hylder hver for sig: de ikke-arkiverede og de arkiverede. 'leads'
 * er fortsat den, skærmen viser - resten af koden læser den - men filtrets
 * tal skal kunne svare for begge.
 */
let henvendelsesSaet = { aktive: [], arkiverede: [] };
let invoices = [];
let customers = [];
let customerSort = { by: "last_activity", dir: "desc" };
let priceCatalog = [];
let quoteTemplateDefaults = null;
let quotes = [];
let activeQuote = null;
let pendingQuoteDocuments = [];
let leadStats = {};
let invoiceStats = {};
let dashboardData = {};
let companySettings = {};
let createLeadForCustomer = "";
let dashboardLoadPromise = null;
let activeLead = null;
let activeCustomer = null;
let activeInvoice = null;
let activeInvoiceWasCreatedInSession = false;
let invoiceCloseInProgress = false;
let invoiceTransitionInProgress = false;
let kpiOrderMode = false;
let notifications = [];
let notificationLoadPromise = null;
let jobs = [];
let jobUsers = [];
let activeJob = null;
let activeJobVisits = [];
let activeVisitId = "";
let jobDialogSequence = 0;
let navigationRefreshTimer = null;
let dashboardRefreshTimer = null;
const loadedViews = new Set();
const viewLoadPromises = new Map();
let completedItems = [];
let completedStats = {};
let reportData = null;
let currentUser = null;
let onboardingData = null;
let onboardingStep = 1;
let auditData = null;
let auditPage = 1;
let notificationKeysInitialized = false;
let knownNotificationKeys = new Set();

const $ = (selector) => document.querySelector(selector);
const $$ = (selector) => Array.from(document.querySelectorAll(selector));
const tr = (value) =>
  window.nimbleLtcTranslate
    ? window.nimbleLtcTranslate(value)
    : String(value ?? "");

let toastTimer = null;
let toastRemovalTimer = null;
const pendingMutationRequests = new Map();

function setCsrfToken(token) {
  csrf = String(token || "");
  if (csrf) {
    localStorage.setItem(CSRF_STORAGE_KEY, csrf);
    sessionStorage.setItem(CSRF_STORAGE_KEY, csrf);
  localStorage.removeItem(LEGACY_CSRF_STORAGE_KEY);
  sessionStorage.removeItem(LEGACY_CSRF_STORAGE_KEY);
  } else {
    localStorage.removeItem(CSRF_STORAGE_KEY);
    sessionStorage.removeItem(CSRF_STORAGE_KEY);
    localStorage.removeItem(LEGACY_CSRF_STORAGE_KEY);
    sessionStorage.removeItem(LEGACY_CSRF_STORAGE_KEY);
  }
}

function getCsrfToken() {
  const stored =
    localStorage.getItem(CSRF_STORAGE_KEY) ||
    sessionStorage.getItem(CSRF_STORAGE_KEY) ||
    "";
  if (stored && stored !== csrf) csrf = stored;
  return csrf;
}

window.addEventListener("storage", (event) => {
  if (event.key === CSRF_STORAGE_KEY) csrf = event.newValue || "";
});

function isCsrfFailure(response, data) {
  return (
    response.status === 403 &&
    ["csrf", "nimble_ltc_csrf", "inhab_ltc_csrf"].includes(String(data?.code || ""))
  );
}

async function refreshSecuritySession() {
  const token = getCsrfToken();
  const headers = token ? { "X-Nimble-LTC-CSRF": token } : {};
  const response = await fetch(apiUrl("/auth/me"), {
    method: "GET",
    credentials: "include",
    cache: "no-store",
    headers,
  });
  const data = await response.json().catch(() => ({}));
  if (!response.ok || !data?.csrf) {
    setCsrfToken("");
    const message =
      typeof data?.message === "string" && !/[<>]/.test(data.message)
        ? data.message
        : "The session could not be refreshed. Please sign in again.";
    throw new Error(tr(message));
  }
  setCsrfToken(data.csrf);
  return data;
}

/*
 * Er tillægget kommet til eller forsvundet, mens siden lå åben?
 *
 * Så er halvdelen af skærmen bygget på en antagelse, der ikke længere holder,
 * og en genindlæsning er det ærlige svar. Det er ikke en kontrol af noget -
 * der er intet her, der kan slås fra; det er den samme slags opdagelse som at
 * et plugin blev aktiveret i en anden fane.
 */
function ensureCurrentAddonUi(data) {
  const serverProActive = data?.addon?.proActive;
  if (typeof serverProActive !== "boolean" || serverProActive === UI_PRO_ACTIVE) {
    return true;
  }
  window.location.reload();
  return false;
}

let addonSyncPromise = null;
async function syncAddonUi() {
  if (!currentUser || addonSyncPromise) return addonSyncPromise;
  addonSyncPromise = refreshSecuritySession()
    .then((data) => {
      ensureCurrentAddonUi(data);
      return data;
    })
    .catch(() => null)
    .finally(() => {
      addonSyncPromise = null;
    });
  return addonSyncPromise;
}

window.addEventListener("focus", syncAddonUi);
document.addEventListener("visibilitychange", () => {
  if (document.visibilityState === "visible") syncAddonUi();
});

function ensureToastRegion() {
  let region = document.getElementById("ltc-toast-region");
  if (region) return region;
  region = document.createElement("div");
  region.id = "ltc-toast-region";
  region.className = "ltc-toast-region";
  region.setAttribute("aria-live", "polite");
  region.setAttribute("aria-atomic", "true");
  region.setAttribute("popover", "manual");
  document.body.appendChild(region);
  return region;
}

function activateToastRegion(region) {
  if (typeof region.showPopover === "function") {
    try {
      if (!region.matches(":popover-open")) region.showPopover();
      return;
    } catch {
      // Fall back to the active dialog for browsers without usable popovers.
    }
  }
  const host = document.querySelector("dialog[open]") || document.body;
  if (region.parentElement !== host) host.appendChild(region);
  window.setTimeout(() => {
    if (!region.closest?.("dialog[open]") && region.parentElement !== document.body) {
      document.body.appendChild(region);
    }
  }, 80);
}

function hideToastRegion(region) {
  region.replaceChildren();
  if (typeof region.hidePopover === "function") {
    try {
      if (region.matches(":popover-open")) region.hidePopover();
    } catch {
      // The fallback region can simply remain empty.
    }
  }
}

function showToast(message, type = "success") {
  const text = tr(String(message || "").trim());
  if (!text) return;
  const region = ensureToastRegion();
  window.clearTimeout(toastTimer);
  window.clearTimeout(toastRemovalTimer);
  region.replaceChildren();
  activateToastRegion(region);
  const toast = document.createElement("div");
  toast.className = `ltc-toast ltc-toast-${type}`;
  toast.setAttribute("role", type === "error" ? "alert" : "status");
  const icon = document.createElement("span");
  icon.className = "ltc-toast-icon";
  icon.setAttribute("aria-hidden", "true");
  icon.textContent = type === "error" ? "!" : "✓";
  const label = document.createElement("span");
  label.className = "ltc-toast-message";
  label.textContent = text;
  toast.append(icon, label);
  region.appendChild(toast);
  toastTimer = window.setTimeout(() => {
    toast.classList.add("is-leaving");
    toastRemovalTimer = window.setTimeout(() => hideToastRegion(region), 180);
  }, type === "error" ? 7000 : 4200);
}

function parseRequestBody(body) {
  if (!body || typeof body !== "string") return {};
  try {
    const parsed = JSON.parse(body);
    return parsed && typeof parsed === "object" ? parsed : {};
  } catch {
    return {};
  }
}

function mutationSuccessMessage(path, method, body) {
  const clean = String(path || "").split("?")[0];
  const payload = parseRequestBody(body);
  if (clean === "/dashboard/kpi-order") return method === "DELETE" ? "The dashboard layout has been reset." : "The dashboard layout has been saved.";
  if (clean === "/settings") return "The settings have been saved.";
  if (/^\/customers\/[^/]+$/.test(clean)) return "The customer has been saved.";

  if (clean === "/quotes") return method === "POST" ? "The quote has been created." : "The quote has been saved.";
  if (/^\/quotes\/[^/]+$/.test(clean)) return method === "DELETE" ? "The quote has been deleted." : "The quote has been saved.";
  if (/^\/quotes\/[^/]+\/send$/.test(clean)) return "The quote has been sent.";
  if (/^\/quotes\/[^/]+\/transition$/.test(clean)) {
    if (payload.status === "sent") return "The quote has been sent.";
    if (payload.status === "won") return "The quote has been marked as won.";
    if (payload.status === "lost") return "The quote has been marked as lost.";
    return "The quote status has been updated.";
  }
  if (/^\/quotes\/[^/]+\/duplicate$/.test(clean)) return "The quote has been copied to a new draft.";
  if (/^\/quotes\/[^/]+\/revision$/.test(clean)) return "A new quote revision has been created.";
  if (/^\/quotes\/[^/]+\/documents\/claim$/.test(clean)) return "The documents have been attached.";
  if (/^\/quotes\/[^/]+\/documents\/[^/]+$/.test(clean)) return method === "DELETE" ? "The document has been removed." : "The document selection has been updated.";
  if (/^\/quotes\/documents\/temporary\/[^/]+$/.test(clean)) return "The document has been removed.";

  if (clean === "/leads") return "The enquiry has been created.";
  if (/^\/leads\/[^/]+$/.test(clean)) return "The enquiry has been saved.";
  if (/^\/leads\/[^/]+\/events$/.test(clean)) return payload.is_action ? "The action has been added." : "The note has been added.";
  if (/^\/delete\/leads\//.test(clean)) return "The enquiry has been deleted.";

  if (clean === "/invoices" || /^\/(?:leads|contacts|jobs)\/[^/]+\/invoices$/.test(clean)) return "The invoice draft has been created.";
  if (/^\/invoices\/[^/]+$/.test(clean)) return method === "DELETE" ? "The invoice has been deleted." : "The invoice has been saved.";
  if (/^\/invoices\/[^/]+\/transition$/.test(clean)) {
    if (payload.status === "finalized") return "The invoice has been finalised.";
    if (payload.status === "sent") return "The invoice has been marked as sent.";
    if (payload.status === "paid") return "The invoice has been marked as paid.";
  }
  if (/^\/invoices\/[^/]+\/payments$/.test(clean)) return "The payment has been recorded.";
  if (/^\/invoices\/[^/]+\/send$/.test(clean)) return "The invoice has been sent.";
  if (/^\/invoices\/[^/]+\/duplicate$/.test(clean)) return "The invoice has been copied to a new draft.";
  if (/^\/delete\/invoices\//.test(clean)) return "The invoice has been deleted.";

  if (clean === "/jobs") return "The job has been created.";
  if (/^\/jobs\/[^/]+$/.test(clean)) return method === "DELETE" ? "The job has been deleted." : "The job has been saved.";
  if (/^\/jobs\/[^/]+\/notes$/.test(clean)) return "The note has been added.";
  if (/^\/delete\/jobs\//.test(clean)) return "The job has been deleted.";

  if (clean === "/calendar") return "The calendar event has been created.";
  if (/^\/calendar\/[^/]+$/.test(clean)) return method === "DELETE" ? "The calendar event has been deleted." : "The calendar event has been saved.";
  if (/^\/reviews\/[^/]+\/send$/.test(clean)) return "The review request has been sent.";
  if (clean === "/reviews" || /^\/reviews\/[^/]+$/.test(clean)) return "The review request has been saved.";
  if (clean === "/accounting/settings") return "The accounting settings have been saved.";
  if (clean === "/accounting/test") return "The connection has been tested.";
  if (/^\/accounting\/invoices\/[^/]+\/queue$/.test(clean)) return "The invoice has been prepared for export.";
  if (/^\/receipts\/[^/]+\/dinero$/.test(clean)) return "The receipt has been sent to accounting.";
  if (/^\/receipts\/[^/]+$/.test(clean)) return method === "DELETE" ? "The receipt has been deleted." : "The receipt has been updated.";
  if (clean === "/notifications/read-all") return "All notifications have been marked as read.";
  if (clean === "/notifications/read") return "The notification has been marked as read.";
  if (/^\/delete\//.test(clean)) return "The record has been deleted.";
  return "The action was completed.";
}

async function request(path, options = {}) {
  const {
    feedback = true,
    successMessage = "",
    errorMessage = "",
    timeoutMs = 30000,
    headers: optionHeaders = {},
    onErrorData = null,
    ...fetchOptions
  } = options;
  const method = (fetchOptions.method || "GET").toUpperCase();
  const isMutation = ["POST", "PATCH", "PUT", "DELETE"].includes(method);
  const isFormData =
    typeof FormData !== "undefined" && fetchOptions.body instanceof FormData;
  const cleanPath = String(path || "").split("?")[0];
  const showMutationFeedback =
    isMutation &&
    feedback !== false &&
    !/^\/auth\/(?:login|logout)$/.test(cleanPath);

  const mutationKey = showMutationFeedback && !isFormData
    ? `${method}|${path}|${String(fetchOptions.body || "")}`
    : "";
  if (mutationKey && pendingMutationRequests.has(mutationKey)) {
    return pendingMutationRequests.get(mutationKey);
  }

  const operation = (async () => {
    const perform = async (allowCsrfRetry = true) => {
      const headers = { ...optionHeaders };
      if (!isFormData && !Object.keys(headers).some((key) => key.toLowerCase() === "content-type")) {
        headers["Content-Type"] = "application/json";
      }
      const currentToken = getCsrfToken();
      if (currentToken && isMutation) headers["X-Nimble-LTC-CSRF"] = currentToken;

      let response;
      const controller = new AbortController();
      const externalSignal = fetchOptions.signal;
      const abortFromExternal = () => controller.abort(externalSignal?.reason);
      if (externalSignal) {
        if (externalSignal.aborted) abortFromExternal();
        else externalSignal.addEventListener("abort", abortFromExternal, { once: true });
      }
      const timer = window.setTimeout(
        () => controller.abort(new DOMException("Request timed out", "TimeoutError")),
        Math.max(1000, Number(timeoutMs) || 30000),
      );
      try {
        response = await fetch(apiUrl(path), {
          credentials: "include",
          cache: method === "GET" ? "no-store" : "default",
          ...fetchOptions,
          headers,
          signal: controller.signal,
        });
      } catch (exception) {
        const timedOut = controller.signal.aborted && !externalSignal?.aborted;
        const message = tr(
          errorMessage ||
            (timedOut
              ? "The server took too long to respond. No further action was sent."
              : exception?.message || "The request failed."),
        );
        if (showMutationFeedback) showToast(message, "error");
        throw new Error(message);
      } finally {
        window.clearTimeout(timer);
        externalSignal?.removeEventListener?.("abort", abortFromExternal);
      }

      const data = await response.json().catch(() => ({}));
      if (!response.ok && allowCsrfRetry && isMutation && isCsrfFailure(response, data)) {
        try {
          await refreshSecuritySession();
          return perform(false);
        } catch (exception) {
          const message = tr(
            errorMessage || exception?.message || "The request failed.",
          );
          if (showMutationFeedback) showToast(message, "error");
          throw new Error(message);
        }
      }
      if (!response.ok) {
        if (typeof onErrorData === "function") {
          try { onErrorData(data, response); } catch (_) { /* ignore */ }
        }
        const serverMessage =
          typeof data?.message === "string" && !/[<>]/.test(data.message)
            ? data.message
            : "";
        const message = tr(
          errorMessage || serverMessage || "The request failed.",
        );
        if (showMutationFeedback) showToast(message, "error");
        throw new Error(message);
      }
      if (showMutationFeedback) {
        showToast(
          successMessage || mutationSuccessMessage(path, method, fetchOptions.body),
          "success",
        );
      }
      if (isMutation && !/^\/auth\//.test(cleanPath)) {
        scheduleNavigationCountsRefresh();
        if (!/^\/(?:notifications|dashboard\/kpi-order)/.test(cleanPath)) {
          scheduleDashboardRefresh();
        }
      }
      return data;
    };

    return perform(true);
  })();

  if (mutationKey) pendingMutationRequests.set(mutationKey, operation);
  try {
    return await operation;
  } finally {
    if (mutationKey) pendingMutationRequests.delete(mutationKey);
  }
}

function showLogin() {
  $("#boot-view").hidden = true;
  $("#login-view").hidden = false;
  $("#dashboard-view").hidden = true;
}

function showDashboard(user) {
  $("#boot-view").hidden = true;
  $("#login-view").hidden = true;
  $("#dashboard-view").hidden = false;
  $("#current-user").textContent = user.name || user.username;
  // The caption used to read "Administrator" for everyone, straight from the template.
  const currentUserRole = $("#current-user-role");
  if (currentUserRole) {
    currentUserRole.textContent = Boolean(user.is_ltc_admin ?? user.is_admin)
      ? localeText("Administrator", "Administrator")
      : localeText("User", "Bruger");
  }
  currentUser = user;
  $("#audit-nav-item").hidden = !canViewLog(user);
  applyAccessRole(user);
  void checkOverdueActions(true);
}

function configureLocalizedDateInput(input) {
  if (!(input instanceof HTMLInputElement) || input.dataset.ltcDateConfigured === "1") return;
  const nativeType = input.getAttribute("type");
  if (!["date", "datetime-local"].includes(nativeType)) return;
  input.dataset.ltcDateConfigured = "1";
  input.dataset.ltcNativeType = nativeType;
  input.lang = isDanishLocale ? "da-DK" : "en-CA";
  input.placeholder = nativeType === "datetime-local"
    ? localeText("yyyy-mm-dd, hh:mm", "dd-mm-åååå, tt:mm")
    : localeText("yyyy-mm-dd", "dd-mm-åååå");

  // Chromium uses the operating-system placeholder for native date fields,
  // which can leak Danish text into an English UI. Keep English inputs as
  // ISO text controls so the visible format is deterministic. The backend
  // still validates the submitted value.
  if (!isDanishLocale) {
    input.type = "text";
    input.inputMode = "numeric";
    input.autocomplete = "off";
    input.pattern = nativeType === "datetime-local"
      ? "\\d{4}-\\d{2}-\\d{2}[T ,]\\d{2}:\\d{2}"
      : "\\d{4}-\\d{2}-\\d{2}";
    input.addEventListener("blur", () => {
      const raw = String(input.value || "").trim();
      if (nativeType === "datetime-local") {
        const match = raw.match(/^(\d{4}-\d{2}-\d{2})[T ,](\d{2}:\d{2})$/);
        if (match) input.value = `${match[1]}T${match[2]}`;
      }
    });
  }
}

function configureLocalizedDateInputs(root = document) {
  if (root instanceof HTMLInputElement) configureLocalizedDateInput(root);
  root.querySelectorAll?.('input[type="date"], input[type="datetime-local"], input[data-ltc-native-type]').forEach(configureLocalizedDateInput);
}

const dateInputObserver = new MutationObserver((mutations) => {
  for (const mutation of mutations) {
    mutation.addedNodes.forEach((node) => {
      if (node instanceof Element) configureLocalizedDateInputs(node);
    });
  }
});
dateInputObserver.observe(document.documentElement, { childList: true, subtree: true });

const navigationBadgeDefinitions = {
  enquiries: ["#lead-nav-count", localeText("New enquiries", "Nye henvendelser")],
  customers: ["#customer-nav-count", localeText("New customers from won enquiries", "Nye kunder fra vundne henvendelser")],
  jobs: ["#job-nav-count", localeText("Jobs due within 24 hours or past their deadline", "Opgaver der forfalder inden for 24 timer eller er over deadline")],
  invoices: ["#invoice-nav-count", localeText("Invoices due", "Fakturaer til forfald")],
  completed: ["#completed-nav-count", localeText("Newly completed jobs", "Nye afsluttede opgaver")],
};

/*
 * Et tal i menuen er et spoergsmaal om hvilken raekke det handler om, og det
 * svar laa ikke noget sted. Serveren sender nu de id'er, tallet er talt paa,
 * og raekkerne faar et maerke. Badgen og listen kan derfor ikke sige
 * forskellige ting - det er de samme rows begge veje.
 *
 * Hver liste har sin egen beholder og sit eget id-attribut, og de er ikke ens:
 * opgaver bruger data-job, afsluttede data-completed-id, resten data-id.
 */
const navigationHighlightTargets = {
  enquiries: ["#lead-rows", "data-id", "row-attention"],
  customers: ["#customer-rows", "data-id", "row-attention"],
  jobs: ["#job-rows", "data-job", "row-attention"],
  invoices: ["#invoice-rows", "data-id", "row-attention"],
  completed: ["#completed-rows", "data-completed-id", "row-attention"],
  /*
   * Tidsregistreringen er groen og peger paa den samme liste som "jobs".
   * To maerker kan derfor staa paa den samme raekke: en opgave kan baade
   * have en frist i morgen og en registrering, ingen har set. Det groenne
   * vinder i CSS, fordi det er det, der er nyt - fristen staar der i
   * forvejen, og dens tal i menuen bliver staaende uanset farven.
   */
  timelogged: ["#job-rows", "data-job", "row-timelogged"],
};
let navigationHighlights = {};

function isNavigationHighlighted(section, id) {
  const ids = navigationHighlights[section];
  return Boolean(id && ids && ids.has(String(id)));
}

/** Klassen saettes paa raekken mens den bygges; tom streng naar den ikke er talt med. */
function attentionClass(section, id) {
  if (!isNavigationHighlighted(section, id)) return "";
  return ` ${navigationHighlightTargets[section]?.[2] || "row-attention"}`;
}

/*
 * Tallene og listerne hentes hver for sig, og rækkefølgen er ikke givet. Den
 * her saetter maerket paa det der allerede staar paa skaermen, saa en liste
 * der blev tegnet foer tallene kom, ikke bliver staaende umarkeret.
 */
function applyNavigationHighlights() {
  Object.entries(navigationHighlightTargets).forEach(([section, [container, attribute, className]]) => {
    const body = $(container);
    if (!body) return;
    body.querySelectorAll("tr").forEach((row) => {
      row.classList.toggle(
        className,
        isNavigationHighlighted(section, row.getAttribute(attribute)),
      );
    });
  });
}

function renderNavigationCounts(counts = {}) {
  Object.entries(navigationBadgeDefinitions).forEach(([key, [selector, label]]) => {
    const badge = $(selector);
    if (!badge) return;
    const count = Math.max(0, Number(counts[key] || 0));
    badge.textContent = String(count);
    badge.title = label;
    badge.setAttribute("aria-label", `${label}: ${count}`);
    badge.hidden = count === 0;
  });
  navigationHighlights = Object.fromEntries(
    Object.keys(navigationHighlightTargets).map((key) => [
      key,
      new Set((counts.highlights?.[key] || []).map(String)),
    ]),
  );
  applyNavigationHighlights();
}

async function loadNavigationCounts() {
  try {
    renderNavigationCounts(await request("/navigation-counts"));
  } catch {
    // Navigation indicators are supplementary and must never block the app.
  }
}

function scheduleNavigationCountsRefresh() {
  window.clearTimeout(navigationRefreshTimer);
  navigationRefreshTimer = window.setTimeout(loadNavigationCounts, 80);
}

async function markNavigationSectionSeen(section) {
  if (!["customers", "completed"].includes(section)) return;
  const key = section === "customers" ? "customers" : "completed";
  const definition = navigationBadgeDefinitions[key];
  const badge = definition ? $(definition[0]) : null;
  if (badge) badge.hidden = true;
  /*
   * At aabne siden er netop det, der slukker tallet - og det ville ogsaa
   * fjerne maerket paa de raekker, man kom for at se, i samme oejeblik som
   * siden blev tegnet. Markeringen for dette afsnit beholdes derfor resten af
   * besoeget. Naeste gang listen hentes, er der intet nyt, og den er vaek af
   * sig selv.
   */
  const keepForThisVisit = navigationHighlights[key];
  try {
    renderNavigationCounts(await request("/navigation-counts/seen", {
      method: "PATCH",
      body: JSON.stringify({ section }),
      feedback: false,
    }));
    if (keepForThisVisit) {
      navigationHighlights[key] = keepForThisVisit;
      applyNavigationHighlights();
    }
  } catch {
    scheduleNavigationCountsRefresh();
  }
}

/*
 * Tilsynene paa én opgave meldes set.
 *
 * Her beholdes maerket ikke for resten af besoeget, som listerne ovenfor goer
 * det. Et tilsyn staar inde paa opgaven, og har man aabnet opgaven, har man
 * set det - saa skal raekken tilbage til sin almindelige farve med det samme.
 */
async function markJobVisitsSeen(jobId) {
  if (!jobId) return;
  const ids = navigationHighlights.timelogged;
  if (ids) ids.delete(String(jobId));
  applyNavigationHighlights();
  try {
    await request("/navigation-counts/seen", {
      method: "PATCH",
      body: JSON.stringify({ section: "job_visits", id: String(jobId) }),
      feedback: false,
    });
  } catch {
    scheduleNavigationCountsRefresh();
  }
}

function onboardingStatusLabel(status) {
  return (
    {
      pending: localeText("In progress", "I gang"),
      completed: localeText("Completed", "Gennemført"),
      skipped: localeText("Skipped", "Sprunget over"),
      not_started: localeText("Not run yet", "Ikke kørt endnu"),
    }[String(status || "not_started")] || localeText("Not run yet", "Ikke kørt endnu")
  );
}

function updateEasySetupSettingsState() {
  const label = $("#easy-setup-state");
  if (label && onboardingData?.state) {
    label.textContent = onboardingStatusLabel(onboardingData.state.status);
  }
  const button = $("#run-easy-setup");
  if (button) button.hidden = onboardingData ? !Boolean(onboardingData.can_manage) : true;
}

async function loadOnboarding(autoOpen = false) {
  try {
    onboardingData = await request("/onboarding", { feedback: false });
    updateEasySetupSettingsState();
    if (autoOpen && onboardingData?.should_auto_open) {
      onboardingStep = Math.max(1, Math.min(4, Number(onboardingData.state?.step || 1)));
      openEasySetup(false);
    }
    return onboardingData;
  } catch {
    return null;
  }
}

function easySetupResponsibleOptions() {
  const users = Array.isArray(onboardingData?.available_users)
    ? onboardingData.available_users
    : [];
  const current = Number(onboardingData?.settings?.default_responsible_user_id || 0);
  const preferred = current || Number(onboardingData?.current_user_id || currentUser?.id || 0);
  return users
    .map(
      (user) =>
        `<option value="${Number(user.id)}"${Number(user.id) === preferred ? " selected" : ""}>${escapeHtml(user.name || `User ${user.id}`)}</option>`,
    )
    .join("");
}

function renderEasySetup() {
  const content = $("#easy-setup-content");
  const data = onboardingData || {};
  const settings = data.settings || {};
  const companyName = settings.display_name || settings.legal_name || data.site_name || "";
  const title = $("#easy-setup-title");
  const next = $("#easy-setup-next");
  const back = $("#easy-setup-back");
  const stepLabel = $("#easy-setup-step-label");
  const skip = $("#easy-setup-skip");
  const error = $("#easy-setup-error");
  error.hidden = true;
  back.hidden = onboardingStep === 1;
  stepLabel.textContent = `${onboardingStep} / 4`;
  skip.textContent = localeText("Skip setup", "Spring opsætning over");
  document.querySelectorAll("[data-setup-dot]").forEach((dot) => {
    const step = Number(dot.dataset.setupDot || 0);
    dot.classList.toggle("is-active", step === onboardingStep);
    dot.classList.toggle("is-done", step < onboardingStep);
  });

  if (onboardingStep === 1) {
    title.textContent = data.pro_active
      ? localeText("Welcome to Lead to Cash Pro", "Velkommen til Lead to Cash Pro")
      : localeText("Welcome to Lead to Cash", "Velkommen til Lead to Cash");
    next.textContent = localeText("Set up the basics", "Opsæt det vigtigste");
    // Maerket, ikke et bogstav i en kasse. Adressen tages fra favicon-linket,
    // som skabelonen altid udskriver med det rigtige versionsnummer.
    const heroIkon = document.querySelector('link[rel="icon"]')?.href || "";
    content.innerHTML = `
      ${heroIkon ? `<img class="easy-setup-hero-mark" src="${escapeHtml(heroIkon)}" alt="" width="62" height="62">` : ""}
      <p class="easy-setup-kicker">${escapeHtml(localeText("A simple path from enquiry to payment", "En enkel vej fra henvendelse til betaling"))}</p>
      <h3>${escapeHtml(localeText("You do not need to learn a CRM before you can use it.", "Du behøver ikke lære et CRM-system, før du kan bruge det."))}</h3>
      <p class="easy-setup-copy">${escapeHtml(localeText("This takes about two minutes. We only ask for the choices Lead to Cash needs from day one; everything advanced can wait.", "Det tager cirka to minutter. Vi spørger kun om det, Lead to Cash har brug for fra dag ét; alt avanceret kan vente."))}</p>
      <div class="easy-setup-flow" role="list">
        <span role="listitem">${escapeHtml(localeText("Enquiry", "Henvendelse"))}</span><b>→</b>
        <span role="listitem">${escapeHtml(localeText("Action / Quote", "Handling / Tilbud"))}</span><b>→</b>
        <span role="listitem">${escapeHtml(localeText("Customer + Job", "Kunde + Opgave"))}</span><b>→</b>
        <span role="listitem">${escapeHtml(localeText("Invoice", "Faktura"))}</span><b>→</b>
        <span role="listitem">${escapeHtml(localeText("Completed", "Afsluttet"))}</span>
      </div>`;
    return;
  }

  if (onboardingStep === 2) {
    title.textContent = localeText("Business basics", "Virksomhedens grunddata");
    next.textContent = localeText("Continue", "Fortsæt");
    content.innerHTML = `
      <p class="easy-setup-kicker">${escapeHtml(localeText("Step 2 · Business", "Trin 2 · Virksomhed"))}</p>
      <h3>${escapeHtml(localeText("Give documents and messages the right sender.", "Giv dokumenter og beskeder den rigtige afsender."))}</h3>
      <p class="easy-setup-copy">${escapeHtml(localeText("You can add tax ID, payment details, logo and invoice colours later in Settings.", "Du kan tilføje CVR, betalingsoplysninger, logo og fakturafarver senere under Indstillinger."))}</p>
      <div class="easy-setup-form grid">
        <label>${escapeHtml(localeText("Business profile", "Virksomhedsprofil"))}<select id="setup-locale"><option value="en_US"${settings.locale !== "da_DK" ? " selected" : ""}>International</option><option value="da_DK"${settings.locale === "da_DK" ? " selected" : ""}>Danmark</option></select></label>
        <label>${escapeHtml(localeText("Company name", "Virksomhedsnavn"))}<input id="setup-company-name" value="${escapeHtml(companyName)}" placeholder="${escapeHtml(localeText("Your company", "Din virksomhed"))}"></label>
        <label>${escapeHtml(localeText("Company email", "Virksomhedens e-mail"))}<input id="setup-company-email" type="email" value="${escapeHtml(settings.email || "")}" placeholder="name@example.com"></label>
        <label>${escapeHtml(localeText("Phone", "Telefon"))}<input id="setup-company-phone" value="${escapeHtml(settings.phone || "")}" placeholder="+45 …"></label>
      </div>`;
    return;
  }

  if (onboardingStep === 3) {
    title.textContent = localeText("Who owns new enquiries?", "Hvem har ansvaret for nye henvendelser?");
    next.textContent = localeText("Continue", "Fortsæt");
    content.innerHTML = `
      <p class="easy-setup-kicker">${escapeHtml(localeText("Step 3 · Responsibility", "Trin 3 · Ansvar"))}</p>
      <h3>${escapeHtml(localeText("Every enquiry should have someone responsible from the start.", "Alle henvendelser bør have en ansvarlig fra starten."))}</h3>
      <p class="easy-setup-copy">${escapeHtml(localeText("Choose the default person for enquiries arriving automatically from website forms. You can add more responsible users on each enquiry and job later.", "Vælg standardpersonen for henvendelser, der kommer automatisk fra webformularer. Du kan senere tilføje flere ansvarlige på den enkelte henvendelse og opgave."))}</p>
      <div class="easy-setup-responsibility-card">
        <label>${escapeHtml(localeText("Default responsible", "Standardansvarlig"))}<select id="setup-responsible" required>${easySetupResponsibleOptions()}</select></label>
        <small>${escapeHtml(localeText("Manual enquiries default to the user creating them.", "Manuelle henvendelser foreslår som udgangspunkt brugeren, der opretter dem."))}</small>
      </div>`;
    return;
  }

  title.textContent = localeText("You are ready", "Du er klar");
  next.textContent = localeText("Start using Lead to Cash", "Start med Lead to Cash");

  /*
   * The last step has two faces, and which one is shown is decided by whether
   * the add-on is actually active, not by which package happens
   * to be installed.
   *
   * On Free it names what Pro adds, once, as a plain list. On Pro it names the
   * two things that have to be set up before Pro pays for itself, with a link
   * to each: without a sending account a quote cannot be e-mailed, and without
   * a form integration nothing arrives on its own. Telling somebody who has
   * just bought Pro that a feature is "available with Pro" is the version of
   * this screen that was here before.
   */
  const manualCard = `<div class="easy-setup-source is-ready"><strong>${escapeHtml(localeText("Manual enquiry", "Manuel henvendelse"))}</strong><span>${escapeHtml(localeText("Ready now", "Klar nu"))}</span><p>${escapeHtml(localeText("Create an enquiry from the Enquiries page or the dashboard quick action.", "Opret en henvendelse fra Henvendelser eller hurtigknappen på dashboardet."))}</p></div>`;

  const link = (url, label) =>
    url ? `<a class="button-link" href="${escapeHtml(url)}" target="_blank" rel="noopener">${escapeHtml(label)}</a>` : "";

  const proCards = `
      <div class="easy-setup-source is-ready"><strong>${escapeHtml(localeText("Website forms", "Webformularer"))}</strong><span>${escapeHtml(localeText("Set up now", "Sæt op nu"))}</span><p>${escapeHtml(localeText("Enquiries from Contact Form 7, Elementor, WPForms and six others land here by themselves once the form is connected.", "Henvendelser fra Contact Form 7, Elementor, WPForms og seks andre lander her af sig selv, når formularen er forbundet."))}</p>${link(data.form_integrations_url, localeText("Connect a form", "Forbind en formular"))}</div>
      <div class="easy-setup-source is-ready"><strong>${escapeHtml(localeText("Sending by e-mail", "Afsendelse pr. e-mail"))}</strong><span>${escapeHtml(localeText("Set up now", "Sæt op nu"))}</span><p>${escapeHtml(localeText("A sending account is what lets a quote or an invoice leave the system with its PDF attached.", "En afsendelseskonto er det, der får et tilbud eller en faktura ud af systemet med sin PDF vedhæftet."))}</p>${link(data.sending_url, localeText("Add a sending account", "Tilføj en afsendelseskonto"))}</div>`;

  const freeCard = `
      <div class="easy-setup-source"><strong>${escapeHtml(localeText("What Pro adds", "Det Pro lægger oveni"))}</strong><span>${escapeHtml(localeText("Optional", "Valgfrit"))}</span><p>${escapeHtml(localeText("Website forms that create enquiries by themselves, sending quotes and invoices by e-mail, a calendar, and export to Dinero, Billy or e-conomic. None of it is needed to start.", "Webformularer der selv opretter henvendelser, afsendelse af tilbud og fakturaer pr. e-mail, en kalender, og eksport til Dinero, Billy eller e-conomic. Intet af det er nødvendigt for at komme i gang."))}</p></div>`;

  const accountingLine = data.pro_active
    ? `<p class="easy-setup-copy">${escapeHtml(localeText("Export to Dinero, Billy or e-conomic lives under Settings in the app, when you want it.", "Eksport til Dinero, Billy eller e-conomic ligger under Indstillinger inde i appen, når du får brug for det."))} ${link(data.accounting_url, localeText("Open accounting", "Åbn regnskab"))}</p>`
    : "";

  content.innerHTML = `
    <p class="easy-setup-kicker">${escapeHtml(localeText("Step 4 · Start", "Trin 4 · Start"))}</p>
    <h3>${escapeHtml(localeText("Start with one real enquiry. The workflow teaches itself from there.", "Start med én rigtig henvendelse. Derefter giver flowet sig selv."))}</h3>
    <div class="easy-setup-sources">
      ${manualCard}
      ${data.pro_active ? proCards : freeCard}
    </div>
    ${accountingLine}
    <div class="easy-setup-tip"><b>${escapeHtml(localeText("The simple rule:", "Den enkle regel:"))}</b> ${escapeHtml(localeText("Plan the next action, keep the responsible users correct, mark the enquiry Won when it becomes a customer, then work from the job until it is completed.", "Planlæg næste handling, hold de ansvarlige korrekte, markér henvendelsen Vundet når den bliver til en kunde, og arbejd derefter videre på opgaven indtil den er afsluttet."))}</div>`;
}

function openEasySetup(manual = true) {
  const dialog = $("#easy-setup-dialog");
  if (!dialog || !onboardingData?.can_manage) return;
  if (manual) onboardingStep = 1;
  renderEasySetup();
  if (!dialog.open) dialog.showModal();
}

async function startEasySetup() {
  try {
    onboardingData = await request("/onboarding", {
      method: "PATCH",
      body: JSON.stringify({ action: "start" }),
      feedback: false,
    });
    onboardingStep = 1;
    updateEasySetupSettingsState();
    openEasySetup(false);
  } catch (error) {
    showToast(error?.message || localeText("Easy Setup could not be started.", "Easy Setup kunne ikke startes."), "error");
  }
}

async function skipEasySetup() {
  try {
    onboardingData = await request("/onboarding", {
      method: "PATCH",
      body: JSON.stringify({ action: "skip", step: onboardingStep }),
      feedback: false,
    });
    $("#easy-setup-dialog")?.close();
    updateEasySetupSettingsState();
    showToast(localeText("Easy Setup skipped. You can run it again from Settings.", "Easy Setup er sprunget over. Du kan altid køre det igen fra Indstillinger."));
  } catch (error) {
    const target = $("#easy-setup-error");
    target.textContent = error?.message || localeText("Setup could not be skipped.", "Opsætningen kunne ikke springes over.");
    target.hidden = false;
  }
}

async function saveEasySetupStep(nextStep) {
  const payload = { action: "progress", step: nextStep, settings: {} };
  if (onboardingStep === 2) {
    const companyName = $("#setup-company-name").value.trim();
    const email = $("#setup-company-email").value.trim();
    if (!companyName) throw new Error(localeText("Enter your company name.", "Indtast virksomhedens navn."));
    if (email && !$("#setup-company-email").checkValidity()) throw new Error(localeText("Enter a valid company email.", "Indtast en gyldig virksomheds-e-mail."));
    payload.settings = {
      locale: $("#setup-locale").value,
      display_name: companyName,
      legal_name: companyName,
      email,
      phone: $("#setup-company-phone").value.trim(),
    };
  }
  if (onboardingStep === 3) {
    const responsible = Number($("#setup-responsible").value || 0);
    if (!responsible) throw new Error(localeText("Choose a default responsible user.", "Vælg en standardansvarlig."));
    payload.settings = { default_responsible_user_id: responsible };
  }
  onboardingData = await request("/onboarding", {
    method: "PATCH",
    body: JSON.stringify(payload),
    feedback: false,
  });
  companySettings = { ...companySettings, ...(onboardingData.settings || {}) };
}

async function advanceEasySetup() {
  const button = $("#easy-setup-next");
  const error = $("#easy-setup-error");
  error.hidden = true;
  button.disabled = true;
  try {
    if (onboardingStep === 4) {
      onboardingData = await request("/onboarding", {
        method: "PATCH",
        body: JSON.stringify({ action: "complete" }),
        feedback: false,
      });
      $("#easy-setup-dialog").close();
      updateEasySetupSettingsState();
      await loadSettings().catch(() => null);
      showToast(localeText("Easy Setup completed.", "Easy Setup er gennemført."));
      return;
    }
    await saveEasySetupStep(onboardingStep + 1);
    onboardingStep += 1;
    renderEasySetup();
  } catch (exception) {
    error.textContent = exception?.message || localeText("The setup step could not be saved.", "Opsætningstrinnet kunne ikke gemmes.");
    error.hidden = false;
  } finally {
    button.disabled = false;
  }
}

async function bootstrap() {
  document.documentElement.lang = isDanishLocale ? "da-DK" : "en";
  configureLocalizedDateInputs();
  if (config.locked) {
    // The page was served without a session, so it holds nothing to show and
    // the server would only answer 401. Straight to the sign-in screen.
    showLogin();
    return;
  }
  try {
    const data = await refreshSecuritySession();
    if (!ensureCurrentAddonUi(data)) return;
    currentUser = data.user;

    // Paint the application shell immediately. Large operational lists are
    // loaded only when their module is opened, so Overview is never blocked by
    // customers, quotes, jobs or invoice history.
    showDashboard(data.user);
    setView(storedView());
    void loadOnboarding(true);
    await Promise.allSettled([
      loadDashboard(),
      loadNavigationCounts(),
      loadNotifications(),
    ]);
  } catch {
    showLogin();
  }
}

async function loadLeads() {
  const archivedView =
    String($("#lead-status-filter")?.value || "active") === "archived";
  /*
   * Begge hylder hentes, ikke kun den viste. Arkivet er den korte af de to,
   * og uden det kan filtret ikke sige, hvor mange der ligger i det.
   */
  const [aktive, arkiv] = await Promise.all([
    request("/leads?per_page=100"),
    request("/leads?per_page=100&archived=1"),
  ]);
  henvendelsesSaet = { aktive: aktive.items || [], arkiverede: arkiv.items || [] };
  const vist = archivedView ? arkiv : aktive;
  leads = vist.items || [];
  leadStats = vist.stats || {};
  renderStats(leadStats, Number(vist.total || leads.length));
  renderLeads();
  renderDashboardTables();
}

async function loadInvoices() {
  const data = await request("/invoices");
  invoices = data.items || [];
  invoiceStats = data.stats || {};
  renderInvoiceStats(invoiceStats);
  renderInvoices();
  populateArchiveYears();
  if (activeLead && $("#detail-dialog").open)
    renderCustomerInvoices(activeLead);
  renderDashboardTables();
}

async function loadCustomers() {
  const data = await request("/customers?per_page=250");
  customers = data.items || [];
  renderCustomers();
  renderCustomerStats();
  return data;
}

function setViewLoading(view, loading) {
  const target = document.getElementById(`${view}-view`);
  if (!target) return;
  target.classList.toggle("is-loading", Boolean(loading));
  target.setAttribute("aria-busy", String(Boolean(loading)));
}

async function loadViewWithIndicator(view, loader) {
  setViewLoading(view, true);
  try {
    return await loader();
  } catch (error) {
    showToast(error?.message || localeText("The data could not be loaded.", "Dataene kunne ikke indlæses."), "error");
    return null;
  } finally {
    setViewLoading(view, false);
  }
}

async function ensureViewLoaded(view, loader, force = false) {
  if (!force && loadedViews.has(view)) return null;
  if (viewLoadPromises.has(view)) return viewLoadPromises.get(view);
  const promise = loadViewWithIndicator(view, loader)
    .then((result) => {
      if (result !== null) loadedViews.add(view);
      return result;
    })
    .finally(() => viewLoadPromises.delete(view));
  viewLoadPromises.set(view, promise);
  return promise;
}

function scheduleDashboardRefresh() {
  window.clearTimeout(dashboardRefreshTimer);
  dashboardRefreshTimer = window.setTimeout(() => {
    void loadDashboard(true);
  }, 180);
}

const LTC_VIEW_STORAGE_KEY = "nimble_ltc_active_view";
const LTC_SETTINGS_PANEL_STORAGE_KEY = "nimble_ltc_settings_panel";

function storedView() {
  try { return sessionStorage.getItem(LTC_VIEW_STORAGE_KEY) || "home"; } catch (_) { return "home"; }
}
function storedSettingsPanel() {
  try { return sessionStorage.getItem(LTC_SETTINGS_PANEL_STORAGE_KEY) || "general"; } catch (_) { return "general"; }
}

function setView(view) {
  const target = document.getElementById(`${view}-view`);
  if (!target) return;
  try { sessionStorage.setItem(LTC_VIEW_STORAGE_KEY, view); } catch (_) {}
  document.querySelectorAll(".app-view").forEach((section) => {
    section.hidden = section !== target;
  });
  document.querySelectorAll(".nav-item[data-view]").forEach((button) => {
    button.classList.toggle("is-active", button.dataset.view === view);
  });
  const activeButton = document.querySelector(`.nav-item[data-view="${view}"]`);
  $("#mobile-view-title").textContent =
    activeButton?.dataset.label || "Lead to Cash";
  closeSidebar();
  window.scrollTo({ top: 0, behavior: "auto" });
  if (view === "leads") void ensureViewLoaded("leads", loadLeads);
  if (view === "invoices") void ensureViewLoaded("invoices", loadInvoices);
  if (view === "settings") void ensureViewLoaded("settings", loadSettings);
  if (view === "customers") {
    void ensureViewLoaded("customers", loadCustomers);
    void markNavigationSectionSeen("customers");
  }
  if (view === "quotes") void ensureViewLoaded("quotes", loadQuotes);
  if (view === "jobs") void ensureViewLoaded("jobs", loadJobs);
  if (view === "completed") {
    void markNavigationSectionSeen("completed");
    loadViewWithIndicator(view, loadCompleted);
  }
  if (view === "reports") loadViewWithIndicator(view, loadReports);

  if (view === "audit" && canViewLog()) loadAudit();
}

function auditEntityLabel(value) {
  return (
    {
      lead: "Enquiry",
      customer: "Customer",
      quote: "Quote",
      job: "Job",
      invoice: "Invoice",
      calendar: "Calendar event",
      review: "Review",
      accounting: "Accounting",
      settings: "Settings",
      dashboard: "Dashboard",
      notification: "Notification",
    }[value] || "System"
  );
}
function auditActionLabel(value) {
  const [entity, verb] = String(value || "").split(".");
  const entityLabel = tr(auditEntityLabel(entity)).toLowerCase();
  const labels = {
    created: `${tr("Created")} ${entityLabel}`,
    updated: `${tr("Updated")} ${entityLabel}`,
    deleted: `${tr("Deleted")} ${entityLabel}`,
    send: `${tr("Sent")} ${entityLabel}`,
    transition: `${tr("Changed status of")} ${entityLabel}`,
    duplicate: `${tr("Copied")} ${entityLabel}`,
    revision: `${tr("Created a new version of")} ${entityLabel}`,
    queue: `${tr("Prepared")} ${entityLabel}`,
    tested: `${tr("Tested")} ${entityLabel}`,
    read: tr("Marked notification as read"),
    "read-all": tr("Marked all notifications as read"),
    smtp_updated: tr("Updated email settings"),
    smtp_tested: tr("Tested email settings"),
    intake_updated: tr("Updated modtagelse af henvendelser"),
    intake_key_rotated: tr("Rotated intake key"),
    contact_forms_updated: tr("Updated form settings"),
    direct_flows_updated: tr("Updated direkte flows"),
  };
  return labels[verb] || tr("Performed an action");
}
function auditFieldLabel(value) {
  const field = String(value || "").replace(/_protected$/, "");
  return (
    {
      contact: "Contact details",
      source: "Source",
      subject: "Subject",
      description: "Description",
      next_action_at: "Next action",
      assigned_user_id: "Owner",
      responsible_user_ids: "Responsible",
      status: "Status",
      name: "Name",
      email: "Email",
      phone: "Phone",
      address: "Address",
      work_address: "Work address",
      billing_address: "Billing address",
      title: "Title",
      priority: "Priority",
      due_at: "Deadline",
      valid_until: "Valid until",
      quote_number: "Quote number",
      invoice_number: "Invoice number",
      subtotal_minor: "Amount before VAT",
      vat_minor: "VAT",
      total_minor: "Total amount",
      sent_at: "Sent at",
      paid_at: "Paid at",
      completed_at: "Completed at",
      event_type: "Event type",
      starts_at: "Start time",
      ends_at: "End time",
      rating: "Rating",
    }[field] || field.replaceAll("_", " ")
  );
}
function auditValueLabel(value) {
  const raw = String(value ?? "").trim();
  if (raw === "") return "Not provided";
  return (
    {
      0: "No",
      1: "Yes",
      new: "New",
      contacted: "Contacted",
      awaiting_customer: "Awaiting customer",
      meeting_scheduled: "Meeting aftalt",
      quote_drafting: "Quote drafting",
      quote_sent: "Quote sent",
      won: "Won",
      lost: "Lost",
      not_relevant: "Not relevant",
      draft: "Draft",
      sent: "Sent",
      accepted: "Accepted",
      rejected: "Rejected",
      expired: "Expired",
      planned: "Planned",
      in_progress: "In progress",
      waiting: "Waiting",
      completed: "Completed",
      cancelled: "Cancelled",
      finalized: "Finalised",
      paid: "Paid",
      Manual: "Manual",
      Phone: "Phone",
      Website: "Website",
      meta: "Meta",
      google: "Google",
      Referral: "Referral",
    }[raw] || raw
  );
}
function auditAffectedItem(item) {
  const entity = tr(auditEntityLabel(item.entity_type));
  const verb = String(item.action || "")
    .split(".")
    .pop();
  const fallback = verb === "created" ? `${tr("New")} ${entity.toLowerCase()}` : entity;
  /*
   * The record's own name, captured when the action happened. The area column
   * already says what kind of thing it was, so repeating the type here only
   * pushed the one useful detail off the row.
   */
  return item.entity_label || fallback;
}
function auditFieldChange(item, field) {
  const label = tr(auditFieldLabel(field));
  const change = item.changes?.[field];
  if (!change) return `${label} ${tr("was provided")}`;
  return `${label}: ${tr(auditValueLabel(change.before))} → ${tr(auditValueLabel(change.after))}`;
}
/*
 * One gate for the log, matching what the server actually enforces on
 * /audit-log: nimble_ltc_manage plus nimble_ltc_decrypt. The menu entry used
 * this while loading still asked for WordPress manage_options, so a Lead to
 * Cash manager without it saw the menu, opened it and got a silently empty
 * page while the rows sat in the table.
 */
function canViewLog(user) {
  const u = user ?? currentUser;
  return Boolean(u?.can_view_log ?? u?.is_admin);
}

async function loadAudit(page = auditPage) {
  if (!canViewLog()) return;
  auditPage = Math.max(1, page);
  const error = $("#audit-error");
  error.hidden = true;
  const params = new URLSearchParams({
    page: String(auditPage),
    per_page: "50",
  });
  [
    ["user_id", "#audit-user"],
    ["entity_type", "#audit-entity"],
    ["action", "#audit-action"],
    ["result", "#audit-result"],
    ["from", "#audit-from"],
    ["to", "#audit-to"],
  ].forEach(([key, selector]) => {
    const value = $(selector).value;
    if (value) params.set(key, value);
  });
  try {
    auditData = await request(`/audit-log?${params}`);
    renderAudit();
  } catch (e) {
    error.textContent = e.message;
    error.hidden = false;
  }
}
function renderAudit() {
  const data = auditData || {},
    items = data.items || [];
  const userSelect = $("#audit-user"),
    selected = userSelect.value;
  userSelect.innerHTML =
    '<option value="">All users</option>' +
    (data.users || [])
      .map((u) => `<option value="${u.id}">${escapeHtml(u.name)}</option>`)
      .join("");
  userSelect.value = selected;
  const actionSelect = $("#audit-action"),
    selectedAction = actionSelect.value;
  actionSelect.innerHTML =
    '<option value="">All actions</option>' +
    (data.actions || [])
      .map(
        (action) =>
          `<option value="${escapeHtml(action)}">${escapeHtml(auditEntityLabel(String(action).split(".")[0]) + " · " + auditActionLabel(action))}</option>`,
      )
      .join("");
  actionSelect.value = selectedAction;
  $("#audit-rows").innerHTML = items
    .map(
      (item) => {
        /*
         * En sletning kan ikke fortrydes, og resultatfeltet siger kun om
         * handlingen lykkedes - ikke hvor meget den fjernede. En vellykket
         * sletning ser derfor ud som enhver anden linje i loggen. Den skal
         * kunne ses i et hurtigt blik ned over siden.
         */
        const destructive = String(item.action || "").split(".")[1] === "deleted";
        return `<tr class="${destructive ? "audit-row-destructive" : ""}"><td>${escapeHtml(formatDateTime(item.created_at))}</td><td>${escapeHtml(item.actor)}</td><td>${escapeHtml(auditEntityLabel(item.entity_type))}</td><td><strong>${escapeHtml(auditActionLabel(item.action))}</strong></td><td>${escapeHtml(auditAffectedItem(item))}</td><td><div class="audit-fields">${(item.changed_fields || []).map((field) => `<span>${escapeHtml(auditFieldChange(item, field))}</span>`).join("") || "—"}</div></td><td><span class="audit-result audit-result-${escapeHtml(item.result)}">${item.result === "success" ? "Completed" : "Failed"}</span></td></tr>`;
      },
    )
    .join("");
  $("#audit-empty").hidden = items.length > 0;
  $("#audit-page-info").textContent =
    `Side ${data.page || 1} af ${data.pages || 1} · ${data.total || 0} poster`;
  $("#audit-prev").disabled = (data.page || 1) <= 1;
  $("#audit-next").disabled = (data.page || 1) >= (data.pages || 1);
}

function localDateTime(date) {
  const copy = new Date(date.getTime() - date.getTimezoneOffset() * 60000);
  return copy.toISOString().slice(0, 19).replace("T", " ");
}

function parseUtcDateTime(value) {
  if (!value) return null;
  const normalized = String(value).trim().replace(" ", "T");
  const hasZone = /(?:Z|[+-]\d{2}:?\d{2})$/i.test(normalized);
  const date = new Date(hasZone ? normalized : `${normalized}Z`);
  return Number.isNaN(date.getTime()) ? null : date;
}

function inputDateTime(value) {
  const date = parseUtcDateTime(value);
  if (!date) return "";
  const local = new Date(date.getTime() - date.getTimezoneOffset() * 60000);
  return local.toISOString().slice(0, 16);
}
function dateKey(date) {
  return localDateTime(date).slice(0, 10);
}
function startOfWeek(date) {
  const d = new Date(date);
  const day = (d.getDay() + 6) % 7;
  d.setDate(d.getDate() - day);
  d.setHours(0, 0, 0, 0);
  return d;
}

function weekNumber(date) {
  const d = new Date(
    Date.UTC(date.getFullYear(), date.getMonth(), date.getDate()),
  );
  d.setUTCDate(d.getUTCDate() + 4 - (d.getUTCDay() || 7));
  return Math.ceil(
    ((d - new Date(Date.UTC(d.getUTCFullYear(), 0, 1))) / 86400000 + 1) / 7,
  );
}

async function loadJobs() {
  const [data, users] = await Promise.all([
    request("/jobs"),
    jobUsers.length ? Promise.resolve(jobUsers) : request("/jobs/users"),
  ]);
  jobs = data.items || [];
  jobUsers = users || [];
  /*
   * Navnene i vaelgeren foerst, optegningen bagefter.
   *
   * Omvendt stod de to brugere uden tal: optegningen laegger tallet paa de
   * valg, der findes i det oejeblik, den koerer, og de blev sat ind efter.
   */
  const filter = $("#job-user-filter");
  if (filter && filter.options.length === 1)
    filter.insertAdjacentHTML(
      "beforeend",
      jobUsers
        .map((u) => `<option value="${u.id}">${escapeHtml(u.name)}</option>`)
        .join(""),
    );
  renderJobs();
}

async function loadCompleted() {
  try {
    const data = await request("/completed");
    completedItems = data.items || [];
    completedStats = data.stats || {};
    renderCompleted();
  } catch (error) {
    completedItems = [];
    completedStats = {};
    $("#completed-rows").innerHTML = "";
    $("#completed-empty").hidden = false;
    $("#completed-empty").textContent = error.message;
  }
}
function renderCompleted() {
  const search = ($("#completed-search")?.value || "").trim();
  const from = $("#completed-from")?.value || "";
  const to = $("#completed-to")?.value || "";
  if (search) sikrKundeopslag(renderCompleted);
  const visible = completedItems.filter((item) => {
    const day = String(item.completed_at || "").slice(0, 10);
    if ((from && day < from) || (to && day > to)) return false;
    const kunde = kundeKontakt(item.customer_id, item.customer_name);
    return soegTraef(search, [item.number, item.title, item.customer_name, ...kunde.tekst], kunde.numre);
  });
  const linkedInvoices = completedItems.reduce((sum, item) => sum + Number(item.invoice_count || 0), 0);
  const jobsWithInvoices = completedItems.filter((item) => Number(item.invoice_count || 0) > 0).length;
  $("#completed-stats").innerHTML = [
    ["Completed jobs", Number(completedStats.all || visible.length)],
    ["Jobs with invoices", jobsWithInvoices],
    ["Linked invoices", linkedInvoices],
  ].map(([label, value]) => `<article class="card stat"><span>${escapeHtml(label)}</span><strong>${escapeHtml(String(value))}</strong></article>`).join("");
  $("#completed-result-count").textContent = String(visible.length);
  $("#completed-rows").innerHTML = visible.map((item) =>
    `<tr class="completed-row${attentionClass("completed", item.public_id)}" tabindex="0" data-completed-type="job" data-completed-id="${escapeHtml(item.public_id)}"><td>${escapeHtml(formatDateTime(item.completed_at))}</td><td><strong>${escapeHtml(item.number || "—")}</strong><span class="completed-title">${escapeHtml(item.title || "")}</span></td><td>${escapeHtml(item.customer_name || "—")}</td><td><span class="badge status-completed">${escapeHtml(jobStatus.completed)}</span></td><td class="num">${Number(item.invoice_count || 0)}</td></tr>`
  ).join("");
  $("#completed-empty").hidden = visible.length > 0;
}

const reviewStatusLabels = {
  draft: "Draft",
  sent: "Sent",
  completed: "Completed",
  skipped: "Skipped",
};

async function loadReports() {
  const from = $("#report-from"),
    to = $("#report-to");
  /*
   * The whole current year, 1 January to 31 December, not a rolling window.
   * A year is what the business is actually measured in: it is the period the
   * accounts, the VAT and every comparison with last year already use, and a
   * window that slides a day forward each morning quietly changes yesterday's
   * figures. The end date deliberately runs into the future - the months that
   * have not happened yet simply report nothing.
   */
  const year = new Date().getFullYear();
  if (!from.value) from.value = dateKey(new Date(year, 0, 1));
  if (!to.value) to.value = dateKey(new Date(year, 11, 31));
  $("#report-error").hidden = true;
  try {
    reportData = await request(
      `/reports?from=${encodeURIComponent(from.value)}&to=${encodeURIComponent(to.value)}`,
    );
    renderReports();
  } catch (e) {
    $("#report-error").textContent = e.message;
    $("#report-error").hidden = false;
  }
}
/*
 * Hvilke afsnit der giver mening paa en afgraenset rapport.
 *
 * Resten er ikke skjult, fordi de er hemmelige - de staar i svaret som tomme
 * lister. De er udeladt, fordi de ikke betyder noget paa en haandfuld sager:
 * en konverteringsrate paa tre henvendelser er ikke en rate, og kilder og
 * kanaler siger noget om markedsfoeringen, ikke om arbejdet.
 */
const REPORT_GRANTED_SECTIONS = new Set(["quotes", "invoices", "granted-jobs"]);

/**
 * Vis de afsnit, svaret daekker.
 *
 * Styres af svarets 'scope', ikke af brugerens rolle. Spurgte skaermen om
 * rollen, ville der vaere to steder at huske den samme regel - og serveren er
 * det eneste af dem, der afgoer, hvad der faktisk staar i tallene.
 */
function applyReportScope(data) {
  const narrowed = (data && data.scope) === "granted";
  document.querySelectorAll("[data-report-section]").forEach((card) => {
    const navn = card.dataset.reportSection || "";
    card.hidden = narrowed
      ? !REPORT_GRANTED_SECTIONS.has(navn)
      : navn === "granted-jobs";
  });
  if (!narrowed) return;

  const rows = Array.isArray(data.jobs) ? data.jobs : [];
  const tbody = $("#report-granted-jobs");
  if (!tbody) return;
  tbody.innerHTML = rows.length
    ? rows
        .map(
          (job) =>
            `<tr><td>${escapeHtml(String(job.job_number || job.public_id || ""))}</td>` +
            `<td>${escapeHtml(jobStatus[job.status] || String(job.status || ""))}</td>` +
            `<td class="num">${Number(job.actual_minutes || 0)} min.</td>` +
            `<td class="num">${escapeHtml(formatMoney(Number(job.value_ex_vat_minor || 0)))}</td></tr>`,
        )
        .join("")
    : `<tr><td colspan="4" class="empty small">${escapeHtml(localeText("No time logged in this period.", "Ingen registreret tid i perioden."))}</td></tr>`;
}

function renderReports() {
  const d = reportData || {},
    k = d.kpis || {};
  const paymentDays = Number(k.average_payment_days || 0).toLocaleString(
    isDanishLocale ? "da-DK" : "en-GB",
    { minimumFractionDigits: 0, maximumFractionDigits: 1 },
  );
  /*
   * De tre udeladte er ikke skjulte felter - de regnes ikke paa en afgraenset
   * rapport. En rate paa tre henvendelser er stoej, og betalingstiden er
   * husets, ikke hendes.
   */
  const reportNarrowed = d.scope === "granted";
  $("#report-kpis").innerHTML = [
    [localeText("Enquiries", "Henvendelser"), k.leads || 0],
    [localeText("Won", "Vundet"), k.won || 0],
    [localeText("Lost", "Tabt"), k.lost || 0],
    [localeText("Open", "Åbne"), k.open || 0],
    ...(reportNarrowed
      ? []
      : [
          [localeText("Win rate", "Vundet blandt afgjorte henvendelser"), `${k.win_rate ?? k.lead_conversion ?? 0} %`],
          [localeText("Lead → customer", "Vundet blandt alle henvendelser"), `${k.lead_to_customer || 0} %`],
        ]),
    ...reportMoneyFigures(k).map(([label, minor]) => [label, formatMoney(minor)]),
    ...(reportNarrowed
      ? [[localeText("Logged time", "Registreret tid"), `${Number(k.logged_minutes || 0)} min.`]]
      : [[localeText("Payment time", "Gns. betalingstid"), `${paymentDays} ${localeText("days", "dage")}`]]),
  ]
    .map((x) => {
      // Index 1 may already be markup (amountWithVat), so it is escaped at the
      // point it is built rather than here. Index 2 is an optional footnote.
      const value = typeof x[1] === "string" && x[1].startsWith("<") ? x[1] : `<strong>${escapeHtml(String(x[1]))}</strong>`;
      // The note may carry more than one line; each becomes its own small row.
      const note = x[2]
        ? String(x[2])
            .split("\n")
            .map((line) => `<small class="muted stat-note">${escapeHtml(line)}</small>`)
            .join("")
        : "";
      return `<article class="card stat"><span>${escapeHtml(String(x[0]))}</span>${value}${note}</article>`;
    })
    .join("");
  applyReportScope(d);
  renderPaymentIntelligence(d);
  renderReportInsights(d);
  renderChannelValue(d);
  renderOverTime(d);
  /*
   * Kanalerne, naar serveren kender dem; ellers kilderne som foer. En aeldre
   * udgave af Lead to Cash sender ingen channels, og saa skal rapporten vise
   * noget frem for ingenting.
   */
  const kanaler = d.channels && Object.keys(d.channels).length ? d.channels : null;
  /*
   * De afgjorte, på nøjagtig de samme nøgler. Mangler de - en ældre server
   * sender dem ikke - bliver hver søjle bare blå, som den var før.
   */
  const vundne = (kanaler ? d.channels_won : d.sources_won) || {};
  const tabte = (kanaler ? d.channels_lost : d.sources_lost) || {};
  const kanalPoster = Object.entries(kanaler || d.sources || {}).map(
    ([noegle, value]) => ({
      label: kanaler ? reportChannelLabel(noegle) : reportEnquirySourceLabel(noegle),
      value: Number(value),
      won: Number(vundne[noegle] || 0),
      lost: Number(tabte[noegle] || 0),
    }),
  );
  /*
   * To raekker, der ikke kan skelnes i teksten, er én raekke.
   *
   * Et medium vi ikke har et ord for - tomt, "none", "website" - giver bare
   * kildens eget navn, og saa kan to noegler ende med den samme etiket:
   * google|organic blev "Google · organisk", men google| og google|none bliver
   * begge "Google". To soejler der hedder det samme er daarligere end det ene
   * tal de erstattede, for laeseren kan se at tallet er delt uden at kunne se
   * efter hvad. Summen er det aerlige svar, indtil vi har et ord til forskellen.
   */
  const kanalerSamlet = [];
  for (const post of kanalPoster) {
    const fundet = kanalerSamlet.find((x) => x.label === post.label);
    if (fundet) {
      fundet.value += post.value;
      fundet.won += post.won;
      fundet.lost += post.lost;
    } else kanalerSamlet.push({ ...post });
  }
  renderReportBars(
    "#report-sources",
    kanalerSamlet.map((x) => ({
      label: x.label,
      value: x.value,
      won: x.won,
      lost: x.lost,
      display: barTekst(x.value, x.won, x.lost),
    })),
  );
  /*
   * Excl. VAT, like every other figure on this page: VAT is money collected on
   * the state's behalf, not turnover. The inclusive fields remain as a fallback
   * so a mismatched install shows a number rather than zero.
   */
  const exVat = (item, exKey, incKey) =>
    Number(item?.[exKey] ?? item?.[incKey] ?? 0);
  renderReportBars(
    "#report-months",
    (d.months || []).map((m) => ({
      label: m.month,
      value: exVat(m, "invoiced_subtotal_minor", "invoiced_minor"),
      display: `${formatMoney(exVat(m, "invoiced_subtotal_minor", "invoiced_minor"))} · ${localeText("paid", "betalt")} ${formatMoney(exVat(m, "paid_subtotal_minor", "paid_minor"))}`,
    })),
  );
  $("#report-quotes").innerHTML = Object.entries(d.quotes || {})
    .map(
      ([s, v]) =>
        `<tr><td>${escapeHtml(labelForQuoteStatus(s))}</td><td>${Number(v.count || 0)}</td><td class="num">${escapeHtml(formatMoney(exVat(v, "subtotal_minor", "total_minor")))}</td></tr>`,
    )
    .join("");
  $("#report-invoices").innerHTML = Object.entries(d.invoices || {})
    .map(
      ([s, v]) =>
        `<tr><td>${escapeHtml(labelForInvoiceStatus(s))}</td><td>${Number(v.count || 0)}</td><td class="num">${escapeHtml(formatMoney(exVat(v, "subtotal_minor", "total_minor")))}</td></tr>`,
    )
    .join("");
}
function reportEnquirySourceLabel(source) {
  const raw = String(source || "").toLowerCase();
  const labels = {
    phone: localeText("Phone", "Telefon"),
    website: localeText("Website", "Hjemmeside"),
    meta: "Meta",
    google: "Google",
    contact_form: localeText("Contact form", "Kontaktformular"),
    other_form: localeText("Other form", "Anden formular"),
    referral: localeText("Referral", "Henvisning"),
    manual: localeText("Created manually", "Manuelt oprettet"),
    direct: localeText("Direct visit", "Direkte besøg"),
    bing: "Bing",
    other_search: localeText("Other search engine", "Anden søgemaskine"),
    no_consent: localeText("Tracking declined", "Ingen samtykke"),
    unknown: localeText("Unknown", "Ukendt"),
  };
  return labels[raw] || String(source || "");
}

/*
 * Kilde og medium i én etiket: "Google · organisk".
 *
 * Nøglen er kilde|medium, fordi rapporten ellers kun kan sige, at Google gav
 * elleve henvendelser - ikke om de blev betalt for. En kilde uden medium
 * staar som den altid har gjort.
 */
/*
 * Otte kategorier, og Andre til alt andet.
 *
 * Listen er Tims, og den er lukket: Telefon, Google SEO, Meta SEO, Meta Ads,
 * Google Ads, Henvisning, Bing SEO, Ukendt SEO. Alt udenfor samles i Andre.
 *
 * Grunden til at den er lukket: soejlerne voksede hver gang en ny kombination
 * af kilde og medium dukkede op, og en raekke med ét i siger ingenting om
 * noget som helst. Vaerre endnu lignede formularnavnene kanaler, saa to
 * betalte Google Ads-klik kunne staa under Kontaktformular uden at nogen
 * opdagede det. En fast liste kan laeses paa afstand, og det der falder uden
 * for den, falder i én bunke i stedet for at lave sin egen.
 *
 * To ting foelger af det, og begge er med vilje:
 *
 * 1. En formular er ikke en kanal. contact_form og other_form siger kun,
 *    hvordan de skrev til os - ikke hvor de kom fra - og bliver derfor Ukendt,
 *    praecis som modtagelsesruten nu gemmer nye henvendelser. Hvilken formular
 *    det var, staar fortsat paa henvendelsen selv i form_name.
 * 2. Alt der ikke er maerket som annonce, regnes som SEO. Et skoen, og
 *    begrundelsen er, at en annonce altid efterlader et spor - gclid,
 *    utm_medium=cpc - saa en henvendelse uden det spor er med overvejende
 *    sandsynlighed ikke betalt.
 *
 * Et betalt klik uden kanal ("Ukendt Ads") staar ikke paa listen og falder
 * derfor i Andre. Det er ikke en kategori, der skal findes: har klikket kostet
 * penge, kender vi kanalen. Gaar den tabt, er det et hul i ledningen ind til
 * CRM'et, og det skal lukkes dér - ikke pyntes paa her.
 */
const REPORT_CATEGORY_OTHER = ["Other", "Andre"];

function reportChannelLabel(key) {
  const [kilde, medium] = String(key || "").split("|");
  const k = String(kilde || "").toLowerCase();
  const m = String(medium || "").toLowerCase();
  const betalt = m === "cpc";
  /* En formular siger ikke, hvor de kom fra. Den er ukendt. */
  const kanal = k === "contact_form" || k === "other_form" ? "unknown" : k;

  switch (kanal) {
    case "phone":
      return localeText("Phone", "Telefon");
    case "referral":
      return localeText("Referral", "Henvisning");
    case "google":
      return betalt ? "Google Ads" : "Google SEO";
    case "meta":
      return betalt ? "Meta Ads" : "Meta SEO";
    case "bing":
      return betalt ? localeText(...REPORT_CATEGORY_OTHER) : "Bing SEO";
    case "unknown":
      return betalt
        ? localeText(...REPORT_CATEGORY_OTHER)
        : localeText("Unknown SEO", "Ukendt SEO");
    default:
      return localeText(...REPORT_CATEGORY_OTHER);
  }
}

function reportPaymentMethodLabel(method) {
  const labels = {
    mobilepay: localeText("MobilePay", "MobilePay"),
    bank_transfer: localeText("Bank transfer", "Bankoverførsel"),
    card: localeText("Card", "Kortbetaling"),
    cash: localeText("Cash", "Kontant"),
    other: localeText("Other", "Anden betalingsmåde"),
    unknown: localeText("Not specified", "Betalingsmåde ikke registreret"),
  };
  return labels[String(method || "unknown")] || String(method || "unknown");
}
function reportProviderLabel(provider, source) {
  const p = String(provider || "").toLowerCase();
  const known = {
    vipps_mobilepay: localeText("Via Vipps MobilePay", "Registreret via Vipps MobilePay"),
    dinero: localeText("Via Dinero", "Registreret via Dinero"),
    billy: localeText("Via Billy", "Registreret via Billy"),
    economic: localeText("Via e-conomic", "Registreret via e-conomic"),
  };
  if (known[p]) return known[p];
  if (p) return isDanishLocale ? `Registreret via ${p}` : p;
  const s = String(source || "").toLowerCase();
  if (s === "manual") return localeText("Registered manually", "Registreret manuelt");
  if (s === "accounting_sync") return localeText("Registered via accounting sync", "Registreret via regnskabsintegration");
  if (s === "system") return localeText("Registered automatically", "Registreret automatisk af Lead to Cash");
  if (s === "webhook") return localeText("Registered by payment integration", "Registreret via betalingsintegration");
  if (s === "legacy") return localeText("Older payment – integration source not recorded", "Ældre betaling – integrationskilde ikke registreret");
  return localeText("Integration source not recorded", "Integrationskilde ikke registreret");
}
function reportTermsLabel(item) {
  const days = Number(item?.days || 0);
  return days === 0 ? localeText("Net cash", "Nettokontant") : localeText(`Net ${days} days`, `Netto ${days} dage`);
}
function renderPaymentIntelligence(d) {
  const payments = d.payments || {};
  const ps = payments.summary || {};
  const feeCoverage = Number(ps.fee_coverage_pct || 0);
  const feeLabel = feeCoverage >= 100
    ? formatMoney(ps.fee_minor || 0)
    : `${formatMoney(ps.fee_minor || 0)} · ${feeCoverage.toLocaleString(isDanishLocale ? "da-DK" : "en-GB", {maximumFractionDigits:1})}% ${localeText("of payments have fee data", "af betalingerne har gebyrdata")}`;
  const mini = [
    [localeText("Payments", "Registrerede betalinger"), ps.count || 0],
    [localeText("Paid excl. VAT", "Betalt ekskl. moms"), formatMoney(ps.paid_ex_vat_minor || 0)],
    [localeText("Recorded fees", "Gebyrer registreret direkte på betalinger"), feeLabel],
    [localeText("Effective fee rate", "Gebyrandel for betalinger med registreret gebyr"), `${Number(ps.effective_fee_pct || 0).toLocaleString(isDanishLocale ? "da-DK" : "en-GB", {maximumFractionDigits:2})} %`],
    [localeText("After fees excl. VAT", "Betalt ekskl. moms efter direkte registrerede gebyrer"), formatMoney(ps.net_after_fee_ex_vat_minor || 0)],
  ];
  $("#report-payment-summary").innerHTML = mini.map(([label,value]) => `<div class="report-mini-kpi"><span>${escapeHtml(String(label))}</span><strong>${escapeHtml(String(value))}</strong></div>`).join("");
  const methods = payments.methods || [];
  $("#report-payment-methods").innerHTML = methods.length ? methods.map((m) => {
    const feeKnown = Number(m.fee_known_count || 0) >= Number(m.count || 0);
    const fee = feeKnown ? formatMoney(m.fee_minor || 0) : `${formatMoney(m.fee_minor || 0)}*`;
    return `<tr><td><strong>${escapeHtml(reportPaymentMethodLabel(m.method))}</strong><span class="report-payment-source">${escapeHtml(reportProviderLabel(m.provider,m.source))}</span></td><td class="num">${Number(m.count||0)}</td><td class="num">${escapeHtml(formatMoney(m.paid_ex_vat_minor||0))}</td><td class="num">${escapeHtml(fee)}</td><td class="num">${escapeHtml(Number(m.average_payment_days||0).toLocaleString(isDanishLocale?"da-DK":"en-GB",{maximumFractionDigits:1}))} ${localeText("days","dage")}</td></tr>`;
  }).join("") : `<tr><td colspan="5" class="muted">${escapeHtml(localeText("No paid invoices in this period.","Ingen betalte fakturaer i perioden."))}</td></tr>`;

  const terms = d.payment_terms || {};
  const most = terms.most_used ? reportTermsLabel(terms.most_used) : "—";
  $("#report-payment-terms-summary").innerHTML = [
    [localeText("Invoices", "Færdiggjorte fakturaer"), terms.invoice_count || 0],
    [localeText("Most used", "Mest anvendte betalingsfrist"), most],
    [localeText("Average term", "Gns. betalingsfrist"), `${Number(terms.average_days||0).toLocaleString(isDanishLocale?"da-DK":"en-GB",{maximumFractionDigits:1})} ${localeText("days","dage")}`],
  ].map(([label,value]) => `<div class="report-mini-kpi"><span>${escapeHtml(String(label))}</span><strong>${escapeHtml(String(value))}</strong></div>`).join("");
  renderReportBars("#report-payment-terms", (terms.items || []).map((item) => ({label: reportTermsLabel(item), value:Number(item.count||0), display:`${Number(item.count||0)} · ${Number(item.count||0) && Number(terms.invoice_count||0) ? Math.round(Number(item.count)*100/Number(terms.invoice_count)) : 0}%`})));
}

function reportMiniKpis(selector, rows) {
  const node = $(selector);
  if (!node) return;
  node.innerHTML = rows
    .map(([label, value]) => `<div class="report-mini-kpi"><span>${escapeHtml(String(label))}</span><strong>${escapeHtml(String(value))}</strong></div>`)
    .join("");
}

function reportNote(selector, lines) {
  const node = $(selector);
  if (!node) return;
  node.textContent = lines.join(" ");
  node.hidden = lines.length === 0;
}

/*
 * Two questions the report could not answer before: what a win is worth, and
 * how often work comes in. Both are averages, so both are shown with the
 * spread beside them - one large job among twenty moves a mean further than
 * people expect, and the median is usually the number worth acting on.
 */
/**
 * Husets fakturering i perioden: beloeb og antal, regnet ét sted.
 *
 * Noeglekortet oeverst paa rapporten sagde 366.075,30, mens "Faktureret i alt"
 * i vaerdi-blokken sagde 350.575,30. Forskellen var én faktura paa 15.500, som
 * ikke kunne spores til nogen vundet henvendelse, og som derfor faldt ud af
 * den anden opgoerelse. To tal med det samme navn, regnet paa hver sin maade -
 * og kun det ene stemte med Dinero.
 *
 * Nu kommer begge herfra. Beloebet er summen af fakturaernes subtotal i
 * perioden, krediterede ikke medregnet, og antallet er de samme fakturaer -
 * saa et gennemsnit af de to deler grundlag med sit eget tal.
 */
function reportInvoicedInPeriod(d) {
  const buckets = Object.values(d?.invoices || {}).filter(
    (x) => x && typeof x === "object",
  );
  return {
    minor: Number(d?.kpis?.invoiced_ex_vat_minor ?? 0),
    count: buckets.reduce((sum, x) => sum + Number(x.count || 0), 0),
  };
}

/**
 * Kanalernes vaerdi, svartid og gensalg.
 *
 * Soejlerne ovenfor svarer paa hvor mange. Det her svarer paa hvad de blev
 * til - og det er dét, der afgoer hvor pengene skal hen. En kanal med otte
 * smaa opgaver kan se staerkere ud end en med seks store, indtil beloebene
 * staar ved siden af.
 *
 * Kategorierne er de samme otte som soejlerne, og de laegges sammen med den
 * samme funktion. Regnede tabellen sine egne, kunne de to komme til at
 * gruppere forskelligt om de samme henvendelser.
 */
function channelValueRows(d) {
  const perKanal = d?.business?.channels || {};
  const samlet = {};

  const put = (key, felt, vaerdi) => {
    const navn = reportChannelLabel(key);
    samlet[navn] ??= { antal: 0, vundet: 0, tabt: 0, minor: 0, dage: [] };
    samlet[navn][felt] += vaerdi;
  };

  for (const [key, antal] of Object.entries(d?.channels || {})) put(key, "antal", Number(antal) || 0);
  for (const [key, n] of Object.entries(d?.channels_won || {})) put(key, "vundet", Number(n) || 0);
  for (const [key, n] of Object.entries(d?.channels_lost || {})) put(key, "tabt", Number(n) || 0);
  for (const [key, post] of Object.entries(perKanal)) {
    put(key, "minor", Number(post?.ex_vat_minor) || 0);
    const navn = reportChannelLabel(key);
    if (post?.cycle_days !== null && post?.cycle_days !== undefined) {
      /*
       * Medianerne vejes med antallet bag dem. Et simpelt gennemsnit af to
       * medianer ville lade en kanal med én sag veje lige saa tungt som en
       * med ti.
       */
      samlet[navn].dage.push([Number(post.cycle_days), Number(post.cycle_count) || 0]);
    }
  }

  const raekker = Object.entries(samlet)
    .map(([navn, x]) => {
      const afgjort = x.vundet + x.tabt;
      const vaegt = x.dage.reduce((s, [, n]) => s + n, 0);
      const dage = vaegt ? x.dage.reduce((s, [v, n]) => s + v * n, 0) / vaegt : null;
      return {
        navn,
        vundet: x.vundet,
        afgjort,
        minor: x.minor,
        rate: afgjort >= REPORT_MIN_DECIDED ? Math.round((x.vundet * 100) / afgjort) : null,
        dage,
      };
    })
    .filter((x) => x.vundet > 0 || x.afgjort > 0)
    .sort((a, b) => b.minor - a.minor || b.vundet - a.vundet);

  /*
   * Arbejde uden en henvendelse bag sig.
   *
   * En opgave oprettet paa en kunde uden en eneste vundet henvendelse, og en
   * faktura der ikke kan spores til nogen. Det blev smidt vaek foer - og det
   * er lige saa rigtige penge som resten. Det har bare ingen kanal, saa det
   * kan ikke staa under en af de otte; det faar sin egen linje nederst.
   */
  const uden = Number(d?.won_lead_value?.unattached_ex_vat_minor || 0);
  if (uden > 0) {
    raekker.push({ navn: localeText("No enquiry behind it", "Uden henvendelse"), vundet: 0, afgjort: 0, minor: uden, rate: null, dage: null, uden: true });
  }

  return raekker;
}

/**
 * Mindste antal afgjorte, foer en vinderate overhovedet vises.
 *
 * En rate paa faa afgjorte er ikke en rate, det er en anekdote. "100%" paa to
 * sager faar nogen til at fordoble budgettet. Under graensen staar broeken i
 * stedet, og saa kan man selv se, hvor lidt der er bag.
 */
const REPORT_MIN_DECIDED = 5;

/**
 * Gaar det op eller ned?
 *
 * Soejlerne viser hver maaned for sig, men ikke retningen - og det er
 * retningen, man handler paa. Sammenligningen er den seneste HELE maaned mod
 * den foer: den igangvaerende maaned er altid lavere, fordi den ikke er
 * faerdig, og den ville faa alt til at se ud som om det falder.
 *
 * Antallet af hele maaneder staar ved siden af. To maaneders data er ikke en
 * udvikling, det er to tal - og uden antallet kunne en pil paa to maaneder
 * ikke skelnes fra en paa to aar.
 */
/**
 * En kurve over tid, tegnet som SVG.
 *
 * Ingen graflib. Appen henter ingen scripts udefra, og en kurve er en
 * polyline - det er ikke vaerd at tage et bibliotek ind for.
 *
 * Y-aksen begynder ALTID ved nul. En akse, der begynder ved laveste
 * maaaling, goer en stigning paa tre procent til en bakke; det er den
 * nemmeste maade at lyve med et diagram, og den sker af sig selv, hvis man
 * ikke bestemmer sig.
 *
 * Tegnes uden faste pixelmaal: viewBox og width:100% goer, at den fylder
 * kortet og foelger med paa en telefon.
 */
function reportLineChart(data) {
  const labels = data?.labels || [];
  const serier = (data?.series || []).filter((s) => s && Array.isArray(s.tal));
  if (labels.length === 0 || serier.length === 0) {
    return `<p class="empty small">${escapeHtml(localeText("No data in this period.", "Ingen data i den valgte periode."))}</p>`;
  }

  const B = 600;
  /*
   * Tolv ekstra pixels forneden, fordi etiketten nu kan have to linjer:
   * maanedsnummeret og - ved aarets foerste - aarstallet under det. Selve
   * tegnefladen er den samme; bunden foelger med, saa kurven ikke bliver
   * fladere af at der kom en linje tekst under den.
   */
  const H = 192;
  /*
   * En lodret akse til venstre, naar tallene er kroner. Tim, 30-11-2026.
   *
   * Beloeb skrevet paa hvert punkt tager mere plads end kurven selv:
   * "184.852 kr." tolv gange daekker den linje, man er kommet for at se. Paa
   * en akse staar de fire-fem tal én gang, og punktets eget beloeb kommer
   * frem, naar musen hviler paa det.
   *
   * Dage og stk. beholder tallet paa punktet. De er korte, og paa to kurver
   * oven i hinanden - MobilePay og bank - siger en faelles akse ikke hvilken
   * af dem et punkt hoerer til.
   */
  const medAkse = data?.akse === true;
  /*
   * Plads til "200k" eller "1,2M" og ikke en tomme mere. Hver pixel her er
   * taget fra kurven, og det er kurven, man kigger paa.
   */
  const venstre = medAkse ? 46 : 6;
  const hoejre = B - 6;
  /* Plads foroven til tallet over det hoejeste punkt - ellers klippes det. */
  const top = medAkse ? 14 : 30;
  const bund = H - 36;

  const alle = serier.flatMap((s) => s.tal.filter((v) => v !== null && v !== undefined).map(Number));
  const maks = Math.max(1, ...alle);
  /*
   * Trinnet skal vaere et tal, man kan regne i hovedet: 50.000, ikke 46.213.
   * Derfor et af 1, 2, 2,5 og 5 gange en tier-potens - det er dem, en akse
   * kan laeses paa uden at taelle.
   */
  const pentTrin = (hoejest, oensket) => {
    const raa = hoejest / Math.max(1, oensket);
    const ti = Math.pow(10, Math.floor(Math.log10(raa || 1)));
    for (const m of [1, 2, 2.5, 5, 10]) {
      if (ti * m >= raa) return ti * m;
    }
    return ti * 10;
  };
  const trin = medAkse ? pentTrin(maks, 4) : 0;
  /* Lidt luft over den hoejeste, saa punktet ikke klistrer til kanten - og
     med en akse i stedet op til naeste hele trin, saa toppen er et tal. */
  const loft = medAkse ? Math.max(trin, Math.ceil(maks / trin) * trin) : maks * 1.12;

  const x = (i) => (labels.length === 1 ? (venstre + hoejre) / 2 : venstre + (i * (hoejre - venstre)) / (labels.length - 1));
  const y = (v) => bund - (Number(v) / loft) * (bund - top);

  const format = data?.format;
  /*
   * Aksen har sin egen, korte skrivemaade: 50k, 100k, 150k. "184.852 kr."
   * fem gange ned ad venstre side er en tabel, ikke en akse - og det er
   * stoerrelsesordenen, man laeser dér. Det praecise beloeb staar i
   * punktets forklaringsboks.
   */
  const akseFormat = data?.akseFormat;

  /*
   * Aksen selv: en svag linje pr. trin og tallet ude til venstre. Linjerne
   * tegnes foerst, saa kurven ligger oven paa dem og ikke omvendt.
   */
  let akse = "";
  if (medAkse) {
    const antal = Math.round(loft / trin);
    for (let t = 0; t <= antal; t++) {
      const vaerdi = t * trin;
      const yv = y(vaerdi);
      /* Nullinjen er aksen selv; en gitterlinje oven i den bliver en tyk streg. */
      akse +=
        (t === 0
          ? ""
          : `<line x1="${venstre}" y1="${yv.toFixed(1)}" x2="${hoejre}" y2="${yv.toFixed(1)}" class="report-chart-grid"></line>`) +
        `<text x="${venstre - 8}" y="${(yv + 4).toFixed(1)}" text-anchor="end" class="report-chart-axis-label">${escapeHtml(akseFormat ? akseFormat(vaerdi) : format ? format(vaerdi, -1) : String(vaerdi))}</text>`;
    }
  }
  const linjer = serier
    .map((s, si) => {
      const punkter = s.tal
        .map((v, i) => (v === null || v === undefined ? null : `${x(i).toFixed(1)},${y(v).toFixed(1)}`))
        .filter(Boolean);
      if (punkter.length === 0) return "";
      /*
       * Punktets eget tal ligger i en <title>. Det er browserens egen
       * forklaringsboks: den virker uden en linje javascript, den foelger
       * musen, og den naas ogsaa med tastatur. Naar beloebet ikke laengere
       * staar skrevet paa kurven, er det her, det kan hentes.
       */
      const prikker = s.tal
        .map((v, i) => {
          if (v === null || v === undefined) return "";
          const hvad = format ? `${labels[i]}: ${format(v, i)}` : `${labels[i]}: ${v}`;
          const navn = s.navn ? `${s.navn} - ` : "";
          return (
            `<circle cx="${x(i).toFixed(1)}" cy="${y(v).toFixed(1)}" r="3.5" fill="${s.farve}">` +
            `<title>${escapeHtml(navn + hvad)}</title></circle>`
          );
        })
        .join("");
      const streg =
        punkter.length > 1
          ? `<polyline points="${punkter.join(" ")}" fill="none" stroke="${s.farve}" stroke-width="2.5" stroke-linejoin="round" stroke-linecap="round"></polyline>`
          : "";
      /*
       * Tallet ved hvert punkt. Uden det kan kurven vise retningen, men ikke
       * hvad der maales i - og en kurve uden enhed kan ikke bruges til noget.
       *
       * Foerste kurve skriver over punktet, de oevrige under. Ligger to
       * kurver taet, som MobilePay og bank i november, ville tallene ellers
       * staa oven i hinanden.
       *
       * Yderpunkterne ankres ind mod midten, saa teksten ikke rager ud over
       * kanten af grafen.
       */
      const over = si === 0;
      const tal = s.tal
        .map((v, i) => {
          if (v === null || v === undefined || !format || medAkse) return "";
          const anker = i === 0 ? "start" : i === s.tal.length - 1 ? "end" : "middle";
          const ty = over ? y(v) - 9 : y(v) + 16;
          return `<text x="${x(i).toFixed(1)}" y="${ty.toFixed(1)}" text-anchor="${anker}" class="report-chart-value" fill="${s.farve}">${escapeHtml(format(v, i))}</text>`;
        })
        .join("");
      return streg + prikker + tal;
    })
    .join("");

  /*
   * Hver maaned staar under sit eget punkt. Tim, 30-11-2026.
   *
   * Foer stod kun den foerste og den sidste, naar der var mange: "2026-01" i
   * venstre side, "2026-12" i hoejre, og alt derimellem skulle taelles. Et
   * punkt, man ikke kan saette en maaned paa, kan man ikke bruge til noget.
   *
   * Derfor maanedsnummeret alene. "2026-01" tolv gange fylder fire gange mere
   * end der er plads til, mens "01" staar klart paa de halvtreds pixels, hver
   * maaned faar. Aarstallet kommer under den foerste etiket og under hver ny
   * januar, saa det stadig fremgaar hvilket aar der ses paa - ogsaa naar
   * perioden gaar hen over et aarsskifte.
   */
  const settAar = new Set();
  const navne = labels
    .map((etiket, i) => {
      const tekst = String(etiket);
      const erMaaned = tekst.length === 7 && tekst.charAt(4) === "-";
      const aar = erMaaned ? tekst.slice(0, 4) : "";
      const nytAar = erMaaned && !settAar.has(aar);
      if (erMaaned) settAar.add(aar);
      const dele = erMaaned ? (i === 0 || nytAar ? [tekst.slice(5), aar] : [tekst.slice(5)]) : [tekst];
      const anker = i === 0 ? "start" : i === labels.length - 1 ? "end" : "middle";
      const tspan = dele
        .map((del, nr) => `<tspan x="${x(i).toFixed(1)}" dy="${nr === 0 ? 0 : 11}">${escapeHtml(del)}</tspan>`)
        .join("");
      return `<text y="${H - 15}" text-anchor="${anker}" class="report-chart-label">${tspan}</text>`;
    })
    .join("");

  return (
    `<svg viewBox="0 0 ${B} ${H}" role="img" class="report-chart-svg" preserveAspectRatio="xMidYMid meet">` +
    `<line x1="${venstre}" y1="${bund}" x2="${hoejre}" y2="${bund}" class="report-chart-axis"></line>` +
    akse +
    linjer +
    navne +
    "</svg>"
  );
}

/** Signaturen under en graf med mere end én kurve. */
function reportChartLegend(serier) {
  return (
    '<p class="report-legend">' +
    serier
      .map((s) => `<span><i style="background:${s.farve}"></i>${escapeHtml(s.navn)}</span>`)
      .join("") +
    "</p>"
  );
}

function reportTrend(serie) {
  const hele = (serie || []).filter((x) => x && x.vaerdi !== null && x.vaerdi !== undefined);
  if (hele.length < 2) {
    return { pct: null, sidste: hele.length ? Number(hele[hele.length - 1].vaerdi) : null, maaneder: hele.length };
  }
  const sidste = Number(hele[hele.length - 1].vaerdi);
  const foer = Number(hele[hele.length - 2].vaerdi);

  return {
    pct: foer > 0 ? Math.round(((sidste - foer) * 100) / foer) : null,
    sidste,
    maaneder: hele.length,
  };
}

/** Maaneden vi staar i. Den er aldrig faerdig, saa den maa ikke saettes op mod en hel. */
function reportCurrentMonth() {
  const nu = new Date();
  return `${nu.getFullYear()}-${String(nu.getMonth() + 1).padStart(2, "0")}`;
}

function renderOverTime(d) {
  const iGang = reportCurrentMonth();

  /* Henvendelser pr. maaned. Rapporten mærker selv de hele. */
  const henvendelser = ((d?.enquiry_rate || {}).months || [])
    .filter((m) => m && m.month !== iGang && m.complete !== false)
    .map((m) => ({ maaned: m.month, vaerdi: Number(m.count || 0) }));

  /* Fakturering pr. maaned, ekskl. moms. */
  const maaneder = (d?.months || []).filter((m) => m && m.month !== iGang);
  const omsaetning = maaneder.map((m) => ({ maaned: m.month, vaerdi: Number(m.invoiced_subtotal_minor || 0) }));

  const t1 = reportTrend(henvendelser);
  const t2 = reportTrend(omsaetning);

  const pil = (pct) => (pct === null ? "—" : `${pct > 0 ? "↑" : pct < 0 ? "↓" : "→"} ${Math.abs(pct)} %`);
  const maanedsord = (n) => `${n} ${n === 1 ? localeText("month", "måned") : localeText("months", "måneder")}`;

  /*
   * Gennemsnittet deles med de maaneder, der faktisk har tal - ikke med
   * aarets tolv. Der blev ikke faktureret foer september, og at dele med
   * tolv ville give et tal, ingen maaned har ligget i naerheden af.
   */
  const sum = omsaetning.reduce((a, x) => a + x.vaerdi, 0);
  const snit = omsaetning.length ? Math.round(sum / omsaetning.length) : 0;

  reportMiniKpis("#report-over-time", [
    [localeText("Enquiries, latest month", "Henvendelser, seneste hele måned"), t1.sidste === null ? "—" : String(t1.sidste)],
    [localeText("Change", "Ændring"), pil(t1.pct)],
    [localeText("Revenue, latest month", "Omsætning, seneste hele måned"), t2.sidste === null ? "—" : formatMoney(t2.sidste)],
    [localeText("Change", "Ændring"), pil(t2.pct)],
    [
      localeText("Average invoiced per month", "Gns. faktureret pr. måned"),
      omsaetning.length ? `${formatMoney(snit)} · ${maanedsord(omsaetning.length)}` : "—",
    ],
  ]);

  /*
   * Og kurverne. Tallene ovenfor siger hvor meget og hvilken vej; kurven
   * siger om det er en bevaegelse eller et udsving.
   */
  /*
   * Aksens egen skrivemaade: 50k, 100k, 150k.
   *
   * Tallene kommer i oere, saa de deles foerst med hundrede. Under tusind
   * kroner staar beloebet helt - "800" siger mere end "0,8k" - og over en
   * million skiftes til M, saa et aars omsaetning ikke bliver til "2400k".
   * En halv af hver: 2,5k og 1,2M, fordi trinnet kan vaere to en halv.
   */
  const kortBeloeb = (oere) => {
    const kr = Math.round(Number(oere || 0) / 100);
    const tal = (v, d) => v.toLocaleString(localeText("en-GB", "da-DK"), { maximumFractionDigits: d });
    if (Math.abs(kr) >= 1000000) return `${tal(kr / 1000000, 1)}M`;
    if (Math.abs(kr) >= 10000) return `${tal(Math.round(kr / 1000), 0)}k`;
    if (Math.abs(kr) >= 1000) return `${tal(kr / 1000, 1)}k`;
    return tal(kr, 0);
  };

  const graf = (selector, raekker, farve, format, akse = false) => {
    const node = $(selector);
    if (!node) return;
    node.innerHTML = reportLineChart({
      labels: raekker.map((r) => r.maaned),
      series: [{ navn: "", farve, tal: raekker.map((r) => r.vaerdi) }],
      format,
      akse,
      akseFormat: akse ? kortBeloeb : undefined,
    });
  };
  /*
   * Aksen er den samme for alle kurverne: hver maaned i den valgte periode,
   * ogsaa dem uden noget i. Tim, 30-11-2026 - "saa ved jeg godt at vi faar en
   * masse maaneder med 0, men saadan maa det vaere".
   *
   * Foer stod hver kurve paa sin egen akse: henvendelser paa august-oktober,
   * omsaetning paa september-oktober, vundet paa hele aaret. Tre kurver over
   * hinanden, hvor den samme vandrette position var tre forskellige maaneder
   * - de kunne ikke holdes op mod hinanden.
   *
   * Listen kommer fra rapporten (won_value_months), saa loftet paa antallet
   * af maaneder findes ét sted og ikke i to udgaver, der kan drive fra
   * hinanden. Er den tom - den afgraensede rapport sender ingen - staar hver
   * kurve paa sine egne maaneder som foer.
   */
  const akse = (d?.won_value_months || []).map((m) => String(m?.month || "")).filter(Boolean);
  const paaAkse = (raekker, tom) => {
    if (akse.length === 0) return raekker;
    const kendt = new Map(raekker.map((r) => [r.maaned, r.vaerdi]));
    return akse.map((m) => ({ maaned: m, vaerdi: kendt.has(m) ? kendt.get(m) : tom }));
  };

  /*
   * Kurverne viser hele perioden, ogsaa den igangvaerende maaned: den er en
   * del af aaret. Tallene foroven gaar stadig uden om den - en maaned, der
   * ikke er faerdig, kan ikke saettes op mod en hel, og det er dér, det ville
   * goere skade.
   */
  const henvendelserHele = paaAkse(
    ((d?.enquiry_rate || {}).months || []).map((m) => ({ maaned: String(m?.month || ""), vaerdi: Number(m?.count || 0) })),
    0,
  );
  const omsaetningHele = paaAkse(
    (d?.months || []).map((m) => ({ maaned: String(m?.month || ""), vaerdi: Number(m?.invoiced_subtotal_minor || 0) })),
    0,
  );

  graf("#report-chart-enquiries", henvendelserHele, "var(--accent)", (v) => String(Math.round(v)));
  /*
   * Beloeb uden oerer paa grafen. "184.852,30 kr." fylder mere end afstanden
   * mellem to maaneder, og de tredive oerer afgoer ingenting, naar man kigger
   * paa en kurve.
   */
  const penge = (v) => formatMoney(Math.round(v / 100) * 100).replace(/[.,]00\b/, "");
  graf("#report-chart-revenue", omsaetningHele, "#17a673", penge, true);

  /*
   * Vundet pr. maaned.
   *
   * Omsaetningskurven siger hvad der er faktureret, og den halter altid
   * bagefter: en sag vundet i november bliver foerst til penge i december
   * eller januar. Den her er den samme forretning set fra den anden ende.
   *
   * Antallet staar efter beloebet. En halv million paa én sag og en halv
   * million paa ti er to vidt forskellige maaneder, og et beloeb alene kan
   * ikke skelne dem.
   */
  /*
   * Vundet pr. maaned staar paa hele aksen - det er den, aksen kommer fra -
   * og den igangvaerende maaned er med. Den er ikke faerdig, men en maaned,
   * der mangler midt i et aar, ligner en fejl.
   */
  const vundet = (d?.won_value_months || []).filter(Boolean);
  graf(
    "#report-chart-won",
    vundet.map((m) => ({ maaned: m.month, vaerdi: Number(m.ex_vat_minor || 0) })),
    "#f0ad4e",
    (v, i) => {
      const beloeb = penge(v);
      const antal = Number(vundet[i]?.won_count || 0);
      return antal > 0 ? `${beloeb} · ${antal}` : beloeb;
    },
    true,
  );

  /* ---- betalingstid pr. maaned ---- */
  const raekker = (d?.payments?.methods_by_month || []).reduce((ud, r) => {
    const m = String(r.month || "");
    ud[m] ??= {};
    ud[m][String(r.method || "")] = { dage: Number(r.average_payment_days || 0), antal: Number(r.count || 0) };
    return ud;
  }, {});
  const metoder = [...new Set((d?.payments?.methods_by_month || []).map((r) => String(r.method || "")))];
  const krop = $("#report-payment-days");
  if (!krop) return;

  /*
   * Samme akse som de andre kurver. En maaned uden betalinger faar ikke nul
   * dage - nul ville betyde "betalt med det samme" - den faar ingenting, og
   * kurven springer over den.
   */
  const maanedsnoegler = akse.length > 0 ? akse : Object.keys(raekker).sort();
  /*
   * En kurve pr. metode. Tabellen stod her foer - den var laesbar, men den
   * viste ikke om betalingstiden er paa vej op eller ned, og det var dét,
   * spoergsmaalet handlede om.
   */
  const FARVER = ["var(--accent)", "#17a673", "#d2344a", "#f0a23a"];
  const serier = metoder.map((metode, i) => ({
    navn: reportPaymentMethodLabel(metode),
    farve: FARVER[i % FARVER.length],
    tal: maanedsnoegler.map((m) => (raekker[m]?.[metode] ? raekker[m][metode].dage : null)),
  }));

  krop.innerHTML =
    (serier.length > 1 ? reportChartLegend(serier) : "") +
    reportLineChart({
      labels: maanedsnoegler,
      series: serier,
      format: (v) => `${v} ${localeText("days", "dage")}`,
    });

}

function renderChannelValue(d) {
  const b = d?.business || {};
  const raekker = channelValueRows(d);
  const MINDSTE_AFGJORTE = REPORT_MIN_DECIDED;

  const krop = $("#report-channel-value");
  if (krop) {
    krop.innerHTML = raekker.length
      ? raekker
          .map((x) => {
            const afKlar = localeText("of", "af");
            const afgjortTekst = x.uden ? "—" : `${x.vundet} ${afKlar} ${x.afgjort}`;
            const rate = x.rate === null ? "—" : `${x.rate} %`;
            const snit = x.vundet > 0 ? formatMoney(Math.round(x.minor / x.vundet)) : "—";
            const tid =
              x.dage === null
                ? "—"
                : `${Math.round(x.dage)} ${localeText("days", "dage")}`;
            return `<tr><td>${escapeHtml(x.navn)}</td><td>${escapeHtml(afgjortTekst)}</td><td class="num">${escapeHtml(rate)}</td><td class="num">${escapeHtml(formatMoney(x.minor))}</td><td class="num">${escapeHtml(snit)}</td><td class="num">${escapeHtml(tid)}</td></tr>`;
          })
          .join("")
      : `<tr><td colspan="6" class="muted">${escapeHtml(localeText("No data in this period.", "Ingen data i den valgte periode."))}</td></tr>`;
  }

  const cykel = b.cycle || {};
  const noter = [
    localeText(
      `"Won" is of the decided enquiries; the open ones are not counted either way. A win rate needs at least ${MINDSTE_AFGJORTE} decided to be shown.`,
      `"Vundet" er af de afgjorte; de åbne tæller hverken for eller imod. En vinderate kræver mindst ${MINDSTE_AFGJORTE} afgjorte for at blive vist.`,
    ),
  ];
  if (cykel.median_days !== null && cykel.median_days !== undefined) {
    noter.push(
      localeText(
        `Across every channel the middle enquiry took ${Math.round(cykel.median_days)} days, and the longest ${Math.round(cykel.longest_days || 0)}.`,
        `På tværs af alle kanaler tog den midterste henvendelse ${Math.round(cykel.median_days)} dage, og den længste ${Math.round(cykel.longest_days || 0)}.`,
      ),
    );
  }
  reportNote("#report-channel-value-note", noter);

  /* ---- svartid ---- */
  const svar = b.response || {};
  const timer = svar.median_hours;
  const tidTekst =
    timer === null || timer === undefined
      ? "—"
      : timer < 48
        ? `${Math.round(timer)} ${localeText("hours", "timer")}`
        : `${Math.round(timer / 24)} ${localeText("days", "dage")}`;
  reportMiniKpis("#report-response", [
    [localeText("Typical response", "Typisk svartid"), tidTekst],
    [
      localeText("Within a day", "Inden for et døgn"),
      svar.count ? `${Math.round((Number(svar.within_day || 0) * 100) / svar.count)} %` : "—",
    ],
    [localeText("Still untouched", "Stadig urørt"), String(Number(svar.untouched || 0))],
  ]);
  reportNote(
    "#report-response-note",
    Number(svar.untouched || 0) > 0
      ? [
          localeText(
            "The untouched ones are not in the typical time - we do not yet know how long they will lie there.",
            "De urørte tæller ikke med i den typiske svartid - vi ved endnu ikke, hvor længe de kommer til at ligge.",
          ),
        ]
      : [],
  );

  /* ---- gensalg ---- */
  const igen = b.repeat || {};
  const andel = (del, hele) => (hele > 0 ? `${Math.round((del * 100) / hele)} %` : "—");
  reportMiniKpis("#report-repeat", [
    [
      localeText("Of what was won", "Af det vundne"),
      Number(igen.won || 0)
        ? `${andel(Number(igen.repeat_won || 0), Number(igen.won))} · ${Number(igen.repeat_won || 0)} ${localeText("of", "af")} ${Number(igen.won)}`
        : "—",
    ],
    [
      localeText("Of the revenue", "Af omsætningen"),
      Number(igen.ex_vat_minor || 0)
        ? `${andel(Number(igen.repeat_ex_vat_minor || 0), Number(igen.ex_vat_minor))} · ${formatMoney(Number(igen.repeat_ex_vat_minor || 0))}`
        : "—",
    ],
    [localeText("Returning customers", "Kunder der kom igen"), String(Number(igen.customers || 0))],
  ]);
}

function renderReportInsights(d) {
  const decimals = (value) =>
    Number(value || 0).toLocaleString(isDanishLocale ? "da-DK" : "en-GB", { maximumFractionDigits: 1 });
  // Written out rather than "1 faktura(er)".
  const invoiceWord = (n) => (n === 1 ? localeText("invoice", "faktura") : localeText("invoices", "fakturaer"));
  const enquiryWord = (n) => (n === 1 ? localeText("enquiry", "henvendelse") : localeText("enquiries", "henvendelser"));
  const monthName = (iso) => {
    const parsed = new Date(`${String(iso || "").slice(0, 10)}T00:00:00`);
    return Number.isNaN(parsed.getTime())
      ? String(iso || "")
      : parsed.toLocaleDateString(isDanishLocale ? "da-DK" : "en-GB", { month: "long", year: "numeric" });
  };

  const v = d.won_lead_value || {};
  const faktureret = reportInvoicedInPeriod(d);
  const aftalt = d.kpis?.agreed_job_work || { minor: 0, jobs: 0 };
  const invoicedLeads = Number(v.invoiced_count || 0);
  const noValue = localeText("No invoiced enquiries yet", "Ingen fakturerede endnu");
  reportMiniKpis("#report-won-value", [
    [localeText("Won in the period", "Vundet i perioden"), Number(v.won_count || 0)],
    /*
     * De tre grupper udelukker hinanden og summer til vundet i perioden.
     * Før stod "heraf faktureret", "vundet endnu ikke faktureret" og "uden
     * faktura og uden tilbud" side om side, og de summede til mere end der var
     * vundet: den midterste talte enhver sag med noget til gode, også de
     * fakturerede, der kun var faktureret delvist.
     */
    [localeText("Of those, invoiced", "Heraf faktureret"), Number(v.group_invoiced_count || 0)],
    [
      localeText("Not invoiced, but priced", "Ikke faktureret, men prissat"),
      Number(v.group_priced_not_invoiced_count || 0),
    ],
    /*
     * De uden faktura og uden aftalt pris, delt i to.
     *
     * Før stod de som ét tal, og det var misvisende: to af dem havde et
     * estimat skrevet på henvendelsen, og det estimat står med sit beløb på
     * kundelisten og tæller med i den samlede kundeværdi. Kortet sagde altså
     * "hverken faktura, tilbud eller budget" om en henvendelse, man kunne se
     * et beløb på en skærm længere henne.
     *
     * De to kategorier summer til det gamle tal, så de tre grupper stadig
     * giver vundet i perioden. Falder kategorierne bort - en ældre server -
     * står det gamle tal igen, samlet.
     */
    ...(v.value_categories
      ? [
          [
            localeText("Estimate only", "Kun et estimat"),
            Number(v.value_categories.estimated_only || 0),
          ],
          [
            localeText("No amount at all", "Uden noget beløb"),
            Number(v.value_categories.no_value || 0),
          ],
        ]
      : [
          [
            localeText("No invoice, quote or budget", "Hverken faktura, tilbud eller budget"),
            Number(v.group_unpriced_count || 0),
          ],
        ]),
    /*
     * Husets fakturering, samme tal som noeglekortet oeverst. Her stod
     * vaerdi-blokkens eget total, der kun talte fakturaer med spor til en
     * vundet henvendelse - to tal med samme navn og 15.500 til forskel.
     */
    [localeText("Invoiced in total", "Faktureret i alt"), formatMoney(faktureret.minor)],
    [
      localeText("Average where the value is known", "Gns. hvor værdien er kendt"),
      Number(v.known_value_count || 0)
        ? `${formatMoney(v.known_value_average_ex_vat_minor || 0)} · ${Number(v.known_value_count)} ${enquiryWord(Number(v.known_value_count))}`
        : "—",
    ],
    [
      /*
       * Aftalt arbejde uden faktura, talt pr. OPGAVE.
       *
       * Her stod rapportens egen restopgoerelse, som byggede paa henvendelser
       * vundet i perioden. En opgave uden en henvendelse bag sig kunne derfor
       * aldrig komme med - 20.400 kr. planlagt arbejde var usynligt - og en
       * opgave, hvis henvendelse manglede en vundet-dato, faldt ogsaa ud.
       * Staar der et aftalt beloeb paa en opgave, taeller det, og der skal
       * ikke en henvendelse til.
       *
       * Kun budgetter, ikke estimater: et budget staar paa en opgave, der
       * findes. Det fakturerede er allerede trukket fra, saa en opgave, der
       * er betalt, taeller nul - det realiserede vinder over det aftalte.
       */
      localeText("Left to invoice", "Mangler at blive faktureret"),
      Number(aftalt.jobs || 0)
        ? `${formatMoney(aftalt.minor || 0)} · ${Number(aftalt.jobs)} ${Number(aftalt.jobs) === 1 ? localeText("job", "opgave") : localeText("jobs", "opgaver")}`
        : "—",
    ],
    [localeText("Median", "Median"), invoicedLeads ? formatMoney(v.median_ex_vat_minor || 0) : "—"],
    [localeText("Lowest", "Laveste"), invoicedLeads ? formatMoney(v.lowest_ex_vat_minor || 0) : "—"],
    [localeText("Highest", "Højeste"), invoicedLeads ? formatMoney(v.highest_ex_vat_minor || 0) : "—"],
    /*
     * Det eneste gennemsnit af faktureringen, der kan deles med tallet over
     * sig: husets fakturering delt med de fakturaer, den bestaar af.
     *
     * "Gns. pr. faktureret vundet henvendelse" stod her ogsaa. Den deler med
     * vundne henvendelser, og det kan ikke lade sig goere, naar taelleren er
     * husets samlede fakturering: den ene faktura uden spor til en vundet
     * henvendelse ville blive lagt oven i de henvendelser, der ikke skabte
     * den. Medianen og yderpunkterne nedenfor siger stadig noget om den
     * enkelte vundne henvendelse, og de staar paa deres eget grundlag.
     */
    [
      localeText("Average per issued invoice", "Gns. pr. udstedt faktura"),
      faktureret.count ? formatMoney(Math.round(faktureret.minor / faktureret.count)) : "—",
    ],
  ]);

  /*
   * An invoice with no enquiry of its own is placed on the customer's most
   * recent win. That is an assumption, so it is counted out loud rather than
   * folded silently into the average.
   */
  const viaContact = Number(v.via_contact_count || 0);
  const unattributed = Number(v.unattributed_count || 0);
  const unpriced = Number(v.unpriced_count || 0);
  const valueNotes = [];
  if (Number(v.estimated_count || 0)) {
    valueNotes.push(
      localeText(
        "The estimate values work that is won but not yet billed at its accepted quote, or the job's budget where there is no quote. Without it the average is built on the enquiries that finished first, which are the small ones.",
        "Det anslåede gennemsnit værdisætter vundet arbejde der endnu ikke er faktureret ud fra det accepterede tilbud, eller opgavens budget hvor der ikke er et tilbud. Uden det er gennemsnittet bygget på de henvendelser der blev færdige først, og det er de små.",
      ),
    );
  }
  if (unpriced > 0) {
    valueNotes.push(
      localeText(
        `${unpriced} won ${enquiryWord(unpriced)} ${unpriced === 1 ? "has" : "have"} neither an invoice nor an accepted quote, so ${unpriced === 1 ? "it is" : "they are"} left out of the estimate.`,
        `${unpriced} vundet ${enquiryWord(unpriced)} har hverken faktura eller accepteret tilbud og indgår derfor ikke i det anslåede gennemsnit.`,
      ),
    );
  }
  if (viaContact > 0) {
    valueNotes.push(
      localeText(
        `${viaContact} ${invoiceWord(viaContact)} placed on the customer's most recent win, having no enquiry of their own.`,
        `${viaContact} ${invoiceWord(viaContact)} er henført til kundens senest vundne henvendelse, fordi de ikke selv har en.`,
      ),
    );
  }
  if (unattributed > 0) {
    valueNotes.push(
      localeText(
        `${unattributed} ${invoiceWord(unattributed)} issued in the period trace to no won enquiry at all and are not included.`,
        `${unattributed} ${invoiceWord(unattributed)} udstedt i perioden kan ikke spores til nogen vundet henvendelse og er ikke regnet med.`,
      ),
    );
  }
  reportNote("#report-won-value-note", valueNotes);

  const r = d.enquiry_rate || {};
  const tooShort = r.reliable !== true;
  const completeMonths = Number(r.complete_months || 0);
  reportMiniKpis("#report-enquiry-rate", [
    [localeText("Enquiries in the period", "Henvendelser i perioden"), Number(r.leads || 0)],
    [localeText("Average per month", "Gns. pr. måned"), tooShort ? "—" : decimals(r.per_month)],
    [localeText("Average per week", "Gns. pr. uge"), tooShort ? "—" : decimals(r.per_week)],
    [localeText("Median month", "Median-måned"), completeMonths ? decimals(r.median) : "—"],
    [localeText("Busiest month", "Travleste måned"), r.busiest ? `${r.busiest.month} · ${Number(r.busiest.count || 0)}` : "—"],
    [localeText("Quietest month", "Stilleste måned"), r.quietest ? `${r.quietest.month} · ${Number(r.quietest.count || 0)}` : "—"],
  ]);

  const rateNotes = [];
  if (r.clamped) {
    rateNotes.push(
      localeText(
        `Counted from the first enquiry, ${monthName(r.from)}. Earlier months are left out — they are not quiet months, they are months before there was anything to record.`,
        `Regnet fra den første henvendelse i ${monthName(r.from)}. Tidligere måneder er udeladt — de er ikke stille måneder, de ligger før der var noget at registrere.`,
      ),
    );
  }
  if (r.ahead_of_time) {
    rateNotes.push(
      localeText(
        "Counted up to today. The rest of the period has not happened yet, so it is left out rather than counted as quiet.",
        "Regnet frem til i dag. Resten af perioden er ikke sket endnu, så den tæller ikke med som stille tid.",
      ),
    );
  }
  if (tooShort) {
    rateNotes.push(
      localeText(
        `The period is ${Number(r.days || 0)} days. That is too short to say anything about a month.`,
        `Perioden er ${Number(r.days || 0)} dage. Det er for kort til at sige noget om en måned.`,
      ),
    );
  }
  if (!completeMonths) {
    rateNotes.push(
      localeText(
        "Highest, lowest and median need at least one whole calendar month in the period.",
        "Travleste, stilleste og median kræver mindst én hel kalendermåned i perioden.",
      ),
    );
  }
  reportNote("#report-enquiry-note", rateNotes);

  renderReportBars(
    "#report-enquiry-months",
    (r.months || []).map((m) => ({
      // A part-month is labelled as one: it is the shortest bar for a reason
      // that has nothing to do with how busy that month was.
      label: m.complete ? String(m.month) : `${m.month} (${localeText("partial", "delvis")})`,
      value: Number(m.count || 0),
      won: Number(m.won || 0),
      lost: Number(m.lost || 0),
      display: barTekst(Number(m.count || 0), Number(m.won || 0), Number(m.lost || 0)),
    })),
  );

  renderEnquiryWeeks(d.enquiry_weeks || {});
}

/*
 * Week by week, newest first, all the way back to the first enquiry.
 *
 * Not tied to the report's period: the months above answer how the period
 * went, this answers how the weeks have been going. The rows carry their own
 * explanation - a week number and the days it covers - so there is no prose
 * under the heading.
 *
 * Every helper it uses is its own. The first version of this borrowed
 * decimals() from renderReportInsights, where it is a local const, so the
 * whole block threw a ReferenceError and rendered as an empty box under a
 * heading - harder to notice than an error would have been.
 */
/** Weeks visible before the list is opened. */
const ENQUIRY_WEEKS_SHOWN = 4;
let enquiryWeeksExpanded = false;

function renderEnquiryWeeks(w) {
  /*
   * Four weeks is what the question "how is it going" needs; the rest is
   * history, and history that pushes the card off the screen every time the
   * report is opened. The whole block is the control, so the list can be
   * opened without aiming at anything.
   */
  const all = w.weeks || [];
  const shown = enquiryWeeksExpanded ? all : all.slice(0, ENQUIRY_WEEKS_SHOWN);

  const toggle = $("#report-weeks-toggle");
  if (toggle) {
    toggle.hidden = all.length <= ENQUIRY_WEEKS_SHOWN;
    toggle.setAttribute("aria-expanded", enquiryWeeksExpanded ? "true" : "false");
    toggle.textContent = enquiryWeeksExpanded
      ? localeText("Show fewer", "Vis færre")
      : localeText(`Show all ${all.length} weeks`, `Vis alle ${all.length} uger`);
  }

  renderReportBars(
    "#report-weeks",
    shown.map((x) => {
      const count = Number(x.count || 0);
      /*
       * The week number, and nothing beside it. The rows are in order and
       * newest first, so the dates only made each line wrap onto two.
       */
      // The ISO form pads to two digits; the first week of the year is week 1,
      // not week 01, in every language anybody writes it in.
      const padded = String(x.week || "").split("-W")[1];
      const isoWeek = padded ? String(Number(padded)) : x.week;
      const label = localeText(`Week ${isoWeek}`, `Uge ${isoWeek}`);
      /*
       * Af ugens henvendelser: dem, der siden er afgjort. De nyeste uger er
       * næsten helt blå - sagerne er ikke afgjort endnu - og det er en
       * egenskab ved målingen, ikke ved ugen.
       */
      const vundet = Number(x.won || 0);
      const tabt = Number(x.lost || 0);
      return {
        label: x.current ? `${label} (${localeText("in progress", "i gang")})` : label,
        value: count,
        won: vundet,
        lost: tabt,
        display: barTekst(count, vundet, tabt),
      };
    }),
  );
}

$("#report-weeks-section")?.addEventListener("click", (event) => {
  // A bar is not a button: clicking one should open the list like anywhere
  // else in the block, so nothing is excluded except selecting text.
  if (window.getSelection()?.toString()) return;
  event.preventDefault();
  enquiryWeeksExpanded = !enquiryWeeksExpanded;
  renderEnquiryWeeks(reportData?.enquiry_weeks || {});
});

/**
 * "18 · 5 vundet · 3 tabt" - tallet, og hvad der kom ud af det.
 *
 * Nuller skrives ikke. En række med "· 0 tabt" siger det samme som den søjle,
 * der ikke har noget rødt i sig, og den gør hver linje længere for det.
 */
function barTekst(total, won, lost) {
  const dele = [String(total)];
  if (won > 0) dele.push(`${won} ${localeText("won", "vundet")}`);
  if (lost > 0) dele.push(`${lost} ${localeText("lost", "tabt")}`);
  return dele.join(" · ");
}

function renderReportBars(selector, items) {
  const max = Math.max(1, ...items.map((x) => x.value));
  const pct = (n) => (n * 100) / max;
  $(selector).innerHTML = items.length
    ? items
        .map((x) => {
          /*
           * Søjlen deles kun, når den, der kalder, har sendt de afgjorte tal.
           * Månedernes kroner og betalingsbetingelserne har ingen afgørelse i
           * sig, og de skal se ud præcis som før: uden won og lost bliver det
           * én søjle med den samme mindstebredde som hidtil.
           *
           * Rækkefølgen er vundet, tabt, åbent. De afgjorte står først, fordi
           * de begynder ved samme kant i hver række og derfor kan sammenlignes
           * på tværs; det åbne er en hale, hvis længde kun giver mening inden
           * for sin egen række.
           */
          const afgjort = x.won === undefined && x.lost === undefined;
          const vundet = afgjort ? 0 : Math.min(Math.max(0, Number(x.won) || 0), x.value);
          const tabt = afgjort ? 0 : Math.min(Math.max(0, Number(x.lost) || 0), x.value - vundet);
          const rest = x.value - vundet - tabt;
          const dele = [];
          if (vundet > 0) dele.push(`<b class="bar-won" style="width:${pct(vundet)}%"></b>`);
          if (tabt > 0) dele.push(`<b class="bar-lost" style="width:${pct(tabt)}%"></b>`);
          /*
           * Mindstebredden gælder kun en søjle, der står alene. Lagt på den ene
           * del af en delt søjle ville delene tilsammen blive bredere end
           * tallet, og så lyver længden om forholdet mellem dem.
           */
          if (rest > 0 || !dele.length) {
            dele.push(`<b style="width:${dele.length ? pct(rest) : Math.max(2, pct(rest))}%"></b>`);
          }
          return `<div class="report-bar"><span>${escapeHtml(x.label)}</span><i>${dele.join("")}</i><strong>${escapeHtml(x.display)}</strong></div>`;
        })
        .join("")
    : `<p class="empty small">${escapeHtml(localeText("No data in this period.", "Ingen data i den valgte periode."))}</p>`;
}
/**
 * Raekkerne som fil.
 *
 * Skrevet ud af exportReport(), da den fik to saet raekker at vaelge imellem.
 * Semikolon, BOM og citationstegn er Excels krav paa dansk, og de hoerer ét
 * sted hjemme - ikke i to kopier, der kan komme til at skrive hver sit.
 *
 * Kroppen er flyttet uaendret. Escape-sekvenserne blev ikke skrevet om.
 */
function downloadReportCsv(rows, period) {
  const csv =
    "\ufeff" +
    rows
      .map((r) =>
        r.map((v) => `"${String(v ?? "").replaceAll('"', '""')}"`).join(";"),
      )
      .join("\r\n");
  const a = document.createElement("a");
  a.href = URL.createObjectURL(
    new Blob([csv], { type: "text/csv;charset=utf-8" }),
  );
  a.download = `nimble-ltc-report-${period.from}-${period.to}.csv`;
  a.click();
  URL.revokeObjectURL(a.href);
}

function exportReport() {
  if (!reportData) return;
  const kpis = reportData.kpis || {};
  const w = reportData.won_lead_value || {};
  const r = reportData.enquiry_rate || {};
  /*
   * Ét sted, hvor øre bliver til kroner.
   *
   * Det stod før skrevet i hånden ved hver enkelt række, og fire rækker havde
   * glemt det - betalingsmetoderne og de to gebyrrækker stod i øre midt i en
   * fil, hvor alt andet stod i kroner. Hele API'et svarer i minor units; det
   * er derfor ikke et spørgsmål om hvilke felter, men om at omregningen kun
   * må skrives ét sted. tools/check/report-csv-kroner.js fejler, hvis en
   * _minor-værdi når CSV'en udenom den her.
   */
  const kr = (minor) => (Number(minor || 0) / 100).toFixed(2);

  /*
   * Den afgraensede fil.
   *
   * Ikke den brede med nuller i de udeladte afsnit - et nul er en paastand.
   * Staar der "Gebyrandel 0 %" i en konsulents fil, ligner det en maaling af
   * noget. De afsnit hoerer ikke til her, saa de staar der ikke.
   */
  if (reportData.scope === "granted") {
    downloadReportCsv(
      [
        [localeText("Report", "Rapport"), localeText("Status/period", "Status/periode"), localeText("Count", "Antal"), localeText("Amount", "Beløb")],
        [localeText("Period", "Periode"), `${reportData.period.from} - ${reportData.period.to}`, "", ""],
        [localeText("Scope", "Omfang"), localeText("Only records assigned to you", "Kun sager, du er tildelt"), "", ""],
        ...reportMoneyFigures(kpis).map(([label, minor]) => [
          localeText("Summary", "Opsummering"),
          label,
          "",
          kr(minor),
        ]),
        [localeText("Enquiries", "Henvendelser"), localeText("All", "Alle"), kpis.leads || 0, ""],
        [localeText("Enquiries", "Henvendelser"), localeText("Won", "Vundet"), kpis.won || 0, ""],
        [localeText("Enquiries", "Henvendelser"), localeText("Lost", "Tabt"), kpis.lost || 0, ""],
        [localeText("Enquiries", "Henvendelser"), localeText("Open", "Åbne"), kpis.open || 0, ""],
        [localeText("Time", "Tid"), localeText("Logged time in minutes", "Registreret tid i minutter"), Number(kpis.logged_minutes || 0), ""],
        ...Object.entries(reportData.quotes || {}).map(([s, v]) => [
          "Quote",
          labelForQuoteStatus(s),
          v.count,
          kr(v.subtotal_minor ?? v.total_minor),
        ]),
        ...Object.entries(reportData.invoices || {}).map(([s, v]) => [
          "Invoice",
          labelForInvoiceStatus(s),
          v.count,
          kr(v.subtotal_minor ?? v.total_minor),
        ]),
        ...(Array.isArray(reportData.jobs) ? reportData.jobs : []).map((job) => [
          localeText("Job", "Opgave"),
          `${job.job_number || job.public_id || ""} (${jobStatus[job.status] || job.status || ""}, ${Number(job.actual_minutes || 0)} min.)`,
          "",
          kr(job.value_ex_vat_minor),
        ]),
      ],
      reportData.period,
    );
    return;
  }

  const rateBasis =
    (r.basis || "period") === "active"
      ? localeText(`active period ${r.basis_from || "-"} - ${r.basis_to || "-"}, ${r.days ?? 0} days`, `aktiv periode ${r.basis_from || "-"} - ${r.basis_to || "-"}, ${r.days ?? 0} dage`)
      : localeText(`the whole report period, ${r.days ?? 0} days`, `hele rapportperioden, ${r.days ?? 0} dage`);
  const fakturaer = reportInvoicedInPeriod(reportData);
  const rows = [
    [localeText("Report", "Rapport"), localeText("Status/period", "Status/periode"), localeText("Count", "Antal"), localeText("Amount", "Beløb")],
    [localeText("Period", "Periode"), `${reportData.period.from} - ${reportData.period.to}`, "", ""],
    /*
     * Beloebene fra skaermens egne kort, foerst i filen, fra reportMoneyFigures
     * saa de to ikke kan komme i utakt. De stod slet ikke i filen foer, og
     * "Faktureret i alt" nedenfor er et andet maal - det er henfoert til
     * vundne henvendelser i perioden og er ikke husets samlede fakturering.
     */
    ...reportMoneyFigures(kpis).map(([label, minor]) => [
      localeText("Summary", "Opsummering"),
      label,
      "",
      kr(minor),
    ]),
    [localeText("Enquiries", "Henvendelser"), localeText("All", "Alle"), kpis.leads || 0, ""],
    // Gennemsnittene siger hvilken periode de er delt med. Den ene er
    // rapportperioden, den anden løber fra den første henvendelse - uden den
    // oplysning er de to tal umulige at skelne.
    [localeText("Enquiries", "Henvendelser"), localeText(`Average per month (${rateBasis})`, `Gns. pr. måned (${rateBasis})`), r.reliable ? r.per_month ?? 0 : "", ""],
    [localeText("Enquiries", "Henvendelser"), localeText(`Average per week (${rateBasis})`, `Gns. pr. uge (${rateBasis})`), r.reliable ? r.per_week ?? 0 : "", ""],
    [localeText("Enquiries", "Henvendelser"), localeText(`Average per month (the whole report period, ${r.period_days ?? 0} days)`, `Gns. pr. måned (hele rapportperioden, ${r.period_days ?? 0} dage)`), r.period_reliable ? r.period_per_month ?? 0 : "", ""],
    [localeText("Enquiries", "Henvendelser"), localeText(`Average per week (the whole report period, ${r.period_days ?? 0} days)`, `Gns. pr. uge (hele rapportperioden, ${r.period_days ?? 0} dage)`), r.period_reliable ? r.period_per_week ?? 0 : "", ""],
    [localeText("Enquiries per week", "Henvendelser pr. uge"), localeText(`Week window: ${reportData.enquiry_weeks?.from || "-"} - ${reportData.enquiry_weeks?.to || "-"}`, `Ugevindue: ${reportData.enquiry_weeks?.from || "-"} - ${reportData.enquiry_weeks?.to || "-"}`), "", ""],
    ...(reportData.enquiry_weeks?.weeks || []).map((wk) => [
      localeText("Enquiries per week", "Henvendelser pr. uge"),
      localeText(`Week ${Number(String(wk.week || "").split("-W")[1]) || wk.week} (${wk.start} - ${wk.end})${wk.current ? " in progress, not counted in the average" : ""}`, `Uge ${Number(String(wk.week || "").split("-W")[1]) || wk.week} (${wk.start} - ${wk.end})${wk.current ? " i gang, ikke talt med i gennemsnit" : ""}`),
      Number(wk.count || 0),
      "",
    ]),
    [localeText("Won enquiry", "Vundet henvendelse"), localeText("Won in the period (by won date)", "Vundet i perioden (efter vinde-dato)"), w.won_count ?? 0, ""],
    // De tre grupper udelukker hinanden og summer til vundet i perioden. Intet
    // andet i dette afsnit er en gruppe.
    [localeText("Won enquiry", "Vundet henvendelse"), localeText("Group 1: invoiced", "Gruppe 1: faktureret"), w.group_invoiced_count ?? 0, ""],
    [localeText("Won enquiry", "Vundet henvendelse"), localeText("Group 2: not invoiced, but priced (quote or budget)", "Gruppe 2: ikke faktureret, men prissat (tilbud eller budget)"), w.group_priced_not_invoiced_count ?? 0, ""],
    [localeText("Won enquiry", "Vundet henvendelse"), localeText("Group 3: no invoice, quote or budget", "Gruppe 3: hverken faktura, tilbud eller budget"), w.group_unpriced_count ?? 0, ""],
    [localeText("Won enquiry", "Vundet henvendelse"), localeText("Groups in total (must equal won in the period)", "Grupper i alt (skal svare til vundet i perioden)"), (w.group_invoiced_count ?? 0) + (w.group_priced_not_invoiced_count ?? 0) + (w.group_unpriced_count ?? 0), ""],
    /* Samme to tal som paa skaermen, fra den samme funktion. */
    [localeText("Won enquiry", "Vundet henvendelse"), localeText("Invoiced in total (excl. VAT)", "Faktureret i alt (ekskl. moms)"), fakturaer.count, kr(fakturaer.minor)],
    [localeText("Won enquiry", "Vundet henvendelse"), localeText("Average per issued invoice (excl. VAT)", "Gns. pr. udstedt faktura (ekskl. moms)"), fakturaer.count, kr(fakturaer.count ? Math.round(fakturaer.minor / fakturaer.count) : 0)],
    [localeText("Won enquiry", "Vundet henvendelse"), localeText("Median per invoiced won enquiry (excl. VAT)", "Median pr. faktureret vundet henvendelse (ekskl. moms)"), "", kr(w.median_ex_vat_minor)],
    [localeText("Won enquiry", "Vundet henvendelse"), localeText("Lowest invoiced won enquiry (excl. VAT)", "Laveste faktureret vundet henvendelse (ekskl. moms)"), "", kr(w.lowest_ex_vat_minor)],
    [localeText("Won enquiry", "Vundet henvendelse"), localeText("Highest invoiced won enquiry (excl. VAT)", "Højeste faktureret vundet henvendelse (ekskl. moms)"), "", kr(w.highest_ex_vat_minor)],
    // Kendt værdi: faktureret eller aftalt, det største af de to. Der gættes
    // ikke for sager uden nogen af delene - de tælles.
    [localeText("Won enquiry", "Vundet henvendelse"), localeText("Won with a known value", "Vundne med kendt værdi"), w.known_value_count ?? 0, ""],
    [localeText("Won enquiry", "Vundet henvendelse"), localeText("Won without a known value", "Vundne uden kendt værdi"), w.unknown_value_count ?? 0, ""],
    [localeText("Won enquiry", "Vundet henvendelse"), localeText("Total known value (excl. VAT)", "Samlet kendt værdi (ekskl. moms)"), "", kr(w.known_value_total_ex_vat_minor)],
    [localeText("Won enquiry", "Vundet henvendelse"), localeText("Average value per won enquiry with a known value (excl. VAT)", "Gns. værdi pr. vundet henvendelse med kendt værdi (ekskl. moms)"), w.known_value_count ?? 0, kr(w.known_value_average_ex_vat_minor)],
    [localeText("Won enquiry", "Vundet henvendelse"), localeText("Median among won with a known value (excl. VAT)", "Median blandt vundne med kendt værdi (ekskl. moms)"), "", kr(w.known_value_median_ex_vat_minor)],
    // Beløb, ikke gruppe: en faktureret sag kan også have noget til gode.
    [localeText("Won enquiry", "Vundet henvendelse"), localeText("Agreed on enquiries with no invoice at all (excl. VAT)", "Aftalt på henvendelser helt uden faktura (ekskl. moms)"), "", kr(w.backlog_ex_vat_minor)],
    [localeText("Won enquiry", "Vundet henvendelse"), localeText("Enquiries affected", "Heraf berørte henvendelser"), w.backlog_lead_count ?? 0, ""],
    [localeText("Won enquiry", "Vundet henvendelse"), localeText("Attributed via the customer (subset, not a group)", "Henført via kunde (delmængde, ikke en gruppe)"), w.via_contact_count ?? 0, ""],
    [localeText("Won enquiry", "Vundet henvendelse"), localeText("Invoices issued in the period with no won enquiry", "Fakturaer udstedt i perioden uden vundet henvendelse"), reportData.won_lead_value?.unattributed_count ?? 0, ""],
    [localeText("Enquiries", "Henvendelser"), localeText("Won", "Vundet"), kpis.won || 0, ""],
    [localeText("Enquiries", "Henvendelser"), localeText("Lost", "Tabt"), kpis.lost || 0, ""],
    [localeText("Enquiries", "Henvendelser"), localeText("Open", "Åbne"), kpis.open || 0, ""],
    [localeText("Enquiries", "Henvendelser"), localeText("Won among decided enquiries (%)", "Vundet blandt afgjorte henvendelser (%)"), kpis.win_rate ?? kpis.lead_conversion ?? 0, ""],
    [localeText("Enquiries", "Henvendelser"), localeText("Won among all enquiries (%)", "Vundet blandt alle henvendelser (%)"), kpis.lead_to_customer || 0, ""],
    [localeText("Payment time", "Betalingstid"), localeText("Average days from finalised to paid", "Gns. dage fra færdiggjort til betalt"), kpis.average_payment_days || 0, ""],
    [localeText("Payment terms", "Betalingsbetingelser"), localeText("Most used payment term", "Mest anvendte betalingsfrist"), reportData.payment_terms?.most_used ? reportTermsLabel(reportData.payment_terms.most_used) : "", ""],
    [localeText("Payment terms", "Betalingsbetingelser"), localeText("Average payment term in days", "Gennemsnitlig betalingsfrist i dage"), reportData.payment_terms?.average_days || 0, ""],
    ...(reportData.payment_terms?.items || []).map((t) => [localeText("Payment terms", "Betalingsbetingelser"), reportTermsLabel(t), t.count || 0, ""]),
    ...(reportData.payments?.methods || []).map((p) => [localeText("Payment", "Betaling"), `${reportPaymentMethodLabel(p.method)} / ${reportProviderLabel(p.provider,p.source)}`, p.count || 0, kr(p.paid_ex_vat_minor)]),
    [localeText("Payment fees", "Betalingsgebyrer"), localeText("Recorded fee", "Registreret gebyr"), reportData.payments?.summary?.fee_known_count || 0, kr(reportData.payments?.summary?.fee_minor)],
    [localeText("Payment fees", "Betalingsgebyrer"), localeText("Share of payments with fee data (%)", "Andel betalinger med gebyrdata (%)"), reportData.payments?.summary?.fee_coverage_pct || 0, ""],
    ...Object.entries(reportData.quotes || {}).map(([s, v]) => [
      "Quote",
      labelForQuoteStatus(s),
      v.count,
      kr(v.subtotal_minor ?? v.total_minor),
    ]),
    ...Object.entries(reportData.invoices || {}).map(([s, v]) => [
      "Invoice",
      labelForInvoiceStatus(s),
      v.count,
      kr(v.subtotal_minor ?? v.total_minor),
    ]),
  ];
  downloadReportCsv(rows, reportData.period);
}
async function openCompletedItem(type, id) {
  if (type === "job") {
    const cached = jobs.find((item) => item.public_id === id);
    await openJob(cached || { public_id: id });
    return;
  }
  if (type === "lead") {
    await openLead(id);
    return;
  }
  if (type === "quote") {
    await openQuote(id);
    return;
  }
  if (type === "invoice") await openInvoice(id);
}

// Global search: searches across enquiries, quotes, customers, jobs,
// invoices and completed jobs already held in memory, grouped into one
// section per record type, and opens the picked record in its own dialog.
const GLOBAL_SEARCH_SECTIONS = [
  { type: "leads", labelEn: "Enquiries", labelDa: "Henvendelser", icon: "i-leads" },
  { type: "quotes", labelEn: "Quotes", labelDa: "Tilbud", icon: "i-quotes" },
  { type: "customers", labelEn: "Customers", labelDa: "Kunder", icon: "i-customers" },
  { type: "jobs", labelEn: "Jobs", labelDa: "Opgaver", icon: "i-jobs" },
  { type: "invoices", labelEn: "Invoices", labelDa: "Fakturaer", icon: "i-invoices" },
  { type: "completed", labelEn: "Completed", labelDa: "Afsluttede", icon: "i-done" },
];
const GLOBAL_SEARCH_RESULT_LIMIT = 8;
let globalSearchDataLoaded = false;

/*
 * Et telefonnummer laeses op med mellemrum og skrives ned uden - eller
 * omvendt. Sammenlignede vi tegn for tegn, fandt "11 22 33 44" ikke
 * "11223344", og de tre kunder, der selv har mellemrum eller landekode i
 * nummeret, kunne slet ikke findes paa deres bare cifre.
 *
 * Landekoden hoerer med til det samme nummer: +45 11 22 33 44 og 11223344
 * er én kunde, saa de to foerste cifre skraelles af et dansk ti-cifret
 * nummer. Resten af verden har numre af andre laengder og roeres ikke.
 */
function kunCifre(vaerdi) {
  const cifre = String(vaerdi || "").replace(/[^0-9]/g, "");
  return cifre.length === 10 && cifre.startsWith("45") ? cifre.slice(2) : cifre;
}

/*
 * Mindst fire cifre, foer vi overhovedet proever. Ellers ville en soegning
 * paa "22" traekke hver eneste kunde med et toetal i nummeret med op, og
 * listen ville sige mere om tilfaeldigheder end om noget, man ledte efter.
 */
function telefonTraef(needleCifre, ...numre) {
  if (!needleCifre) return false;
  return numre.some((nummer) => {
    const cifre = kunCifre(nummer);
    return cifre !== "" && cifre.includes(needleCifre);
  });
}

/*
 * Mindst fire cifre, foer der soeges paa tal. Ellers ville "22" traekke hver
 * eneste kunde med et toetal i nummeret med op, og listen ville sige mere om
 * tilfaeldigheder end om noget, man ledte efter.
 */
function cifernaal(soegetekst) {
  const cifre = kunCifre(soegetekst);
  return cifre.length >= 4 ? cifre : "";
}

/*
 * Det samme ord, skrevet som folk skriver det.
 *
 * "Soeren", "Søren" og "Soren" er den samme mand, og "Rene" er "René". Begge
 * former laves af baade det, der staar i kartoteket, og det der tastes, og et
 * traef i én af dem er et traef. Det koster fire sammenligninger pr. ord og
 * sparer den, der soeger, for at huske hvordan navnet blev stavet den dag.
 */
function soegFormer(vaerdi) {
  const grund = String(vaerdi ?? "").toLowerCase();
  /* aa/oe/ae foerst. NFD skraeller ellers ringen af aa og goer den til et
     bart a, laenge foer vi naar at spoerge, om den skulle have vaeret aa -
     og saa fandt "oestergaard" ikke "Østergård". */
  return [
    grund.replace(/æ/g, "ae").replace(/ø/g, "oe").replace(/å/g, "aa"),
    grund.replace(/æ/g, "a").replace(/ø/g, "o").replace(/å/g, "a"),
  ].map((tekst) =>
    tekst
      .normalize("NFD")
      .replace(/[\u0300-\u036f]/g, "")
      .replace(/\s+/g, " ")
      .trim(),
  );
}

/*
 * Soegereglen, som hvert eneste soegefelt bruger.
 *
 * Felterne havde hver sin regel foer, skrevet paa hvert sit tidspunkt, og de
 * kunne noget forskelligt: ét fandt et telefonnummer, et andet gjorde ikke,
 * og et tredje kraevede at ordene stod i samme raekkefoelge som i rubrikken.
 * Det er ikke til at gennemskue udefra - man kan ikke se paa et soegefelt,
 * hvad det kan - saa reglen staar ét sted og gaelder dem alle.
 *
 * Tre ting:
 *  - Ordene maa staa i vilkaarlig raekkefoelge. "milling frank" finder det
 *    samme som "frank milling", og hvert ord skal passe et sted.
 *  - Hele teksten proeves foerst som ét telefonnummer, saa "25 11 65 04"
 *    ikke bliver til fire ord, der hver for sig er for korte til at taelle.
 *  - Et ord med fire cifre eller mere proeves ogsaa mod numrene, saa man kan
 *    skrive navn og nummer i samme soegning.
 */
function soegTraef(soegetekst, felter, numre = []) {
  const raa = String(soegetekst ?? "").trim();
  if (raa === "") return true;
  /*
   * Hele teksten som ét nummer, saa "11 22 33 44" ikke bliver til fire ord,
   * der hver for sig er for korte til at taelle. Kun naar der ikke staar
   * bogstaver i: ellers blev "jensen 3344" fundet paa nummeret alene, og
   * navnet, man skrev for at indsnaevre, betoed ingenting.
   */
  if (/^[0-9+\-() .]+$/.test(raa) && telefonTraef(cifernaal(raa), ...numre)) return true;
  const hoestak = soegFormer(felter.filter(Boolean).join(" "));
  return raa
    .split(/\s+/)
    .filter(Boolean)
    .every(
      (ord) =>
        soegFormer(ord).some((form) => form !== "" && hoestak.some((h) => h.includes(form))) ||
        telefonTraef(cifernaal(ord), ...numre),
    );
}

/*
 * Kundens kontaktoplysninger til en liste, der kun kender kunden ved id
 * eller navn.
 *
 * En opgave, et tilbud og en afsluttet sag baerer kundens navn, ikke
 * nummeret. Uden opslaget her kunne man finde kunden paa telefonnummeret paa
 * Kunder og ikke paa Opgaver, og et soegefelt, der kan noget andet end
 * naboen, er der ingen der kan regne ud.
 */
function kundeKontakt(kundeId, kundeNavn) {
  const kunde =
    (kundeId && customers.find((k) => k.public_id === kundeId)) ||
    (kundeNavn && customers.find((k) => String(k.name || "") === String(kundeNavn))) ||
    null;
  if (!kunde) return { tekst: [], numre: [] };
  return {
    tekst: [kunde.name, kunde.company_name, kunde.email, kunde.work_address],
    numre: [kunde.phone, kunde.Phone],
  };
}

/*
 * Kartoteket hentes, hvis det ikke er hentet.
 *
 * Man kan gaa direkte til Opgaver uden at have aabnet Kunder, og saa er
 * kundelisten tom og opslaget ovenfor finder ingenting. Det hentes én gang,
 * og listen tegnes igen, naar det er inde. Proeves kun én gang, saa en konto
 * uden kunder ikke henter forgaeves ved hvert tastetryk.
 */
let kundeopslagProevet = false;
function sikrKundeopslag(gentegn) {
  if (kundeopslagProevet || customers.length) return;
  kundeopslagProevet = true;
  loadCustomers()
    .then(() => gentegn())
    .catch(() => {});
}

function collectGlobalSearchResults(query) {
  const needle = String(query || "").trim();
  const byType = { leads: [], quotes: [], customers: [], jobs: [], invoices: [], completed: [] };
  if (!needle) return byType;

  leads.forEach((lead) => {
    if (
      !soegTraef(
        needle,
        [lead.subject, lead.contact?.name, lead.contact?.email, lead.contact?.phone, lead.contact?.work_address, labelForStatus(lead.status)],
        [lead.contact?.phone, lead.contact?.Phone],
      )
    )
      return;
    byType.leads.push({
      id: lead.public_id,
      title: lead.subject || localeText("Untitled enquiry", "Unavngivet henvendelse"),
      subtitle: [lead.contact?.name, labelForStatus(lead.status)].filter(Boolean).join(" · "),
    });
  });

  quotes.forEach((quote) => {
    const kunde = kundeKontakt(quote.customer_id, quote.customer?.name);
    if (!soegTraef(needle, [quote.quote_number, quote.title, quote.customer?.name, ...kunde.tekst], kunde.numre)) return;
    byType.quotes.push({
      id: quote.public_id,
      title: quote.quote_number || quote.title || localeText("Untitled quote", "Unavngivet tilbud"),
      subtitle: [quote.customer?.name, labelForQuoteStatus(quote.status)].filter(Boolean).join(" · "),
    });
  });

  customers.forEach((customer) => {
    if (
      !soegTraef(
        needle,
        [customer.name, customer.company_name, customer.contact_person, customer.cvr, customer.email, customer.phone, customer.work_address, customer.billing_address],
        [customer.phone, customer.Phone],
      )
    )
      return;
    byType.customers.push({
      id: customer.public_id,
      title: customer.name || localeText("Unnamed customer", "Unavngiven kunde"),
      subtitle: customer.email || customer.phone || "",
    });
  });

  jobs.forEach((job) => {
    const kunde = kundeKontakt(job.customer_id, job.customer_name);
    if (!soegTraef(needle, [job.job_number, job.title, job.customer_name, job.address, ...kunde.tekst], kunde.numre)) return;
    byType.jobs.push({
      id: job.public_id,
      title: job.title || job.job_number || localeText("Untitled job", "Unavngiven opgave"),
      subtitle: [job.customer_name, jobStatus[job.status] || job.status].filter(Boolean).join(" · "),
    });
  });

  invoices.forEach((invoice) => {
    const kunde = kundeKontakt(invoice.customer_id, invoice.customer?.name);
    if (!soegTraef(needle, [invoice.invoice_number, invoice.customer?.name, ...kunde.tekst], kunde.numre)) return;
    byType.invoices.push({
      id: invoice.public_id,
      title: invoice.invoice_number || localeText("Draft invoice", "Fakturakladde"),
      subtitle: [invoice.customer?.name, invoiceDisplayStatusLabel(invoice)].filter(Boolean).join(" · "),
    });
  });

  completedItems.forEach((item) => {
    const kunde = kundeKontakt(item.customer_id, item.customer_name);
    if (!soegTraef(needle, [item.number, item.title, item.customer_name, ...kunde.tekst], kunde.numre)) return;
    byType.completed.push({
      id: item.public_id,
      title: item.title || item.number || localeText("Completed job", "Afsluttet opgave"),
      subtitle: [item.customer_name, formatDateTime(item.completed_at)].filter(Boolean).join(" · "),
    });
  });

  return byType;
}

function renderGlobalSearchResults(query) {
  const container = $("#global-search-results");
  const empty = $("#global-search-empty");
  if (!container || !empty) return;
  const needle = String(query || "").trim();
  if (!needle) {
    container.innerHTML = "";
    empty.hidden = true;
    return;
  }
  const results = collectGlobalSearchResults(needle);
  const totalCount = Object.values(results).reduce((sum, items) => sum + items.length, 0);
  empty.hidden = totalCount !== 0;
  container.innerHTML = GLOBAL_SEARCH_SECTIONS.map((section) => {
    const items = results[section.type];
    if (!items.length) return "";
    const rows = items
      .slice(0, GLOBAL_SEARCH_RESULT_LIMIT)
      .map(
        (item) => `<button type="button" class="global-search-result" data-search-type="${section.type}" data-search-id="${escapeHtml(item.id)}">
          <svg class="global-search-result-icon" aria-hidden="true"><use href="#${section.icon}"></use></svg>
          <span class="global-search-result-text"><strong>${escapeHtml(item.title)}</strong>${item.subtitle ? `<small>${escapeHtml(item.subtitle)}</small>` : ""}</span>
        </button>`,
      )
      .join("");
    const moreCount = items.length - Math.min(items.length, GLOBAL_SEARCH_RESULT_LIMIT);
    return `<section class="global-search-section">
      <h3>${escapeHtml(localeText(section.labelEn, section.labelDa))}<span class="muted small">${items.length}</span></h3>
      <div class="global-search-result-list">${rows}</div>
      ${moreCount > 0 ? `<p class="muted small">${escapeHtml(localeText(`+${moreCount} more`, `+${moreCount} mere`))}</p>` : ""}
    </section>`;
  }).join("");
}

async function openGlobalSearchResult(type, id) {
  $("#global-search-dialog").close();
  if (type === "leads") return openLead(id);
  if (type === "quotes") return openQuote(id);
  if (type === "customers") return openCustomer(id);
  if (type === "jobs") {
    const cached = jobs.find((item) => item.public_id === id);
    return openJob(cached || { public_id: id });
  }
  if (type === "invoices") return openInvoice(id);
  if (type === "completed") return openCompletedItem("job", id);
}

async function ensureGlobalSearchData() {
  if (globalSearchDataLoaded) return;
  const loading = $("#global-search-loading");
  if (loading) loading.hidden = false;
  try {
    await Promise.all([
      ensureViewLoaded("leads", loadLeads),
      ensureViewLoaded("quotes", loadQuotes),
      ensureViewLoaded("customers", loadCustomers),
      ensureViewLoaded("jobs", loadJobs),
      ensureViewLoaded("invoices", loadInvoices),
      ensureViewLoaded("completed", loadCompleted),
    ]);
    globalSearchDataLoaded = true;
  } catch (error) {
    showToast(error?.message || localeText("Search data could not be loaded.", "Søgedata kunne ikke indlæses."), "error");
  } finally {
    if (loading) loading.hidden = true;
  }
}

async function openGlobalSearch() {
  const dialog = $("#global-search-dialog");
  const input = $("#global-search-input");
  if (!dialog || !input) return;
  input.value = "";
  renderGlobalSearchResults("");
  if (!dialog.open) dialog.showModal();
  input.focus();
  await ensureGlobalSearchData();
  renderGlobalSearchResults(input.value);
}

const jobStatus = {
  planned: "Planned",
  in_progress: "In progress",
  waiting: "Waiting",
  completed: "Completed",
  cancelled: "Cancelled",
};
const jobPriority = {
  low: "Low",
  normal: "Normal",
  high: "High",
  urgent: "Urgent",
};
/*
 * En lukket opgave er ikke arbejde, der ligger foran dig.
 *
 * Samme skel som henvendelsernes "Aktive": det er statussen, der afgoer om
 * sagen er ude af verden, ikke om nogen har arkiveret den.
 */
const LUKKEDE_OPGAVESTATUSSER = ["completed", "cancelled"];

function filteredJobs() {
  const q = ($("#job-search")?.value || "").trim(),
    status = $("#job-status-filter")?.value || "active",
    user = $("#job-user-filter")?.value || "all";
  /*
   * "All" means all.
   *
   * It used to exclude completed jobs, so the list contradicted its own filter
   * and the only way to see a finished job was the separate Completed view.
   * All is there for when you want the whole picture.
   *
   * Standarden er Aktive, ikke Planlagt. Med Planlagt forsvandt opgaven i det
   * sekund, man satte den i gang: JOB-00046 blev gemt som "I gang" og var
   * derefter vaek fra listen, selv om den var det stykke arbejde, der faktisk
   * var i gang. Filtret sagde det ikke, for man laeser ikke en rullemenu, man
   * ikke selv har roert. Aktive er de tre aabne statusser under ét, saa en
   * opgave foerst forlader listen, naar den er afsluttet eller annulleret.
   */
  if (q) sikrKundeopslag(renderJobs);
  return jobs.filter((j) => {
    if (
      status !== "all" &&
      (status === "active"
        ? LUKKEDE_OPGAVESTATUSSER.includes(String(j.status || ""))
        : j.status !== status)
    )
      return false;
    if (user !== "all" && !(j.responsible_user_ids || [j.assigned_user_id]).map(String).includes(user))
      return false;
    const kunde = kundeKontakt(j.customer_id, j.customer_name);
    return soegTraef(q, [j.job_number, j.customer_name, j.title, j.address, ...kunde.tekst], kunde.numre);
  });
}

/**
 * Opgavens total, ekskl. moms - det tal, raekken viser stort.
 *
 * Den stoerste af det aftalte, det fakturerede og opgavens eget beloeb. Samme
 * regel som kundekartotekets "det stoerste af budget og faktureret": er der
 * faktureret mere end aftalt, er det, der faktisk blev sendt regning paa, det
 * sande tal.
 *
 * Den staar for sig, fordi baade raekken og kortet under listen skal bruge
 * den. Regnede de hver sit sted, kunne kortet laegge andre tal sammen end dem,
 * der staar lige over det - og det var praecis den slags uenighed, hele
 * opgaveskaermen blev gennemgaaet for.
 */
function jobTotalExVat(j) {
  const faktureret = Number(j?.invoiced_subtotal_minor ?? j?.invoiced_ex_vat_minor ?? 0);
  /*
   * En lukket opgave er kun sin faktura vaerd.
   *
   * Afsluttes eller annulleres en opgave paa 16.000 med 4.000 faktureret -
   * kunden sprang fra, eller arbejdet blev mindre - saa kommer de 12.000
   * ikke, og det aftalte er ikke laengere et sandt tal for opgaven. Det reelt
   * fakturerede staar tilbage. Samme regel som kundekartotekets, hvor en
   * lukket opgave taeller nul i det uafregnede.
   */
  if (["completed", "cancelled"].includes(String(j?.status || ""))) {
    return faktureret;
  }

  return Math.max(Number(j?.budget_minor || 0), faktureret, Number(j?.economy_ex_vat_minor || 0));
}

/**
 * Hvad der mangler at blive faktureret paa en opgave, ekskl. moms.
 *
 * Totalen minus det, der allerede er sendt regning paa. JOB-00045 har 16.000
 * aftalt og 4.000 faktureret, saa der mangler 12.000 - to byggesyn mere.
 *
 * Den staar ved siden af jobTotalExVat(), fordi raekken og kortet svarer paa
 * hver sit spoergsmaal: raekken viser hvad opgaven er vaerd, kortet hvad der
 * endnu ikke er faktureret af den. Lagt sammen med "Faktureret" giver kortet
 * totalen igen, og det er meningen - ellers kunne de to kort ikke laegges
 * sammen uden at taelle de samme penge to gange.
 *
 * En lukket opgave har intet tilbage: jobTotalExVat() giver da det
 * fakturerede, og de to gaar ud med hinanden. Afsluttes en opgave paa 16.000
 * med 4.000 faktureret, fordi kunden sprang fra, kommer de 12.000 ikke.
 */
function jobRemainingExVat(j) {
  const faktureret = Number(j?.invoiced_subtotal_minor ?? j?.invoiced_ex_vat_minor ?? 0);

  return Math.max(0, jobTotalExVat(j) - faktureret);
}


function renderJobs() {
  const list = filteredJobs();
  filterTalFor(["#job-status-filter", "#job-user-filter"], filteredJobs);
  /*
   * To populationer i én raekke kort, og det skal staa der.
   *
   * De fire taellere ser alle opgaver i kontoen. De to beloeb foelger listen
   * paa skaermen, saa et filter eller en soegning flytter dem - det var den
   * rettelse, der skilte "faktureret" fra "forventet", og den staar ved magt.
   * Men saa langt som til at sige det paa kortene naaede den ikke, og to kort
   * ved siden af hinanden, der taeller forskelligt, er netop den slags, man
   * ikke kan regne efter.
   */
  const alleOpgaver = localeText(
    "Counted on every job, whatever is filtered",
    "Talt på alle opgaver, uanset filter og søgning",
  );
  const efterFilter = localeText(
    "Follows the list on screen: filter and search count",
    "Følger listen på skærmen: filter og søgning tæller med",
  );
  const faktureret = list.filter((j) => j.economy_source === "invoiced");

  /*
   * Alt der stadig mangler at blive faktureret - ogsaa paa en opgave, der er
   * delvist faktureret. Her stod economy_source !== "invoiced", og saa var én
   * faktura nok til at hele opgaven blev regnet som faerdig.
   */
  /*
   * Opgaverne under listen er dem, listen viser - annullerede taeller for nul.
   * Kortet laegger deres totaler sammen, altsaa praecis de tal, der staar
   * stort paa hver raekke.
   */
  const forventet = list.filter((j) => j.status !== "cancelled" && jobRemainingExVat(j) > 0);
  const jobKort = (label, matches) => {
    const rows = jobs.filter(matches).map((job) => jobStatRow(job, null));
    return {
      label,
      value: rows.length,
      detail: {
        eyebrow: localeText("Jobs", "Opgaver"),
        label,
        value: String(rows.length),
        note: alleOpgaver,
        rows,
        emptyText: localeText("No job matches.", "Ingen opgave passer."),
      },
    };
  };
  renderStatCards(
    "#job-stats",
    "jobs",
    [
      jobKort("Open", (j) => !["completed", "cancelled"].includes(j.status)),
      jobKort("In progress", (j) => j.status === "in_progress"),
      jobKort(
        "Overdue",
        (j) =>
          j.due_at &&
          new Date(j.due_at.replace(" ", "T")) < new Date() &&
          !["completed", "cancelled"].includes(j.status),
      ),
      jobKort("Completed", (j) => j.status === "completed"),
      {
        label: localeText("Invoiced (excl. VAT)", "Faktureret (ekskl. moms)"),
        value: formatMoney(faktureret.reduce((sum, j) => sum + Number(j.economy_ex_vat_minor || 0), 0)),
        detail: {
          eyebrow: localeText("Jobs", "Opgaver"),
          label: localeText("Invoiced (excl. VAT)", "Faktureret (ekskl. moms)"),
          value: formatMoney(faktureret.reduce((sum, j) => sum + Number(j.economy_ex_vat_minor || 0), 0)),
          note: efterFilter,
          rows: byAmount(faktureret.map((j) => jobStatRow(j, Number(j.economy_ex_vat_minor || 0)))),
          emptyText: localeText("Nothing is invoiced here.", "Der er ikke faktureret noget her."),
        },
      },
      {
        label: localeText("Expected (excl. VAT)", "Forventet (ekskl. moms)"),
        value: formatMoney(forventet.reduce((sum, j) => sum + jobRemainingExVat(j), 0)),
        detail: {
          eyebrow: localeText("Jobs", "Opgaver"),
          label: localeText("Expected (excl. VAT)", "Forventet (ekskl. moms)"),
          value: formatMoney(forventet.reduce((sum, j) => sum + jobRemainingExVat(j), 0)),
          note:
            efterFilter +
            localeText(
              ". A cancelled job counts for nothing. The figure is what is left to invoice, so it adds up with Invoiced",
              ". En annulleret opgave tæller for nul. Tallet er det, der mangler at blive faktureret, så det kan lægges sammen med Faktureret",
            ),
          rows: byAmount(forventet.map((j) => jobStatRow(j, jobRemainingExVat(j)))),
          emptyText: localeText("Nothing is expected here.", "Der forventes ikke noget her."),
        },
      },
    ],
    { cardClass: "card stat", labelClass: "" },
  );
  $("#job-rows").innerHTML = list
    .map(
      (j) =>
        `<tr class="job-row${attentionClass("jobs", j.public_id)}${attentionClass("timelogged", j.public_id)}" data-job="${j.public_id}"><td><strong>${escapeHtml(j.job_number || "Draft")}</strong><small>${escapeHtml(j.title || "")}</small></td><td>${escapeHtml(j.customer_name || "—")}</td><td><span class="badge status-${escapeHtml(j.status)}">${jobStatus[j.status] || j.status}</span></td><td><span class="job-priority priority-${j.priority}">${jobPriority[j.priority] || j.priority}</span></td><td>${escapeHtml((j.responsible_user_names || []).join(", ") || j.assigned_user_name || "—")}</td><td>${j.due_at ? escapeHtml(formatDateTime(j.due_at)) : "—"}</td><td class="num">${jobEconomyCell(j)}</td><td title="Logged time / estimated time">${Number(j.actual_minutes || 0)} / ${Number(j.estimated_minutes || 0)} min.</td></tr>`,
    )
    .join("");
  $("#job-empty").hidden = list.length > 0;
}
async function openJob(job = null, presetCustomerId = "") {
  const dialogSequence = ++jobDialogSequence;
  const requestedJobId = String(job?.public_id || "");
  const isExistingJob = Boolean(requestedJobId);
  /*
   * Spoerges der foerst efter at opgaven er meldt set, er svaret altid nej,
   * og tilsynet ville aldrig naa at staa groent paa den skaerm, man aabnede
   * for at se det.
   */
  jobVisitsWereUnseen = isExistingJob && isNavigationHighlighted("timelogged", requestedJobId);
  if (!isExistingJob) activeJob = null;
  if (customers.length === 0) await loadCustomers();
  if (leads.length === 0) await loadLeads();
  if (quotes.length === 0) await loadQuotes();
  if (invoices.length === 0) await loadInvoices();
  if (dialogSequence !== jobDialogSequence) return;
  if (isExistingJob) job = await request(`/jobs/${requestedJobId}`);
  if (dialogSequence !== jobDialogSequence) return;
  activeJob = isExistingJob ? job : null;
  const f = $("#job-form");
  f.reset();
  f.dataset.mode = isExistingJob ? "edit" : "create";
  f.dataset.jobId = isExistingJob ? String(job.public_id || "") : "";
  f.dataset.jobUpdatedAt = isExistingJob ? String(job.updated_at || "") : "";
  f.elements.public_id.value = isExistingJob ? String(job.public_id || "") : "";
  f.elements.customer_id.innerHTML =
    '<option value="">Select customer</option>' +
    customers
      .map(
        (c) =>
          `<option value="${c.public_id}">${escapeHtml(c.name || "Customer")}</option>`,
      )
      .join("");
  fillResponsibleUserSelect(
    f.elements.responsible_user_ids,
    job?.responsible_user_ids || [],
    0,
  );

  [
    "title",
    "customer_id",
    "status",
    "priority",
    "estimated_minutes",
    "actual_minutes",
    "budget",
    "hourly_rate",
    "work_address",
    "description",
  ].forEach((name) => {
    if (job?.[name] !== undefined && job[name] !== null) f.elements[name].value = job[name];
  });
  /*
   * Hvad timeprisen svarer til lige nu. Staar under feltet, saa man kan se
   * beloebet uden at gange minutter med en timepris i hovedet.
   */
  const tidsvaerdi = $("#job-form .job-time-value");
  if (tidsvaerdi) {
    const beloeb = Number(job?.time_value_ex_vat_minor || 0);
    tidsvaerdi.textContent = beloeb > 0
      ? `${formatMoney(beloeb)} ${localeText("for the registered time", "for den registrerede tid")}`
      : "";
  }
  const selectedCustomerId = job?.customer_id || presetCustomerId;
  if (selectedCustomerId) f.elements.customer_id.value = selectedCustomerId;

  /*
   * Arbejdsadressen foelger med fra kundekortet.
   *
   * Adressen staar allerede paa kunden - den er paakraevet dér - og den var
   * alligevel noget, man skulle over paa Kunder for at hente og taste ind i
   * haanden. Det kostede en adresse uden linjeskift ("Vejnavn 124000
   * Holbaek") og en opgave uden adresse, hver gang nogen glemte turen.
   *
   * Den arves kun, naar feltet er tomt, eller naar det staar med praecis den
   * adresse, vi selv satte ind. Har man skrevet sin egen - et andet sted paa
   * matriklen, en genbo - bliver den staaende, ogsaa hvis kunden skiftes.
   */
  const arvetAdresse = (customerId) => {
    const kunde = customers.find((c) => c.public_id === customerId);
    /* Feltet er én linje. Kundens adresse har linjeskift mellem vej og by, og
       de ville ellers blive klistret sammen til "Vejnavn 124000". */
    return String(kunde?.work_address || "")
      .split(/[\r\n]+/)
      .map((linje) => linje.trim())
      /* En vej, der selv ender paa komma, skal ikke have et til. */
      .map((linje) => (linje.endsWith(",") ? linje.slice(0, -1).trim() : linje))
      .filter(Boolean)
      .join(", ");
  };
  let arvetSat = "";
  const saetArvetAdresse = () => {
    const felt = f.elements.work_address;
    if (!felt) return;
    const egen = felt.value.trim();
    if (egen && egen !== arvetSat) return;
    const adresse = arvetAdresse(f.elements.customer_id.value);
    felt.value = adresse;
    arvetSat = adresse;
  };
  saetArvetAdresse();
  f.elements.due_at.value = inputDateTime(job?.due_at || "");
  refreshDateClearButtons();

  const refreshRelations = (preferredLead = "", preferredQuote = "") => {
    const customerId = f.elements.customer_id.value;
    const customerLeads = customerId
      ? leads.filter((lead) => lead?.contact?.public_id === customerId)
      : [];
    const customerQuotes = customerId
      ? quotes.filter((quote) => quote.customer_id === customerId)
      : [];
    f.elements.lead_id.innerHTML =
      '<option value="">None</option>' +
      customerLeads
        .map(
          (lead) =>
            `<option value="${lead.public_id}">${escapeHtml(lead.subject || lead.contact?.name || "Enquiry")}</option>`,
        )
        .join("");
    f.elements.quote_id.innerHTML =
      '<option value="">None</option>' +
      customerQuotes
        .map(
          (quote) =>
            `<option value="${quote.public_id}">${escapeHtml(quote.quote_number || quote.title || "Quote")}</option>`,
        )
        .join("");
    f.elements.lead_id.value = customerLeads.some((lead) => lead.public_id === preferredLead)
      ? preferredLead
      : "";
    f.elements.quote_id.value = customerQuotes.some((quote) => quote.public_id === preferredQuote)
      ? preferredQuote
      : "";
  };
  refreshRelations(job?.lead_id || "", job?.quote_id || "");

  const updateCreateInvoiceState = () => {
    const ready = Boolean(f.elements.title.value.trim() && f.elements.customer_id.value);
    const button = $("#job-create-invoice");
    button.disabled = !ready;
    button.title = ready ? "" : "Enter a title and customer. The job will be saved automatically before the invoice is created.";
  };
  f.elements.customer_id.onchange = () => {
    refreshRelations();
    saetArvetAdresse();
    updateCreateInvoiceState();
  };
  f.elements.title.oninput = updateCreateInvoiceState;

  $("#job-dialog-title").textContent = isExistingJob
    ? `${job.job_number} · ${job.title}`
    : "New job";
  $("#delete-job").hidden = !isExistingJob;
  $("#job-error").hidden = true;
  $("#job-save-status").textContent = "";
  renderJobInvoices(Array.isArray(job?.invoices) ? job.invoices : []);
  renderJobVisits(Array.isArray(job?.visits) ? job.visits : []);
  updateCreateInvoiceState();
  renderJobTimeline(job?.timeline || []);
  $("#job-dialog").showModal();
  // Kortet er tegnet og staar paa skaermen; foerst nu er tilsynet set.
  if (jobVisitsWereUnseen) void markJobVisitsSeen(requestedJobId);
}
function renderJobInvoices(items = []) {
  const target = $("#job-invoice-list");
  if (!target) return;
  target.innerHTML = items.length
    ? items
        .map(
          (invoice) =>
            `<button type="button" class="customer-invoice-item job-invoice-item" data-invoice-id="${escapeHtml(invoice.public_id)}"><span><strong>${escapeHtml(invoice.invoice_number || "Invoice draft")}</strong><small>${escapeHtml(invoiceDisplayStatusLabel(invoice))}${invoice.due_date ? ` · Due ${escapeHtml(invoice.due_date)}` : ""}</small></span><span class="customer-invoice-total">${escapeHtml(formatMoney(invoice.total_minor || 0))}</span></button>`,
        )
        .join("")
    : '<p class="muted small">There are no invoices on this job yet.</p>';
}
function visitStatusLabel(status) {
  return (
    {
      planned: localeText("Planned", "Planlagt"),
      performed: localeText("Carried out", "Udført"),
      cancelled: localeText("Cancelled", "Aflyst"),
    }[status] || status
  );
}
/*
 * Var der en registrering, man ikke havde set, da opgaven blev aabnet?
 * Saettes i openJob og laeses af renderJobVisits, saa kortet kan staa groent
 * paa netop det besoeg - og vaere almindeligt naeste gang.
 */
let jobVisitsWereUnseen = false;

function renderJobVisits(items = []) {
  const target = $("#job-visit-list");
  if (!target) return;
  activeJobVisits = Array.isArray(items) ? items : [];
  const minutes = activeJobVisits
    .filter((visit) => visit.status === "performed")
    .reduce((sum, visit) => sum + Number(visit.duration_minutes || 0), 0);
  const logged = $("#job-form")?.elements?.actual_minutes;
  if (logged) {
    /*
     * Once a job has visits, its logged time is their total and the server
     * keeps it that way. Leaving the field editable would invite a number
     * that the next saved visit silently overwrites.
     */
    logged.readOnly = activeJobVisits.length > 0;
    if (activeJobVisits.length > 0) logged.value = String(minutes);
  }
  target.innerHTML = activeJobVisits.length
    ? activeJobVisits
        .map((visit) => {
          const when = visit.performed_at || visit.scheduled_at || "";
          const meta = [visitStatusLabel(visit.status)];
          if (when) meta.push(formatDateTime(when));
          if (visit.performed_by_name) meta.push(visit.performed_by_name);
          // Uden titel stod der "Tilsyn 1 · " med et skilletegn og ingenting efter.
          const heading = [`${localeText("Visit", "Tilsyn")} ${Number(visit.visit_number || 0)}`, visit.title || ""]
            .filter(Boolean)
            .join(" · ");
          const nyTid =
            jobVisitsWereUnseen &&
            visit.status === "performed" &&
            Number(visit.duration_minutes || 0) > 0;
          return `<button type="button" class="customer-invoice-item job-visit-item${nyTid ? " is-new-timelog" : ""}" data-visit-id="${escapeHtml(visit.public_id)}"><span><strong>${escapeHtml(heading)}</strong><small>${escapeHtml(meta.join(" · "))}</small></span><span class="customer-invoice-total">${Number(visit.duration_minutes || 0)} min.</span></button>`;
        })
        .join("")
    : `<p class="muted small">${escapeHtml(localeText("No visits have been recorded on this job yet.", "Der er endnu ikke registreret tilsyn på opgaven."))}</p>`;
}
function openJobVisitDialog(visit = null) {
  if (!activeJob) return;
  const f = $("#job-visit-form");
  f.reset();
  activeVisitId = visit?.public_id || "";
  f.elements.public_id.value = activeVisitId;
  f.elements.title.value = visit?.title || "";
  f.elements.status.value = visit?.status || "planned";
  f.elements.duration_minutes.value = Number(visit?.duration_minutes || 0);
  f.elements.scheduled_at.value = inputDateTime(visit?.scheduled_at || "");
  f.elements.performed_at.value = inputDateTime(visit?.performed_at || "");
  f.elements.findings.value = visit?.findings || "";
  const performer = f.elements.performed_by;
  performer.innerHTML =
    `<option value="">${escapeHtml(localeText("Not stated", "Ikke angivet"))}</option>` +
    jobUsers
      .map((user) => `<option value="${Number(user.id)}">${escapeHtml(user.name)}</option>`)
      .join("");
  performer.value = visit?.performed_by ? String(visit.performed_by) : "";
  $("#job-visit-dialog-title").textContent = visit
    ? localeText("Edit visit", "Redigér tilsyn")
    : localeText("New visit", "Nyt tilsyn");
  $("#delete-job-visit").hidden = !visit;
  $("#job-visit-error").hidden = true;
  $("#job-visit-dialog").showModal();
}
async function submitJobVisit(method, path, body) {
  const error = $("#job-visit-error");
  error.hidden = true;
  try {
    activeJob = await request(path, method === "DELETE" ? { method } : { method, body: JSON.stringify(body) });
    renderJobVisits(activeJob.visits || []);
    renderJobTimeline(activeJob.timeline || []);
    $("#job-visit-dialog").close();
  } catch (e) {
    error.textContent = e.message;
    error.hidden = false;
  }
}
function jobEventLabel(type) {
  return (
    {
      "job.note": localeText("Internal note", "Intern note"),
      "job.visit_added": localeText("Visit added", "Tilsyn tilføjet"),
      "job.visit_updated": localeText("Visit updated", "Tilsyn opdateret"),
      "job.visit_deleted": localeText("Visit deleted", "Tilsyn slettet"),
    }[type] || localeText("Job updated", "Opgaven blev opdateret")
  );
}
function renderJobTimeline(items) {
  $("#job-timeline").innerHTML = items.length
    ? items
        .map(
          (e) =>
            `<article class="timeline-item"><strong>${jobEventLabel(e.event_type)}</strong>${e.payload?.note ? `<p>${escapeHtml(e.payload.note)}</p>` : ""}<div class="timeline-meta">${escapeHtml(e.actor_name || "System")} · ${escapeHtml(formatDateTime(e.created_at))}</div></article>`,
        )
        .join("")
    : '<p class="muted small">No activity yet.</p>';
  $("#add-job-note").disabled = !activeJob;
}
function jobPayload(f) {
  return {
    expected_updated_at: f.dataset.mode === "edit" ? String(f.dataset.jobUpdatedAt || "") : "",
    title: f.elements.title.value,
    customer_id: f.elements.customer_id.value,
    status: f.elements.status.value,
    priority: f.elements.priority.value,
    responsible_user_ids: selectedResponsibleUserIds(f.elements.responsible_user_ids),
    due_at: f.elements.due_at.value,
    estimated_minutes: f.elements.estimated_minutes.value,
    actual_minutes: f.elements.actual_minutes.value,
    budget: f.elements.budget.value,
    hourly_rate: f.elements.hourly_rate?.value ?? 0,
    work_address: f.elements.work_address.value,
    description: f.elements.description.value,
    lead_id: f.elements.lead_id.value,
    quote_id: f.elements.quote_id.value,
  };
}

async function showSystemNotification(item) {
  const options = {
    body: item.due_at ? formatDateTime(item.due_at) : "",
    tag: item.key,
    data: { view: item.view || "home" },
  };
  // The service worker is the reliable route on mobile, but Free ships without
  // one, so fall back to a plain notification rather than throwing — an
  // exception here used to abort the whole notification poll.
  try {
    if ("serviceWorker" in navigator && navigator.serviceWorker.controller) {
      const registration = await navigator.serviceWorker.ready;
      await registration.showNotification(item.title, options);
      return;
    }
    if (typeof Notification === "function") new Notification(item.title, options);
  } catch (error) {
    /* A blocked or unsupported notification must never break polling. */
  }
}
async function loadNotifications(force = false) {
  /*
   * Her stod ogsaa document.hidden. Det gav mening, da klokken kun blev
   * laest af en, der sad og saa paa den - men tallet staar nu i selve
   * fanebladet, og et faneblad i baggrunden er praecis det tilfaelde,
   * mærket er til for. Holdt vi op med at spoerge, mens det var skjult,
   * ville tallet foerst rette sig, naar man kom tilbage og alligevel
   * kunne se klokken selv.
   */
  if (!currentUser) return;
  if (notificationLoadPromise && !force) return notificationLoadPromise;

  notificationLoadPromise = (async () => {
    try {
      const data = await request("/notifications");
      const next = data.items || [];
      if (
        notificationKeysInitialized &&
        "Notification" in window &&
        Notification.permission === "granted"
      ) {
        for (const item of next) {
          if (
            !item.read &&
            !knownNotificationKeys.has(item.key)
          ) {
            await showSystemNotification(item);
          }
        }
      }
      notifications = next;
      knownNotificationKeys = new Set(next.map((item) => item.key));
      notificationKeysInitialized = true;
      renderNotifications(Number(data.unread || 0));
      return data;
    } finally {
      notificationLoadPromise = null;
    }
  })();

  return notificationLoadPromise;
}

/*
 * Fanebladet er det eneste sted, appen kan gøre opmærksom på sig selv uden
 * at bede om lov. En systemnotifikation kræver en tilladelse, de fleste
 * afviser; titlen og ikonet i fanebladet kræver ingen.
 *
 * Tre kanaler, med vilje, for de fejler hver for sig: titlen virker overalt,
 * ikonet kun hvor en SVG kan tegnes om, og app-mærket kun i en installeret
 * app. Falder to af dem bort, står den tredje tilbage.
 *
 * Tallet er klokkens ulæste - det samme, panelet viser. Menupunkternes
 * badges er en anden optælling (ting der venter), og den hører ikke til her:
 * den står på et toptal, så længe noget ligger uafsluttet, og et faneblad,
 * der altid råber, siger ingenting.
 */
const pristineDocumentTitle = document.title;
let tabBadgeShown = null;
let tabIconPristine = null;
const tabIconBadged = new Map();

function badgedIconSource(source, label) {
  const close = source.lastIndexOf("</svg>");
  const box = /viewBox="\s*([-\d.]+)[\s,]+([-\d.]+)[\s,]+([-\d.]+)[\s,]+([-\d.]+)\s*"/.exec(source);
  if (close < 0 || !box) return "";
  const [minX, minY, width, height] = box.slice(1).map(Number);
  if (!(width > 0) || !(height > 0)) return "";
  const radius = Math.min(width, height) * 0.3;
  const cx = minX + width - radius;
  const cy = minY + radius;
  const size = radius * (label.length > 1 ? 1.05 : 1.3);
  const mark =
    `<circle cx="${cx}" cy="${cy}" r="${radius}" fill="#e5484d" stroke="#0b1524" stroke-width="${radius * 0.14}"/>` +
    `<text x="${cx}" y="${cy + size * 0.35}" fill="#ffffff" font-family="Helvetica,Arial,sans-serif"` +
    ` font-size="${size}" font-weight="bold" text-anchor="middle">${label}</text>`;
  return source.slice(0, close) + mark + source.slice(close);
}

async function paintTabIcon(count) {
  const link = document.querySelector('link[rel~="icon"]');
  if (!link) return;
  if (tabIconPristine === null) tabIconPristine = link.getAttribute("href") || "";
  if (!tabIconPristine) return;
  if (count === 0) {
    link.setAttribute("href", tabIconPristine);
    return;
  }
  const label = count > 9 ? "9+" : String(count);
  if (!tabIconBadged.has(label)) {
    const response = await fetch(tabIconPristine, { credentials: "same-origin" });
    if (!response.ok) return;
    const badged = badgedIconSource(await response.text(), label);
    if (!badged) return;
    tabIconBadged.set(label, "data:image/svg+xml;charset=utf-8," + encodeURIComponent(badged));
  }
  link.setAttribute("href", tabIconBadged.get(label));
}

function applyTabBadge(unread) {
  const count = Math.max(0, Number(unread) || 0);
  if (count === tabBadgeShown) return;
  tabBadgeShown = count;
  document.title = count > 0 ? `(${count}) ${pristineDocumentTitle}` : pristineDocumentTitle;
  /* Ikonet hentes og tegnes om; et nej undervejs må ikke tage titlen med. */
  void paintTabIcon(count).catch(() => {});
  try {
    const badge =
      count > 0 ? navigator.setAppBadge?.(count) : navigator.clearAppBadge?.();
    badge?.catch?.(() => {});
  } catch (error) {
    /* Mærket findes ikke uden for en installeret app. Det er ikke en fejl. */
  }
}

function renderNotifications(unread) {
  applyTabBadge(unread);
  const count = $("#notification-count");
  count.textContent = String(unread);
  count.hidden = unread === 0;
  $("#notification-summary").textContent = unread
    ? `${unread} ${tr(unread === 1 ? "unread" : "unread plural")}`
    : "";
  $("#notification-list").innerHTML = notifications
    .map(
      (n) =>
        `<div class="notification-row"><button type="button" class="notification-item${n.read ? " is-read" : ""}" data-type="${escapeHtml(String(n.type || ""))}" data-key="${n.key}" data-view="${n.view}" data-entity="${escapeHtml(String(n.entity_id || ""))}"><span class="notification-dot"></span><span><strong>${escapeHtml(tr(n.title))}</strong><small>${escapeHtml(formatDateTime(n.due_at))}</small></span></button><button type="button" class="notification-dismiss" data-key="${n.key}" aria-label="${escapeHtml(tr("Clear notification"))}" title="${escapeHtml(tr("Clear notification"))}">×</button></div>`,
    )
    .join("");
  $("#notification-empty").hidden = notifications.length > 0;
}

function labelForQuoteStatus(status) {
  return (
    {
      draft: "Draft",
      sent: "Sent",
      won: "Won",
      lost: "Lost",
      accepted: "Won",
      rejected: "Lost",
      expired: "Expired",
      /*
       * Sat direkte og ikke via ordbogen: dér betyder "Cancelled" allerede
       * "Aflyst", som er det rigtige ord om en aftale og det forkerte om et
       * tilbud. Et tilbud bliver annulleret, ikke aflyst.
       */
      cancelled: localeText("Cancelled", "Annulleret"),
    }[status] || status
  );
}

async function loadQuotes() {
  quotes = await request("/quotes");
  renderQuotes();
}

function filteredQuotes() {
  const search = String($("#quote-search")?.value || "").trim();
  const filter = $("#quote-status-filter")?.value || "all";
  if (search) sikrKundeopslag(renderQuotes);
  return quotes.filter((q) => {
    if (filter !== "all" && q.status !== filter) return false;
    const kunde = kundeKontakt(q.customer_id, q.customer?.name);
    return soegTraef(search, [q.quote_number, q.title, q.customer?.name, ...kunde.tekst], kunde.numre);
  });
}

/**
 * Belobet i tilbudslisten: det uden moms stort, det med moms smaat.
 *
 * Ekskl. moms er det tal, forretningen bliver gjort op i - summen under
 * tabellen og rapporten regner begge i det - saa det er det, der skal kunne
 * laeses paa en telefon uden at zoome. Men kunden faar en pris med moms, og
 * det er den, han ringer om, saa den skal staa der ogsaa.
 *
 * Den lille linje kommer kun, naar der er forskel. Et tilbud uden moms, og
 * et gammelt tilbud der blev skrevet, for subtotalen blev gemt, ville ellers
 * faa det samme tal to gange - og i det sidste tilfaelde med "inkl. moms"
 * under et belob, ingen ved om er med eller uden.
 */
function quoteTotalCell(q) {
  const udenMoms = q.subtotal_minor ?? q.total_minor;
  const medMoms = Number(q.total_minor ?? 0);
  const visMedMoms = q.subtotal_minor != null && medMoms !== Number(q.subtotal_minor);
  const lille = visMedMoms
    ? `<br><span class="muted small">${escapeHtml(formatMoney(medMoms))} ${escapeHtml(localeText("incl. VAT", "inkl. moms"))}</span>`
    : "";
  return `<td class="num">${escapeHtml(formatMoney(udenMoms))}${lille}</td>`;
}

function renderQuotes() {
  const visible = filteredQuotes();
  filterTalFor(["#quote-status-filter"], filteredQuotes);
  $("#quote-rows").innerHTML = visible
    .map(
      (q) =>
        `<tr data-quote-id="${escapeHtml(q.public_id)}"><td><strong>${escapeHtml(q.quote_number || "Draft")}</strong><br><span class="muted small">${escapeHtml(q.title || "Untitled")}</span></td><td>${escapeHtml(q.customer?.name || "")}</td><td><span class="status status-${escapeHtml(q.status)}">${escapeHtml(labelForQuoteStatus(q.status))}</span></td><td>${escapeHtml(formatDateTime(q.created_at))}</td><td>${escapeHtml(q.valid_until || "—")}</td><td>${escapeHtml(q.responsible || "—")}</td>${quoteTotalCell(q)}</tr>`,
    )
    .join("");
  $("#quote-empty").hidden = visible.length > 0;
  const counts = Object.fromEntries(
    ["draft", "sent", "won", "lost"].map((status) => [
      status,
      quotes.filter((quote) => quote.status === status).length,
    ]),
  );
  $("#quote-stats").innerHTML =
    `<div class="stat"><span class="muted">Drafts</span><strong>${counts.draft}</strong></div><div class="stat"><span class="muted">Sent</span><strong>${counts.sent}</strong></div><div class="stat"><span class="muted">Won</span><strong>${counts.won}</strong></div><div class="stat"><span class="muted">${escapeHtml(localeText("Total value (excl. VAT)", "Samlet værdi (ekskl. moms)"))}</span><strong>${formatMoney(quotes.reduce((n, quote) => n + Number(quote.subtotal_minor || 0), 0))}</strong></div>`;
  $("#quote-rows")
    .querySelectorAll("tr")
    .forEach((tr) =>
      tr.addEventListener("click", () => openQuote(tr.dataset.quoteId)),
    );
}

function normalizeStatus(status) {
  const value = String(status || "")
    .trim()
    .toLowerCase();
  return (
    {
      ny: "new",
      nye: "new",
      "afventer kunde": "awaiting_customer",
      opfølgning: "followup",
      opfolgning: "followup",
      møde: "meeting",
      mode: "meeting",
      telefon: "phone",
      "e-mail": "email",
      email: "email",
      "anden handling": "other_action",
      besigtigelse: "inspection_scheduled",
      "besigtigelse aftalt": "inspection_scheduled",
      "tilbud sendt": "quote_sent",
      vundet: "won",
    }[value] || value
  );
}

function labelForStatus(status) {
  return (
    {
      new: localeText("New", "Ny"),
      contacted: localeText("Contacted", "Kontaktet"),
      awaiting_customer: localeText("Awaiting customer", "Afventer kunde"),
      followup: localeText("Follow-up", "Opfølgning"),
      meeting: localeText("Meeting", "Møde"),
      phone: localeText("Phone", "Telefon"),
      email: localeText("Email", "E-mail"),
      other_action: localeText("Other action", "Anden handling"),
      inspection_scheduled: localeText("Inspection scheduled", "Besigtigelse aftalt"),
      quote_drafting: localeText("Quote drafting", "Tilbud udarbejdes"),
      quote_sent: localeText("Quote sent", "Tilbud sendt"),
      won: localeText("Won", "Vundet"),
      lost: localeText("Lost", "Tabt"),
      not_relevant: localeText("Not relevant", "Ikke relevant"),
    }[normalizeStatus(status)] ||
    status ||
    localeText("New", "Ny")
  );
}

function labelForInvoiceStatus(status) {
  return (
    {
      draft: "Draft",
      finalized: "Finalised",
      booked: "Finalised",
      sent: "Sent",
      paid: "Paid",
    }[status] ||
    status ||
    "Draft"
  );
}

function openSidebar() {
  $("#app-sidebar").classList.add("is-open");
  $("#sidebar-backdrop").hidden = false;
}

function closeSidebar() {
  $("#app-sidebar").classList.remove("is-open");
  $("#sidebar-backdrop").hidden = true;
}

function currentKpiOrder() {
  return Array.from(
    document.querySelectorAll("#dashboard-kpis .kpi-card[data-kpi-id]"),
  ).map((card) => card.dataset.kpiId);
}

async function persistKpiOrder() {
  const order = currentKpiOrder();
  dashboardData.kpi_order = order;
  try {
    await request("/dashboard/kpi-order", {
      method: "PATCH",
      body: JSON.stringify({ order }),
    });
  } catch (exception) {
    const help = $("#kpi-order-help");
    help.textContent = exception.message || "The order could not be saved.";
    help.hidden = false;
  }
}

function bindKpiDragAndDrop() {
  const grid = $("#dashboard-kpis");
  if (!grid) return;
  grid.classList.toggle("is-ordering", kpiOrderMode);
  grid.querySelectorAll(".kpi-card").forEach((card) => {
    const handle = card.querySelector(".kpi-drag-handle");
    if (!handle) return;
    handle.disabled = !kpiOrderMode;
    handle.addEventListener("pointerdown", (event) => {
      if (!kpiOrderMode) return;
      event.preventDefault();
      const dragged = card;
      dragged.classList.add("is-dragging");
      handle.setPointerCapture?.(event.pointerId);
      const move = (moveEvent) => {
        moveEvent.preventDefault();
        const target = document
          .elementFromPoint(moveEvent.clientX, moveEvent.clientY)
          ?.closest(".kpi-card");
        grid
          .querySelectorAll(".kpi-card")
          .forEach((item) => item.classList.remove("is-drop-target"));
        if (!target || target === dragged || target.parentElement !== grid)
          return;
        target.classList.add("is-drop-target");
        const rect = target.getBoundingClientRect();
        const before =
          moveEvent.clientY < rect.top + rect.height / 2 ||
          moveEvent.clientX < rect.left + rect.width / 2;
        grid.insertBefore(dragged, before ? target : target.nextSibling);
      };
      const finish = async () => {
        dragged.classList.remove("is-dragging");
        grid
          .querySelectorAll(".kpi-card")
          .forEach((item) => item.classList.remove("is-drop-target"));
        document.removeEventListener("pointermove", move);
        document.removeEventListener("pointerup", finish);
        document.removeEventListener("pointercancel", finish);
        await persistKpiOrder();
      };
      document.addEventListener("pointermove", move, { passive: false });
      document.addEventListener("pointerup", finish, { once: true });
      document.addEventListener("pointercancel", finish, { once: true });
    });
    handle.addEventListener("keydown", async (event) => {
      if (
        !kpiOrderMode ||
        !["ArrowLeft", "ArrowRight", "ArrowUp", "ArrowDown"].includes(event.key)
      )
        return;
      event.preventDefault();
      const cards = Array.from(grid.querySelectorAll(".kpi-card"));
      const index = cards.indexOf(card);
      const columns =
        window.innerWidth <= 520
          ? 1
          : window.innerWidth <= 900
            ? 2
            : window.innerWidth <= 1180
              ? 3
              : 4;
      const delta = {
        ArrowLeft: -1,
        ArrowRight: 1,
        ArrowUp: -columns,
        ArrowDown: columns,
      }[event.key];
      const targetIndex = Math.max(
        0,
        Math.min(cards.length - 1, index + delta),
      );
      if (targetIndex === index) return;
      const target = cards[targetIndex];
      grid.insertBefore(
        card,
        targetIndex > index ? target.nextSibling : target,
      );
      handle.focus();
      await persistKpiOrder();
    });
  });
}

function toggleKpiOrderMode() {
  kpiOrderMode = !kpiOrderMode;
  $("#toggle-kpi-order").textContent = kpiOrderMode ? "Done" : "Customize KPIs";
  $("#kpi-order-help").hidden = !kpiOrderMode;
  renderHomeDashboard();
}

async function loadDashboard(force = false) {
  if (dashboardLoadPromise) return dashboardLoadPromise;
  if (force) dashboardData = {};
  dashboardLoadPromise = request("/dashboard")
    .then((data) => {
      dashboardData = data || {};
      renderHomeDashboard();
      renderDashboardTables();
      return dashboardData;
    })
    .catch(() => {
      dashboardData = {
        lead_statuses: leadStats,
        invoice_statuses: invoiceStats,
        open_leads: leads.filter(
          (lead) => !LUKKEDE_STATUSSER.includes(normalizeStatus(lead.status)),
        ).length,
        counts: {
          contacts: new Set(
            leads.map((lead) => lead.contact?.public_id).filter(Boolean),
          ).size,
          completed: Number(leadStats.won || 0) + Number(leadStats.lost || 0),
        },
      };
      renderHomeDashboard();
      return dashboardData;
    })
    .finally(() => {
      dashboardLoadPromise = null;
    });
  return dashboardLoadPromise;
}

/*
 * Hvad hovedsidens tal er regnet over.
 *
 * Serveren regner dem i én forespoergsel over hele databasen. Skal raekkerne
 * bag kunne naa det samme tal, maa de foelge de samme graenser - og dem er
 * der tre af, som ingen af dem er aabenlyse:
 *
 *   testkunden er ude overalt paa hovedsiden (FiguresScope)
 *   arkiverede henvendelser taeller ikke med
 *   en krediteret faktura og en kreditnota er ude af fakturatallene
 *
 * Hver reproduktion her er proevet mod serverens eget tal paa rigtige data,
 * foer den blev skrevet. Det er ikke en formalitet: "aaben henvendelse" saa
 * ud til at betyde "ikke vundet eller tabt", og gav fem for mange, fordi
 * not_relevant ogsaa er lukket.
 */
const HOME_LUKKET_HENVENDELSE = ["won", "lost", "not_relevant"];
const HOME_AABEN_FAKTURA = ["finalized", "booked", "sent"];

function homeDato(date) {
  const to = (n) => String(n).padStart(2, "0");
  return `${date.getFullYear()}-${to(date.getMonth() + 1)}-${to(date.getDate())}`;
}

function homePeriode() {
  const nu = new Date();
  const naeste = new Date(nu.getFullYear(), nu.getMonth() + 1, 1);
  return {
    nu,
    iDag: homeDato(nu),
    forfalderTil: homeDato(new Date(nu.getTime() + 14 * 86400000)),
    maanedStart: homeDato(new Date(nu.getFullYear(), nu.getMonth(), 1)),
    maanedSlut: homeDato(naeste),
  };
}

function homeIMaaneden(value, periode) {
  const v = String(value || "");
  return v !== "" && v >= periode.maanedStart && v < periode.maanedSlut;
}

/* Listerne hentes foerst her: hovedsiden maa ikke vente paa dem for at aabne. */
async function homeRecords() {
  if (!invoices.length) await loadInvoices();
  if (!leads.length) await loadLeads();
  if (!customers.length) await loadCustomers();
  const ude = new Set(
    customers.filter((c) => c.excluded_from_figures).map((c) => String(c.public_id || "")),
  );
  return {
    leads: leads.filter((l) => !l.archived && !ude.has(String(l.contact?.public_id || ""))),
    invoices: invoices.filter(
      (i) => !i.credited && !i.is_credit_note && !ude.has(String(i.contact_public_id || "")),
    ),
  };
}

function homeKpiDetail(id, item) {
  const eyebrow = localeText("Overview", "Oversigt");
  const base = { eyebrow, label: item.label, value: String(item.value) };
  const hNote = localeText(
    "Enquiries that count in the figures. Archived ones are left out",
    "Henvendelser der tæller med i tallene. Arkiverede er ude",
  );
  const fNote = localeText(
    "Excluding VAT. Credited invoices and credit notes are left out",
    "Ekskl. moms. Krediterede fakturaer og kreditnotaer er ude",
  );
  const fTael = localeText(
    "Invoices that count in the figures. Credited ones and credit notes are left out",
    "Fakturaer der tæller med i tallene. Krediterede og kreditnotaer er ude",
  );
  const aaben = (l) => !HOME_LUKKET_HENVENDELSE.includes(String(l.status || "new"));

  const leadKort = (note, matches, tom) => ({
    ...base,
    note,
    loadRows: async () => (await homeRecords()).leads.filter(matches).map(leadStatRow),
    emptyText: tom,
  });
  const fakturaTael = (matches, tom) => ({
    ...base,
    note: fTael,
    loadRows: async () =>
      (await homeRecords()).invoices.filter(matches).map((i) => invoiceStatRow(i, null, "")),
    emptyText: tom,
  });
  const fakturaBeloeb = (minor, matches, tom) => ({
    ...base,
    note: fNote,
    totalMinor: Number(minor || 0),
    loadRows: async () =>
      byAmount(
        (await homeRecords()).invoices
          .filter(matches)
          .map((i) => invoiceStatRow(i, Number(i.subtotal_minor || 0), "")),
      ),
    emptyText: tom,
  });

  const p = homePeriode();
  const ingenHenv = localeText("No enquiry has this status.", "Ingen henvendelse har denne status.");
  const ingenFak = localeText("No invoice matches.", "Ingen faktura passer.");
  const dueSoon = dashboardData.due_soon_invoices || {};
  const overdueInv = dashboardData.overdue_invoices || {};
  const paidMonth = dashboardData.paid_this_month || {};
  const bookedMonth = dashboardData.booked_this_month || {};
  const wonMonth = dashboardData.won_value_this_month || {};

  switch (id) {
    case "new_leads":
      return leadKort(hNote, (l) => !l.status || l.status === "new", ingenHenv);
    case "awaiting_customer":
      return leadKort(hNote, (l) => l.status === "awaiting_customer", ingenHenv);
    case "quote_sent":
      return leadKort(hNote, (l) => l.status === "quote_sent", ingenHenv);
    case "won":
      return leadKort(hNote, (l) => l.status === "won", ingenHenv);
    case "open_leads":
      return leadKort(
        hNote +
          localeText(
            ". Won, lost and not relevant are closed",
            ". Vundet, tabt og ikke relevant er lukkede",
          ),
        aaben,
        ingenHenv,
      );
    case "overdue_followups":
      return leadKort(
        localeText(
          "Open enquiries whose next action is in the past",
          "Åbne henvendelser, hvis næste handling er passeret",
        ),
        (l) =>
          aaben(l) &&
          l.next_action_at &&
          new Date(String(l.next_action_at).replace(" ", "T")) < p.nu,
        localeText("No follow-up is overdue.", "Ingen opfølgning er forfalden."),
      );
    case "due_soon_invoices":
      return {
        ...fakturaTael(
          (i) =>
            HOME_AABEN_FAKTURA.includes(String(i.status || "")) &&
            i.due_date &&
            i.due_date >= p.iDag &&
            i.due_date <= p.forfalderTil,
          ingenFak,
        ),
        note: localeText(
          "Finalised and sent invoices falling due in the next 14 days. The deadline has not passed",
          "Færdiggjorte og sendte fakturaer med frist inden for 14 dage. Fristen er ikke overskredet",
        ),
      };
    case "overdue_invoices":
      return {
        ...fakturaTael(
          (i) =>
            HOME_AABEN_FAKTURA.includes(String(i.status || "")) &&
            i.due_date &&
            i.due_date < p.iDag,
          localeText("No invoice is overdue.", "Ingen faktura er over forfald."),
        ),
        note: localeText(
          "Finalised and sent invoices whose deadline has passed",
          "Færdiggjorte og sendte fakturaer, hvor fristen er overskredet",
        ),
      };
    case "outstanding":
      return fakturaBeloeb(
        dashboardData.outstanding_subtotal_minor ?? dashboardData.outstanding_total_minor ?? 0,
        (i) => HOME_AABEN_FAKTURA.includes(String(i.status || "")),
        localeText("Nothing is outstanding.", "Der er intet udestående."),
      );
    case "paid_month":
      return fakturaBeloeb(
        paidMonth.subtotal_minor ?? paidMonth.total_minor ?? 0,
        (i) => String(i.status || "") === "paid" && homeIMaaneden(i.paid_at, p),
        localeText("Nothing is paid this month.", "Der er ikke betalt noget denne måned."),
      );
    case "won_value_month": {
      /*
       * Tallet er regnet faerdigt paa serveren, og vaerdien pr. henvendelse
       * foelger ikke med. Den opdeling hoerer hjemme i Rapporter, hvor hele
       * traperaekken staar - saa her siges reglen og populationen, og der
       * loves ikke en liste, der ikke findes.
       */
      const antal = Number(wonMonth.won_count || 0);
      /*
       * Hver henvendelse med det beloeb, den bidrager med, og hvor beloebet
       * kommer fra. Serveren har allerede regnet dem ud - her laegges intet
       * sammen, saa raekkerne og totalen kan ikke komme til at vaere uenige.
       */
      const kilde = {
        invoice: localeText("invoiced", "faktureret"),
        quote: localeText("quote", "tilbud"),
        job: localeText("job budget", "opgavebudget"),
        // Opgaven havde intet budget, så den er sin registrerede tid
        // værd. Står der "opgavebudget" på dét tal, er det en påstand
        // om en aftale, der ikke findes.
        job_time: localeText("time logged", "registreret tid"),
        estimate: localeText("estimate", "estimat"),
        // En vundet sag uden faktura, tilbud, budget eller estimat. Den
        // bidrager med nul, men den er vundet - og uden den her linje stod
        // tallet "8 henvendelser" over syv raekker.
        none: localeText("not priced yet", "ikke prissat"),
      };
      const raekker = (wonMonth.leads || []).map((l) => ({
        label: l.customer || localeText("Unknown", "Ukendt"),
        meta: [l.subject, kilde[l.tier] || l.tier].filter(Boolean).join(" · "),
        value: l.tier === "none" ? "—" : formatMoney(Number(l.ex_vat_minor || 0)),
        minor: Number(l.ex_vat_minor || 0),
        open: () => void openLead(l.public_id),
      }));
      return {
        eyebrow: localeText("Overview", "Oversigt"),
        label: item.label,
        value: String(item.value),
        note:
          localeText(
            `Won this month: ${antal} ${antal === 1 ? "enquiry" : "enquiries"}. `,
            `Vundet denne måned: ${antal} ${antal === 1 ? "henvendelse" : "henvendelser"}. `,
          ) +
          localeText(
            "The value follows what was agreed - the quote, else the job budget, else the time logged, else the estimate - and the invoice when more has been invoiced than that",
            "Værdien følger det aftalte - tilbuddet, ellers opgavebudgettet, ellers den registrerede tid, ellers estimatet - og fakturaen, hvis der er faktureret mere end det",
          ),
        totalMinor: Number(wonMonth.ex_vat_minor || 0),
        rows: raekker,
        emptyText: localeText(
          "Nothing has been won this month.",
          "Der er ikke vundet noget denne måned.",
        ),
      };
    }
    case "booked_month":
      return fakturaBeloeb(
        bookedMonth.subtotal_minor ?? bookedMonth.total_minor ?? 0,
        (i) => homeIMaaneden(i.finalized_at, p),
        localeText("Nothing is invoiced this month.", "Der er ikke faktureret noget denne måned."),
      );
    default:
      return null;
  }
}

/* Kortet er en artikel, ikke en knap - saa tastaturet skal have sin egen vej ind. */
document.addEventListener("keydown", (event) => {
  if (event.key !== "Enter" && event.key !== " ") return;
  const card = event.target?.closest?.(".kpi-card[data-stat-index]");
  if (!card || kpiOrderMode) return;
  event.preventDefault();
  card.click();
});

function renderHomeDashboard() {
  const lead = dashboardData.lead_statuses || leadStats || {};
  const invoice = dashboardData.invoice_statuses || invoiceStats || {};
  const dueSoon = dashboardData.due_soon_invoices || {};
  const overdueInvoices = dashboardData.overdue_invoices || {};
  const paidMonth = dashboardData.paid_this_month || {};
  const bookedMonth = dashboardData.booked_this_month || {};
  const counts = dashboardData.counts || {};
  /*
   * Vundet vaerdi denne maaned kommer faerdigregnet fra serveren, fra
   * rapportens egen beregning. Her laegges intet sammen - saa kan de to
   * skaerme ikke komme til at sige hvert sit.
   */
  const wonMonth = dashboardData.won_value_this_month || {};

  const kpiDefinitions = {
    new_leads: {
      label: "New enquiries",
      value: Number(lead.new || 0),
      detail: "Not processed yet",
    },
    awaiting_customer: {
      label: "Awaiting customer",
      value: Number(lead.awaiting_customer || 0),
      detail: "Requires follow-up later",
    },
    quote_sent: {
      label: "Quote sent",
      value: Number(lead.quote_sent || 0),
      detail: "Awaiting acceptance",
    },
    won: {
      label: "Won",
      value: Number(lead.won || 0),
      detail: `${Number(dashboardData.won_this_month || 0)} this month`,
    },
    open_leads: {
      label: "Open enquiries",
      value: Number(dashboardData.open_leads || 0),
      detail: "Not won or lost",
    },
    overdue_followups: {
      label: "Overdue follow-ups",
      value: Number(dashboardData.overdue_followups || 0),
      detail: `${Number(dashboardData.upcoming_followups || 0)} in the next 7 days`,
      alert: Number(dashboardData.overdue_followups || 0) > 0,
    },
    due_soon_invoices: {
      label: "Due within 14 days",
      value: Number(dueSoon.count || 0),
      detail: `${formatMoney(dueSoon.subtotal_minor ?? dueSoon.total_minor ?? 0)} · ${localeText("excl. VAT", "ekskl. moms")} · not overdue`,
      className: "is-upcoming",
    },
    overdue_invoices: {
      label: "Overdue invoices",
      value: Number(overdueInvoices.count || 0),
      detail: `${formatMoney(overdueInvoices.subtotal_minor ?? overdueInvoices.total_minor ?? 0)} · ${localeText("excl. VAT", "ekskl. moms")} · overdue`,
      alert: Number(overdueInvoices.count || 0) > 0,
      className: "is-overdue",
    },
    outstanding: {
      label: localeText("Outstanding (excl. VAT)", "Udestående (ekskl. moms)"),
      value: formatMoney(dashboardData.outstanding_subtotal_minor ?? dashboardData.outstanding_total_minor ?? 0),
      detail: "Finalised and sent",
    },
    paid_month: {
      label: localeText("Paid this month (excl. VAT)", "Betalt denne måned (ekskl. moms)"),
      value: formatMoney(paidMonth.subtotal_minor ?? paidMonth.total_minor ?? 0),
      detail: `${Number(paidMonth.count || 0)} ${Number(paidMonth.count || 0) === 1 ? localeText("invoice", "faktura") : localeText("invoices", "fakturaer")}`,
    },
    won_value_month: {
      label: localeText("Won value this month (excl. VAT)", "Vundet værdi denne måned (ekskl. moms)"),
      value: formatMoney(wonMonth.ex_vat_minor ?? 0),
      detail: `${Number(wonMonth.won_count || 0)} ${
        Number(wonMonth.won_count || 0) === 1
          ? localeText("won enquiry", "vundet henvendelse")
          : localeText("won enquiries", "vundne henvendelser")
      }`,
    },
    booked_month: {
      label: localeText("Invoiced this month (excl. VAT)", "Faktureret denne måned (ekskl. moms)"),
      value: formatMoney(bookedMonth.subtotal_minor ?? bookedMonth.total_minor ?? 0),
      detail: `${Number(bookedMonth.count || 0)} ${Number(bookedMonth.count || 0) === 1 ? localeText("invoice", "faktura") : localeText("invoices", "fakturaer")}`,
    },
  };
  const defaultOrder = Object.keys(kpiDefinitions);
  const storedOrder = Array.isArray(dashboardData.kpi_order)
    ? dashboardData.kpi_order
    : [];
  const order = [
    ...storedOrder.filter((id) => kpiDefinitions[id]),
    ...defaultOrder.filter((id) => !storedOrder.includes(id)),
  ];
  const kpiGrid = $("#dashboard-kpis");
  kpiGrid.classList.toggle("is-ordering", kpiOrderMode);
  /*
   * Kortene bliver staaende som de er - artikel, traekhaandtag og
   * farvemarkering. Der kommer kun attributter paa, saa raekkefoelgen kan
   * trækkes som foer og tallet nu kan slaas op.
   */
  kpiGrid.dataset.statGroup = "home";
  statCardDetails.home = order.map((id) => homeKpiDetail(id, kpiDefinitions[id]));
  kpiGrid.innerHTML = order
    .map((id, index) => {
      const item = kpiDefinitions[id];
      return `<article class="kpi-card${item.alert ? " is-alert" : ""}${item.className ? ` ${item.className}` : ""}" data-kpi-id="${escapeHtml(id)}" data-stat-index="${index}" tabindex="0" aria-haspopup="dialog">
      <button type="button" class="kpi-drag-handle" aria-label="Flyt ${escapeHtml(item.label)}" title="Drag to move">⋮⋮</button>
      <span class="kpi-label">${escapeHtml(item.label)}</span>
      <strong class="kpi-value">${escapeHtml(String(item.value))}</strong>
      <span class="kpi-detail">${escapeHtml(item.detail)}</span>
    </article>`;
    })
    .join("");
  bindKpiDragAndDrop();

  const stages = [
    ["new", labelForStatus("new")],
    ["contacted", labelForStatus("contacted")],
    ["awaiting_customer", labelForStatus("awaiting_customer")],
    ["followup", labelForStatus("followup")],
    ["meeting", labelForStatus("meeting")],
    ["inspection_scheduled", labelForStatus("inspection_scheduled")],
    ["phone", labelForStatus("phone")],
    ["email", labelForStatus("email")],
    ["quote_drafting", labelForStatus("quote_drafting")],
    ["quote_sent", labelForStatus("quote_sent")],
    ["won", labelForStatus("won")],
  ];
  const maxStage = Math.max(
    1,
    ...stages.map(([key]) => Number(lead[key] || 0)),
  );
  $("#pipeline-stages").innerHTML = stages
    .map(([key, label]) => {
      const value = Number(lead[key] || 0);
      return `<div class="pipeline-row"><span>${escapeHtml(label)}</span><div class="pipeline-track"><div class="pipeline-fill" style="width:${Math.max(value ? 5 : 0, (value / maxStage) * 100)}%"></div></div><strong>${value}</strong></div>`;
    })
    .join("");

  const attention = [
    {
      count: Number(dashboardData.overdue_followups || 0),
      title: "Overdue follow-ups",
      detail: "Enquiries with an overdue next action",
      type: "danger",
    },
    {
      count: Number(overdueInvoices.count || 0),
      title: "Overdue invoices",
      detail: `${formatMoney(overdueInvoices.subtotal_minor ?? overdueInvoices.total_minor ?? 0)} · ${localeText("excl. VAT", "ekskl. moms")}`,
      type: "danger",
    },
    {
      count: Number(dueSoon.count || 0),
      title: "Invoices due soon",
      detail: `${formatMoney(dueSoon.subtotal_minor ?? dueSoon.total_minor ?? 0)} ${localeText("excl. VAT", "ekskl. moms")} · within 14 days`,
      type: "warning",
    },
    {
      count: Number(dashboardData.upcoming_followups || 0),
      title: "Upcoming follow-ups",
      detail: "Next 7 days",
      type: "",
    },
  ];
  $("#dashboard-attention").innerHTML = attention
    .map(
      (item) =>
        `<article class="attention-item${item.type ? ` is-${item.type}` : ""}"><div class="attention-number">${item.count}</div><div><strong>${escapeHtml(item.title)}</strong><span>${escapeHtml(item.detail)}</span></div></article>`,
    )
    .join("");

}

function renderDashboardTables() {
  const recent = leads.length ? leads.slice(0, 5) : (dashboardData.recent_leads || []);
  $("#recent-leads-empty").hidden = recent.length !== 0;
  $("#recent-lead-rows").innerHTML = recent
    .map(
      (lead) => `
    <tr class="lead-row" data-id="${escapeHtml(lead.public_id)}" tabindex="0">
      <td><strong>${escapeHtml(lead.contact?.name || "Unknown")}</strong></td>
      <td>${escapeHtml(lead.subject || "")}</td>
      <td><span class="badge">${escapeHtml(labelForStatus(lead.status))}</span></td>
    </tr>`,
    )
    .join("");

  const dueSource = invoices.length ? invoices : (dashboardData.due_invoices || []);
  const due = dueSource
    .filter(
      (invoice) =>
        ["finalized", "sent"].includes(invoice.status) && invoice.due_date
        && !invoice.is_credit_note && Number(invoice.outstanding_minor ?? invoice.total_minor ?? 0) > 0,
    )
    .sort((a, b) => String(a.due_date).localeCompare(String(b.due_date)))
    .slice(0, 5);
  $("#due-invoices-empty").hidden = due.length !== 0;
  $("#due-invoice-rows").innerHTML = due
    .map(
      (invoice) => `
    <tr class="invoice-row" data-id="${escapeHtml(invoice.public_id)}" tabindex="0">
      <td><strong>${escapeHtml(invoice.customer?.name || "Unknown")}</strong></td>
      <td>${escapeHtml(invoice.due_date || "—")}</td>
      <td class="num"><strong>${escapeHtml(formatMoney(invoice.outstanding_minor ?? invoice.total_minor ?? 0))}</strong></td>
    </tr>`,
    )
    .join("");
}

// --- Terms of trade -------------------------------------------------------
// An uploaded PDF is what the customer gets; the textarea is the simple option
// for a company that has no finished document. The file input carries no name
// attribute on purpose, so saveSettings()'s Object.fromEntries(new FormData())
// never tries to send a File in the settings JSON.
const TERMS_PREVIEW_URL = DOCUMENT_BASE.replace(/\/invoices$/, "/terms");

const INVOICE_ARCHIVE_BASE = DOCUMENT_BASE.replace(/\/invoices$/, "/invoices/archive");
function invoiceArchiveUrl(year) { return `${INVOICE_ARCHIVE_BASE}/${encodeURIComponent(String(year))}`; }
function archiveYears() {
  const years = new Set();
  (invoices || []).forEach((invoice) => {
    const m = String(invoice?.invoice_date || "").match(/^(20\d{2})-/);
    if (m && invoice?.status !== "draft") years.add(Number(m[1]));
  });
  years.add(new Date().getFullYear());
  return [...years].sort((a,b)=>b-a);
}
function populateArchiveYears() {
  const years = archiveYears();
  [$("#invoice-archive-year"), $("#archive-year")].forEach((select) => {
    if (!select) return;
    const current = Number(select.value || years[0]);
    select.innerHTML = years.map((year) => `<option value="${year}">${year}</option>`).join("");
    if (years.includes(current)) select.value = String(current);
  });
}
function downloadInvoiceArchive(year) {
  const selected = Number(year || $("#invoice-archive-year")?.value || $("#archive-year")?.value || new Date().getFullYear());
  window.location.assign(invoiceArchiveUrl(selected));
}
function activateSettingsPanel(name) {
  // 'access' is the users-and-access screen; applyAccessRole decides whether its
  // tab is offered at all, but the panel has to be selectable once it is.
  const allowed = ['general', 'documents', 'backup', 'system', 'access'];
  const panel = allowed.includes(name) ? name : 'general';
  try { sessionStorage.setItem(LTC_SETTINGS_PANEL_STORAGE_KEY, panel); } catch (_) {}
  $$('[data-settings-panel]').forEach((el) => { el.hidden = el.dataset.settingsPanel !== panel; });
  $$('[data-settings-target]').forEach((button) => button.classList.toggle('active', button.dataset.settingsTarget === panel));
  if (panel === 'backup') void loadBackup().catch(() => null);
  // The backup panel saves itself; the company "Save settings" button has nothing to do there.
  const globalSaveActions = $('#settings-save-actions');
  if (globalSaveActions) globalSaveActions.hidden = ['backup', 'access'].includes(panel);
  const layout = $('#settings-form');
  if (layout) layout.classList.toggle('settings-layout--documents', panel === 'documents');
  syncSettingsRequired();
}

function renderTermsDocument() {
  const name = String(companySettings?.terms_pdf_name || "");
  const hasText = String(companySettings?.terms_text || "").trim() !== "";
  const label = $("#terms-file-name");
  const remove = $("#terms-remove");
  const preview = $("#preview-terms");
  if (label) {
    label.textContent = name
      ? localeText(`Uploaded: ${name}`, `Uploadet: ${name}`)
      : localeText(
          "No PDF uploaded - the text above is used.",
          "Ingen PDF uploadet - teksten ovenfor bruges.",
        );
  }
  if (remove) remove.hidden = name === "";
  if (preview) preview.hidden = name === "" && !hasText;
}

/*
 * The upload endpoint and the settings PATCH both rewrite the whole settings
 * option server-side, so one in flight while the other lands would revert it.
 * They are held apart here rather than merged: the file cannot travel in the
 * settings JSON, and the settings form may be holding unsaved edits that a
 * reload after an upload would throw away.
 */
let termsBusy = false;

function setTermsBusy(busy) {
  termsBusy = busy;
  const upload = $("#terms-upload");
  const remove = $("#terms-remove");
  if (upload) upload.disabled = busy;
  if (remove) remove.disabled = busy;
  $("#settings-form")
    ?.querySelectorAll('button[type="submit"]')
    .forEach((button) => {
      button.disabled = busy;
    });
}

// Only the one field is updated afterwards, never reloaded from the server:
// the settings form around it may be holding unsaved edits, and reloading would
// throw them away - including the terms text the user just typed.
async function uploadTermsDocument(file) {
  if (!file || termsBusy) return;
  const body = new FormData();
  body.append("file", file);
  setTermsBusy(true);
  try {
    const data = await request("/settings/terms-document", {
      method: "POST",
      body,
      successMessage: localeText(
        "The terms of trade were uploaded.",
        "Handelsbetingelserne blev uploadet.",
      ),
    });
    // Only on a name we actually got back: a 2xx without one would otherwise
    // blank a file that is in fact stored.
    const name = String(data?.terms_document?.name || "");
    if (name !== "") {
      companySettings.terms_pdf_name = name;
      renderTermsDocument();
    }
  } finally {
    setTermsBusy(false);
  }
}

async function removeTermsDocument() {
  if (termsBusy) return;
  setTermsBusy(true);
  try {
    await request("/settings/terms-document", {
      method: "DELETE",
      successMessage: localeText("The PDF was removed.", "PDF'en blev fjernet."),
    });
    companySettings.terms_pdf_name = "";
    renderTermsDocument();
  } finally {
    setTermsBusy(false);
  }
}

function initTermsDocument() {
  $("#terms-upload")?.addEventListener("click", () => {
    if (termsBusy) return;
    $("#terms-file")?.click();
  });
  $("#terms-file")?.addEventListener("change", (event) => {
    const input = event.target;
    const file = input.files?.[0];
    // Cleared first: picking the same file twice must fire change again.
    input.value = "";
    void uploadTermsDocument(file).catch(() => {
      /* request() already showed the failure. */
    });
  });
  $("#terms-remove")?.addEventListener("click", () => {
    void removeTermsDocument().catch(() => {
      /* request() already showed the failure. */
    });
  });
  $("#preview-terms")?.addEventListener("click", () => {
    window.open(TERMS_PREVIEW_URL, "_blank", "noopener");
  });
}

async function loadSettings() {
  try {
    const data = await request("/settings");
    companySettings = data.settings || {};
    if (Array.isArray(data.available_responsible_users)) {
      jobUsers = data.available_responsible_users;
    }
    fillSettingsForm(companySettings);
    renderTermsDocument();
    renderSettingsStatus(data);
    renderSettingsPreview();
    populateArchiveYears();
    activateSettingsPanel(storedSettingsPanel());
    void loadPriceCatalogAdmin().catch(() => null);
    void loadQuoteTemplateAdmin().catch(() => null);
    return data;
  } catch (exception) {
    const error = $("#settings-error");
    if (error) {
      error.textContent =
        exception.message || "The settings could not be loaded.";
      error.hidden = false;
    }
    return {};
  }
}

function fillSettingsForm(settings) {
  const form = $("#settings-form");
  if (!form) return;
  /*
   * "CVR" is a Danish word on an English screen. The economic profile has
   * always known what the tax identifier is called here - the invoice PDF
   * prints it from the same value - so the field that asks for it uses the
   * same word instead of a second, hard-coded one.
   */
  form.querySelectorAll("[data-tax-id-label]").forEach((label) => {
    label.textContent = taxIdLabel();
  });
  fillCountrySelects(form);
  const defaultResponsible = form.elements.namedItem("default_responsible_user_id");
  if (defaultResponsible) {
    const selected = Number(settings?.default_responsible_user_id || 0);
    defaultResponsible.innerHTML =
      `<option value="0">${escapeHtml(localeText("Automatic fallback", "Automatisk fallback"))}</option>` +
      jobUsers
        .map(
          (user) =>
            `<option value="${Number(user.id)}">${escapeHtml(user.name || `User ${user.id}`)}</option>`,
        )
        .join("");
    defaultResponsible.value = String(selected);
  }
  Object.entries(settings || {}).forEach(([name, value]) => {
    const field = form.elements.namedItem(name);
    if (!field) return;
    if (field.type === "checkbox") field.checked = String(value) === "1";
    else if (field.type === "color") {
      /*
       * A colour input rejects anything that is not a six-digit hex and falls
       * back to black, so an empty or malformed setting would show as a black
       * swatch - indistinguishable from someone having chosen black.
       */
      const hex = String(value ?? "").trim();
      if (/^#[0-9a-fA-F]{6}$/.test(hex)) field.value = hex;
    } else field.value = value ?? "";
  });
  bindBrandColorLink();
  syncBrandColorLink();
}

function renderSettingsStatus(data = {}) {
  $("#settings-plugin-version").textContent = data.plugin_version || "—";
  $("#settings-db-version").textContent = data.database_version || "—";
  const invoiceMissing = Array.isArray(data.missing_for_invoice)
    ? data.missing_for_invoice
    : [];
  const sendingMissing = Array.isArray(data.missing_for_sending)
    ? data.missing_for_sending
    : [];
  const invoiceStatus = $("#settings-invoice-readiness");
  const sendStatus = $("#settings-send-readiness");
  invoiceStatus.textContent = invoiceMissing.length
    ? `Missing ${invoiceMissing.join(", ")}`
    : "Ready";
  sendStatus.textContent = sendingMissing.length
    ? `Missing ${sendingMissing.join(", ")}`
    : "Ready";
  invoiceStatus.className = invoiceMissing.length
    ? "readiness-bad"
    : "readiness-good";
  sendStatus.className = sendingMissing.length
    ? "readiness-bad"
    : "readiness-good";
}

/* ---- Document preview (settings sample + live invoice) ------------------
 * One renderer, two callers: the Settings side panel shows a sample invoice
 * with the saved branding, and the invoice dialog shows the invoice being
 * edited. The markup mirrors InvoicePdfService so what you see here is what
 * the PDF prints.
 */

// The document preview must speak the same language as the PDF, which follows
// the company's economic/document locale - not the user's interface language.
const documentText = (english, danish) => (businessIsDanish ? danish : english);
const documentDateLocale = () =>
  businessIsDanish ? "da-DK" : String(config.economic?.dateLocale || "en-GB");

function previewColor(value, fallback) {
  return /^#[0-9a-f]{6}$/i.test(String(value || "")) ? String(value) : fallback;
}

function previewDate(value) {
  const raw = String(value || "").slice(0, 10);
  if (!/^\d{4}-\d{2}-\d{2}$/.test(raw)) return raw;
  const date = new Date(`${raw}T00:00:00`);
  return Number.isNaN(date.getTime())
    ? raw
    : new Intl.DateTimeFormat(documentDateLocale(), {
        day: "2-digit",
        month: "short",
        year: "numeric",
      }).format(date);
}

function previewDateOffset(days) {
  const date = new Date();
  date.setDate(date.getDate() + days);
  return `${date.getFullYear()}-${String(date.getMonth() + 1).padStart(2, "0")}-${String(date.getDate()).padStart(2, "0")}`;
}

/** Branding and sender details, optionally including unsaved settings edits. */
function previewCompany(useSettingsForm = false) {
  const saved = companySettings || {};
  let values = saved;
  if (useSettingsForm) {
    const form = $("#settings-form");
    if (form) values = { ...saved, ...Object.fromEntries(new FormData(form)) };
  }
  const legalName = String(values.legal_name || "").trim();
  const displayName = String(values.display_name || "").trim();
  return {
    displayName: displayName || legalName,
    legalName: legalName || displayName,
    logoUrl: String(values.logo_url || "").trim(),
    address: String(values.address || "").trim(),
    email: String(values.email || "").trim(),
    phone: String(values.phone || values.Phone || "").trim(),
    taxId: String(values.cvr || "").trim(),
    taxLabel: String(config.economic?.taxIdLabel || "Tax ID"),
    paymentText: String(values.payment_text || "").trim(),
    // Supplied by a payment add-on through the server config, not by this form.
    paymentQrUrl: String(config.paymentQr?.url || "").trim(),
    paymentQrLabel: String(config.paymentQr?.label || "").trim(),
    paymentTerms: String(values.payment_terms || "8"),
    primary: previewColor(values.primary_color, "#14243a"),
    accent: previewColor(values.accent_color, "#d99b45"),
  };
}

/** Same wording as the PDF's payment-terms row; empty when set by hand. */
function paymentTermsLabel(terms) {
  const value = String(terms || "");
  if (value === "" || value === "custom") return "";
  if (value === "cash") return documentText("Net cash", "Nettokontant");
  const days = Number(value);
  if (!Number.isFinite(days) || days <= 0) return "";
  return documentText(`Net ${days} days`, `Netto ${days} dage`);
}

function documentPreviewMarkup(doc) {
  const company = doc.company;
  const block = (text) =>
    String(text || "")
      .split(/\r?\n/)
      .filter((part) => part.trim() !== "")
      .map((part) => `<span>${escapeHtml(part)}</span>`)
      .join("");
  const details = [
    [doc.numberLabel, doc.number],
    [documentText("Invoice date", "Fakturadato"), previewDate(doc.invoiceDate)],
    [documentText("Due date", "Forfaldsdato"), previewDate(doc.dueDate)],
    [documentText("Currency", "Valuta"), doc.currency],
  ];
  const termsLabel = paymentTermsLabel(doc.paymentTerms);
  if (termsLabel !== "") {
    details.push([documentText("Terms", "Betalingsbetingelser"), termsLabel]);
  }
  const eInvoice = doc.eInvoice || {};
  if (eInvoice.enabled) {
    if (eInvoice.ean) details.push(["EAN/GLN", eInvoice.ean]);
    details.push([documentText("Customer reference", "Kundereference"), eInvoice.attPerson || doc.customerName || ""]);
    if (eInvoice.orderReference) {
      details.push([documentText("Buyer order no.", "Købers ordrenr."), eInvoice.orderReference]);
    }
  }
  const lines = doc.lines.length
    ? doc.lines
    : [
        {
          description: documentText("No lines yet", "Ingen linjer endnu"),
          quantity: "",
          unit: "",
          unitPriceMinor: null,
          vatRate: null,
          totalMinor: null,
        },
      ];
  const footer = [
    company.legalName,
    company.taxId ? `${company.taxLabel} ${company.taxId}` : "",
    company.email,
    company.phone,
  ].filter(Boolean);
  return `
    <div class="doc-bar" style="background:${company.primary}"></div>
    <div class="doc-head">
      <div class="doc-issuer">${
        company.logoUrl
          ? '<img class="doc-logo" alt="">'
          : `<strong>${escapeHtml(company.displayName || documentText("Your company", "Din virksomhed"))}</strong>`
      }</div>
      <div class="doc-title"><b style="color:${company.primary}">${escapeHtml(doc.title)}</b><span>${escapeHtml(doc.number)}</span></div>
    </div>
    ${doc.draft ? `<div class="doc-draft" style="background:${company.accent}">${escapeHtml(documentText("DRAFT", "KLADDE"))}</div>` : ""}
    <div class="doc-rule" style="background:${company.primary}"></div>
    <div class="doc-columns">
      <div class="doc-party">
        <small>${escapeHtml(doc.billToLabel)}</small>
        <strong>${escapeHtml(doc.customerName || "—")}</strong>
        ${block(doc.customerAddress)}
        ${doc.customerEmail ? `<span>${escapeHtml(doc.customerEmail)}</span>` : ""}
      </div>
      <div class="doc-party">
        <small>${escapeHtml(doc.detailsLabel)}</small>
        <dl class="doc-details">${details
          .map(
            ([label, value]) =>
              `<div><dt>${escapeHtml(label)}</dt><dd>${escapeHtml(value || "—")}</dd></div>`,
          )
          .join("")}</dl>
        ${
          company.address
            ? `<small class="doc-from">${escapeHtml(documentText("FROM", "FRA"))}</small><strong>${escapeHtml(company.legalName)}</strong>${block(company.address)}`
            : ""
        }
      </div>
    </div>
    <table class="doc-lines">
      <thead><tr>
        <th>${escapeHtml(documentText("Description", "Beskrivelse"))}</th>
        <th class="num">${escapeHtml(documentText("Quantity", "Antal"))}</th>
        <th class="num col-price">${escapeHtml(documentText("Unit price", "Enhedspris"))}</th>
        <th class="num col-vat">${escapeHtml(documentText("VAT", "Moms"))}</th>
        <th class="num">${escapeHtml(documentText("Amount", "Beløb"))}</th>
      </tr></thead>
      <tbody>${lines
        .map((line) =>
          String(line.type || "item") === "text"
            ? `<tr class="doc-text-line"><td colspan="5">${escapeHtml(line.description || "")}</td></tr>`
            : `<tr>
        <td>${escapeHtml(line.description || "—")}</td>
        <td class="num">${escapeHtml(`${line.quantity || ""} ${documentUnitLabel(line.unit)}`.trim())}</td>
        <td class="num col-price">${line.unitPriceMinor === null ? "" : escapeHtml(formatMoney(line.unitPriceMinor))}</td>
        <td class="num col-vat">${line.vatRate === null ? "" : escapeHtml(`${line.vatRate} %`)}</td>
        <td class="num strong">${line.totalMinor === null ? "" : escapeHtml(formatMoney(line.totalMinor))}</td>
      </tr>`,
        )
        .join("")}</tbody>
    </table>
    <dl class="doc-totals">
      <div><dt>${escapeHtml(documentText("Subtotal", "Ekskl. moms"))}</dt><dd>${escapeHtml(formatMoney(doc.subtotalMinor))}</dd></div>
      <div><dt>${escapeHtml(documentText("VAT", "Moms"))}</dt><dd>${escapeHtml(formatMoney(doc.vatMinor))}</dd></div>
      <div class="doc-grand"><dt>${escapeHtml(documentText("Total", "I alt"))}</dt><dd>${escapeHtml(formatMoney(doc.totalMinor))}</dd></div>
    </dl>
    ${doc.note ? `<div class="doc-note"><small>${escapeHtml(documentText("NOTE", "BEMÆRKNING"))}</small>${block(doc.note)}</div>` : ""}
    ${
      company.paymentText || company.paymentQrUrl
        ? `<div class="doc-payment doc-payment-footer${company.paymentQrUrl ? " has-qr" : ""}" style="border-left-color:${company.accent}">` +
          `<div class="doc-payment-text"><strong>${escapeHtml(documentText("Payment", "Betaling"))}</strong>${block(company.paymentText)}` +
          (company.paymentQrUrl
            ? `<span>${escapeHtml(
                doc.paymentNumber
                  ? documentText("Scan the code and state invoice no. ", "Scan koden og angiv fakturanr. ") + doc.paymentNumber
                  : documentText("Scan the code to pay.", "Scan koden for at betale."),
              )}</span>`
            : "") +
          `</div>` +
          (company.paymentQrUrl
            ? `<figure class="doc-payment-qr"><img src="${escapeHtml(company.paymentQrUrl)}" alt=""><figcaption>${escapeHtml(company.paymentQrLabel)}</figcaption></figure>`
            : "") +
          `</div>`
        : ""
    }
    ${footer.length ? `<div class="doc-foot">${escapeHtml(footer.join(" · "))}</div>` : ""}`;
}

/**
 * The preview draws its branding from the company settings, which are only
 * fetched when the Settings view is opened. Pull them in once on demand so an
 * invoice opened straight after a page reload is not previewed unbranded.
 */
let previewSettingsRequested = false;
function ensurePreviewSettings(afterLoad) {
  if (previewSettingsRequested || Object.keys(companySettings || {}).length) {
    return;
  }
  previewSettingsRequested = true;
  void ensureViewLoaded("settings", loadSettings)
    .then(() => afterLoad())
    .catch(() => {});
}

function paintDocumentPreview(target, doc) {
  if (!target) return;
  target.innerHTML = documentPreviewMarkup(doc);
  const qr = target.querySelector(".doc-payment-qr img");
  if (qr) {
    // A wrong or SVG address would otherwise show a broken-image icon here while
    // the PDF simply leaves the code out - the preview has to tell the truth.
    qr.addEventListener("error", () => qr.closest(".doc-payment-qr")?.remove());
  }
  const logo = target.querySelector(".doc-logo");
  if (!logo) return;
  logo.addEventListener("error", () => {
    const fallback = document.createElement("strong");
    fallback.textContent =
      doc.company.displayName || documentText("Your company", "Din virksomhed");
    logo.replaceWith(fallback);
  });
  logo.src = doc.company.logoUrl;
}

/** Sample invoice on the Settings page, live against the branding fields. */
function renderSettingsPreview() {
  const target = $("#settings-preview-paper");
  if (!target) return;
  const company = previewCompany(true);
  const vatRate = Number(config.economic?.defaultVatRate ?? 0);
  const lines = [
    {
      description: documentText(
        "Advice and preparation of the application",
        "Rådgivning og udarbejdelse af ansøgning",
      ),
      quantity: "6",
      unit: documentText("hours", "timer"),
      unitPriceMinor: 95000,
      vatRate,
    },
    {
      description: documentText(
        "Drawings and documentation",
        "Tegninger og dokumentation",
      ),
      quantity: "1",
      unit: documentText("pcs", "stk"),
      unitPriceMinor: 240000,
      vatRate,
    },
  ].map((line) => {
    const subtotalMinor = Math.round(
      parseQuantity(line.quantity) * line.unitPriceMinor,
    );
    const vatMinor = Math.round((subtotalMinor * line.vatRate) / 100);
    return { ...line, subtotalMinor, totalMinor: subtotalMinor + vatMinor };
  });
  const subtotalMinor = lines.reduce((sum, line) => sum + line.subtotalMinor, 0);
  const totalMinor = lines.reduce((sum, line) => sum + line.totalMinor, 0);
  paintDocumentPreview(target, {
    company,
    title: documentText("INVOICE", "FAKTURA"),
    number: documentText("Draft", "Kladde"),
    paymentNumber: "",
    numberLabel: documentText("Invoice no.", "Fakturanr."),
    billToLabel: documentText("BILL TO", "FAKTURERES TIL"),
    detailsLabel: documentText("INVOICE DETAILS", "FAKTURADETALJER"),
    draft: true,
    customerName: documentText("Sample Customer Ltd.", "Eksempel Kunde ApS"),
    customerAddress: documentText(
      "Sample Street 1\n1000 Sample City",
      "Eksempelvej 1\n1000 Eksempelby",
    ),
    customerEmail: "",
    invoiceDate: previewDateOffset(0),
    dueDate: previewDateOffset(14),
    currency: String(config.economic?.currency || "EUR"),
    paymentTerms: company.paymentTerms,
    lines,
    subtotalMinor,
    vatMinor: totalMinor - subtotalMinor,
    totalMinor,
    note: "",
  });
}

/** Reads the invoice line rows once, for both the totals and the preview. */
function invoiceLineFigures() {
  const lines = [...document.querySelectorAll("#invoice-lines .invoice-line")].map(
    (row) => {
      const description = row.querySelector('[data-field="description"]').value.trim();
      if (row.dataset.lineType === "text") {
        return {
          row,
          type: "text",
          description,
          quantity: "",
          unit: "",
          unitPriceMinor: null,
          vatRate: null,
          subtotalMinor: 0,
          totalMinor: 0,
        };
      }
      const quantity = row.querySelector('[data-field="quantity"]').value.trim();
      const unitSelect = row.querySelector('[data-field="unit"]');
      const parsedQuantity = parseQuantity(quantity);
      const unitPriceMinor = parseMoneyToMinor(row.querySelector('[data-field="unit_price"]').value);
      const vatRate = Number(row.querySelector('[data-field="vat_rate"]').value || 0);
      const subtotalMinor =
        Number.isFinite(parsedQuantity) && Number.isFinite(unitPriceMinor)
          ? Math.round(parsedQuantity * unitPriceMinor)
          : 0;
      return {
        row,
        type: "item",
        description,
        quantity,
        unit: unitSelect?.value || "",
        unitPriceMinor: Number.isFinite(unitPriceMinor) ? unitPriceMinor : 0,
        vatRate,
        subtotalMinor,
        totalMinor: subtotalMinor + Math.round((subtotalMinor * vatRate) / 100),
      };
    },
  );
  const subtotalMinor = lines.reduce((sum, line) => sum + line.subtotalMinor, 0);
  const totalMinor = lines.reduce((sum, line) => sum + line.totalMinor, 0);
  return {
    lines,
    subtotalMinor,
    vatMinor: totalMinor - subtotalMinor,
    totalMinor,
  };
}

function recalculateInvoiceTotals() {
  const figures = invoiceLineFigures();
  figures.lines.forEach((line) => {
    const total = line.row.querySelector(".line-total");
    if (total) total.textContent = formatMoney(line.totalMinor);
  });
  $("#invoice-subtotal").textContent = formatMoney(figures.subtotalMinor);
  $("#invoice-vat").textContent = formatMoney(figures.vatMinor);
  $("#invoice-total").textContent = formatMoney(figures.totalMinor);
  renderInvoicePreview(figures);
}

/** Live preview of the invoice in the dialog, including unsaved edits. */
function renderInvoicePreview(figures = null) {
  const target = $("#invoice-preview-paper");
  const form = $("#invoice-form");
  if (!target || !form || form.hidden || invoicePreviewCollapsed) return;
  ensurePreviewSettings(() => renderInvoicePreview());
  const data = figures || invoiceLineFigures();
  // FormData skips disabled controls, and the whole form is disabled once an
  // invoice leaves draft - read the elements directly instead.
  const field = (name) => String(form.elements[name]?.value ?? "");
  const number = String(activeInvoice?.invoice_number || "").trim();
  paintDocumentPreview(target, {
    company: previewCompany(false),
    title: documentText("INVOICE", "FAKTURA"),
    number: number || documentText("Draft", "Kladde"),
    // The real number, empty on a draft - the PDF words the payment line
    // differently when there is nothing to quote back.
    paymentNumber: number,
    numberLabel: documentText("Invoice no.", "Fakturanr."),
    billToLabel: documentText("BILL TO", "FAKTURERES TIL"),
    detailsLabel: documentText("INVOICE DETAILS", "FAKTURADETALJER"),
    draft: String(activeInvoice?.status || "draft") === "draft",
    customerName: field("customer_name"),
    // Mirrors the PDF: attention line, address, then the customer's VAT number.
    customerAddress: [
      // The live field, not the saved snapshot: every other line in this
      // preview follows what is typed, and an att. that only appeared after a
      // save would read as a field that does not work.
      (field("contact_person") || activeInvoice?.customer?.contact_person || "").trim()
        ? `${documentText("Att.", "Att.")} ${(field("contact_person") || activeInvoice?.customer?.contact_person || "").trim()}`
        : "",
      composeAddressPreview(form),
      activeInvoice?.customer?.cvr
        ? `${config.taxIdLabel || documentText("VAT", "CVR")} ${activeInvoice.customer.cvr}`
        : "",
    ]
      .filter(Boolean)
      .join("\n"),
    customerEmail: field("customer_email"),
    invoiceDate: field("invoice_date"),
    dueDate: field("due_date"),
    currency: String(
      activeInvoice?.currency || config.economic?.currency || "EUR",
    ),
    paymentTerms: String(form.elements.payment_terms?.value || ""),
    eInvoice: {
      enabled: Boolean(form.elements.e_invoice_enabled?.checked),
      ean: String(form.elements.e_invoice_ean?.value || "").replace(/\D+/g, ""),
      attPerson: field("customer_name"),
      orderReference: String(form.elements.e_invoice_order_reference?.value || "").trim(),
    },
    lines: data.lines,
    subtotalMinor: data.subtotalMinor,
    vatMinor: data.vatMinor,
    totalMinor: data.totalMinor,
    note: field("note"),
  });
  fitDocumentPreview($("#invoice-preview-frame"));
  // A repaint while the full-size copy is open must reach the copy too.
  if ($("#doc-preview-dialog")?.open) paintDocumentPreviewCopy(target);
}

/**
 * Fits the invoice preview without deforming it.
 *
 * The paper keeps its natural 760px width - the width the columns and the line
 * table are designed for - and the whole thing is scaled down to the space that
 * is actually available. Letting the paper itself shrink squeezes the layout;
 * scaling makes it a smaller page, exactly like a PDF thumbnail.
 */
const DOC_PREVIEW_WIDTH = 760;
let documentPreviewObserver = null;

function observeDocumentPreview(frame, paper) {
  if (documentPreviewObserver || typeof ResizeObserver !== "function") return;
  // Setting the frame's height never resizes the paper, so this cannot loop.
  documentPreviewObserver = new ResizeObserver(() => fitDocumentPreview(frame));
  documentPreviewObserver.observe(paper);
}

function fitDocumentPreview(frame) {
  const paper = frame?.querySelector(".doc-preview");
  if (!paper) return;
  // The logo has no intrinsic size until it decodes, and the error fallback
  // swaps it for text later still, so the paper can grow after the first fit.
  // Watching it keeps the frame's height honest instead of clipping the footer.
  observeDocumentPreview(frame, paper);
  const available = frame.clientWidth;
  if (!available) return;
  const scale = Math.min(1, available / DOC_PREVIEW_WIDTH);
  if (scale >= 1) {
    paper.style.transform = "";
    frame.style.height = "";
    return;
  }
  paper.style.transform = `scale(${scale})`;
  // offsetHeight is the untransformed height, so the frame has to be told how
  // tall the scaled paper actually is or it keeps the full-size gap.
  frame.style.height = `${Math.ceil(paper.offsetHeight * scale)}px`;
}

// The preview is already painted with the brand colours inline, so a copy of the
// markup is the whole document at full size.
function paintDocumentPreviewCopy(source) {
  const target = $("#doc-preview-dialog-paper");
  if (!target || !source) return;
  target.innerHTML = source.innerHTML;
}

function openDocumentPreviewDialog(source) {
  const dialog = $("#doc-preview-dialog");
  if (!dialog || !source || !source.innerHTML.trim()) return;
  paintDocumentPreviewCopy(source);
  if (!dialog.open) dialog.showModal();
}

const invoicePreviewFrame = $("#invoice-preview-frame");
invoicePreviewFrame?.addEventListener("click", () =>
  openDocumentPreviewDialog($("#invoice-preview-paper")),
);
// The frame is a div, so it needs the keyboard behaviour a button would have.
invoicePreviewFrame?.addEventListener("keydown", (event) => {
  if (event.key !== "Enter" && event.key !== " ") return;
  event.preventDefault();
  openDocumentPreviewDialog($("#invoice-preview-paper"));
});
$("#close-doc-preview")?.addEventListener("click", () => $("#doc-preview-dialog").close());
$("#doc-preview-dialog")?.addEventListener("close", () => {
  const target = $("#doc-preview-dialog-paper");
  if (target) target.innerHTML = "";
  // Without this the keyboard lands on <body>, outside the invoice form.
  invoicePreviewFrame?.focus();
});
window.addEventListener("resize", () => fitDocumentPreview($("#invoice-preview-frame")));

async function saveSettings(form) {
  // A terms upload in flight is about to rewrite the same option; saving on top
  // of it would revert whichever landed first.
  if (termsBusy) return;
  const raw = Object.fromEntries(new FormData(form));
  const previousLocale = companySettings.locale || "en_US";
  const status = $("#settings-save-status");
  const error = $("#settings-error");
  const submit = form.querySelector('button[type="submit"]');
  error.hidden = true;
  submit.disabled = true;
  status.textContent = "Saving…";
  try {
    const data = await request("/settings", {
      method: "PATCH",
      body: JSON.stringify(raw),
    });
    companySettings = data.settings || {};
    refreshCountrySelects();
    fillSettingsForm(companySettings);
    renderTermsDocument();
    renderSettingsStatus(data);
    renderSettingsPreview();
    document.body.style.setProperty(
      "--brand",
      companySettings.primary_color || "#14243a",
    );
    document.body.style.setProperty(
      "--accent",
      companySettings.accent_color || "#d99b45",
    );
    status.textContent = "Settings gemt";
    if ((companySettings.locale || "en_US") !== previousLocale) {
      window.location.reload();
      return;
    }
  } catch (exception) {
    status.textContent = "";
    error.textContent = exception.message;
    error.hidden = false;
  } finally {
    submit.disabled = false;
  }
}

function renderStats(serverStats = {}, expectedTotal = leads.length) {
  const fallbackCounts = {
    new: 0,
    awaiting_customer: 0,
    quote_sent: 0,
    won: 0,
  };
  leads.forEach((lead) => {
    const status = normalizeStatus(lead.status) || "new";
    if (Object.prototype.hasOwnProperty.call(fallbackCounts, status))
      fallbackCounts[status] += 1;
  });
  const serverTotal = Object.entries(serverStats)
    /*
     * Beloeb taelles ikke med i totalen.
     *
     * Summen her er en kontrol: giver serverens taellere det samme antal
     * som listen, daekker de alle henvendelser og kan bruges. Et beloeb i
     * den sum ville goere dem uenige hver eneste gang.
     */
    .filter(([key]) => !key.endsWith("_minor"))
    .reduce((sum, [, value]) => sum + (Number(value) || 0), 0);
  const useServerStats = serverTotal === expectedTotal;
  const count = (status) =>
    useServerStats
      ? Number(serverStats[status] || 0)
      : Number(fallbackCounts[status] || 0);
  /*
   * Taellerne daekker alle henvendelser, ogsaa dem listen ikke viser: de
   * kommer fra serveren, naar den og skaermen er enige om totalen, og ellers
   * fra det indlaeste. Filteret paa siden aendrer dem ikke - det skal staa i
   * modalen, for ellers laeses de som "det jeg kan se".
   */
  const kilde = useServerStats
    ? localeText("Counted on every enquiry", "Talt på alle henvendelser")
    : localeText("Counted on the loaded enquiries", "Talt på de indlæste henvendelser");
  const kort = (label, status) => {
    const value = count(status);
    const rows = leads.filter((lead) => (normalizeStatus(lead.status) || "new") === status).map(leadStatRow);
    return {
      label,
      value,
      detail: {
        eyebrow: localeText("Enquiries", "Henvendelser"),
        label,
        value: String(value),
        note: statRowsNote(kilde, value, rows),
        rows,
        emptyText: localeText("No enquiry has this status.", "Ingen henvendelse har denne status."),
      },
    };
  };
  /*
   * Hvad de sendte tilbud er anslaaet til.
   *
   * Taelleren ved siden af siger hvor mange der er ude; den siger ikke om det
   * er ti smaa eller ti store. Beloebet kommer fra serveren, der kan laegge
   * alle sammen - ogsaa dem listen ikke naaede at hente - og ellers fra de
   * indlaeste, praecis som taellerne. Raekkerne baerer hver sit beloeb, saa
   * modalen selv kan sige fra, hvis de ikke giver tallet.
   */
  const tilbudsRaekker = leads
    .filter((lead) => (normalizeStatus(lead.status) || "new") === "quote_sent")
    .map((lead) => ({
      ...leadStatRow(lead),
      /*
       * Et tomt estimat er ikke nul kroner.
       *
       * "0,00 kr." laeses som en sag, der ikke er noget vaerd. Det, der er
       * sket, er at ingen har sat et tal: prisen blev givet som et spaend,
       * eller den staar kun i brevet til kunden. Summen oeverst er uberoert
       * - nul lagt til er stadig nul - men raekken siger nu hvad der mangler.
       */
      value:
        Number(lead.estimated_value_minor || 0) > 0
          ? formatMoney(Number(lead.estimated_value_minor || 0))
          : localeText("Not set", "Ikke sat"),
      minor: Number(lead.estimated_value_minor || 0),
    }));
  const tilbudsVaerdi = useServerStats
    ? Number(serverStats.quote_sent_value_minor || 0)
    : tilbudsRaekker.reduce((sum, row) => sum + row.minor, 0);
  const vaerdiLabel = localeText("Estimated quote value", "Estimeret tilbudsv\u00e6rdi");
  renderStatCards("#stats", "leads", [
    kort("New", "new"),
    kort("Awaiting customer", "awaiting_customer"),
    kort("Quote sent", "quote_sent"),
    {
      label: vaerdiLabel,
      value: formatMoney(tilbudsVaerdi),
      detail: {
        eyebrow: localeText("Enquiries", "Henvendelser"),
        label: vaerdiLabel,
        value: formatMoney(tilbudsVaerdi),
        note: statRowsNote(kilde, tilbudsRaekker.length, tilbudsRaekker),
        totalMinor: tilbudsVaerdi,
        rows: tilbudsRaekker,
        emptyText: localeText(
          "No quote is out.",
          "Der er ingen tilbud ude.",
        ),
      },
    },
    kort("Won", "won"),
  ]);
}

/*
 * What the tax identifier is called here.
 *
 * It belongs to the economic profile, not to the interface language: a Danish
 * company with the app in English still has a CVR number, and the invoice PDF
 * prints it that way. The value sits under config.economic - reading it from
 * the top level, as the first attempt did, quietly fell back to the language
 * instead, which happened to look right in both of the obvious cases and would
 * have been wrong in every mixed one.
 */
function taxIdLabel() {
  if (typeof config === "undefined" || !config) return localeText("Tax ID", "CVR");
  const fromProfile = String(config.economic?.taxIdLabel || config.taxIdLabel || "").trim();
  return fromProfile || localeText("Tax ID", "CVR");
}

/*
 * Required travels with the panel you can see.
 *
 * The settings screen is one form with several tabs. Native validation does not
 * care that a field is on a tab you are not looking at: one empty required
 * textarea on the invoice tab - payment details, empty on every new
 * installation - stopped Save on the company tab from doing anything at all.
 * The browser refused to submit, tried to put the cursor in a hidden field,
 * could not, and said so only in the console:
 *
 *   An invalid form control with name='payment_text' is not focusable.
 *
 * No submit event, no save, no message. And then finalising an invoice
 * complained that the company details were missing, because they never got
 * saved. Required is therefore applied to the visible panel only. The values on
 * the other panels still travel with the request, unchanged, and the server
 * remains the one that decides what an invoice needs.
 */
function syncSettingsRequired() {
  const form = document.getElementById("settings-form");
  if (!form) return;
  form.querySelectorAll("[data-settings-panel] [required]").forEach((field) => {
    field.dataset.requiredWhenVisible = "1";
  });
  form.querySelectorAll("[data-settings-panel] [data-required-when-visible]").forEach((field) => {
    const panel = field.closest("[data-settings-panel]");
    field.required = Boolean(panel) && !panel.hidden;
  });
}

/*
 * The company details an invoice cannot be finalised without.
 *
 * The server owns this rule - CompanySettings::missingForInvoice() - and still
 * does: it is what refuses the finalisation. This list exists so the app can
 * say it earlier and point at the field, instead of letting someone fill in a
 * whole invoice first and then meet a sentence naming settings they have to go
 * and find. Keep the two in step.
 */
const COMPANY_FIELDS_FOR_INVOICE = [
  { name: "legal_name", panel: "general", label: () => localeText("Legal company name", "Juridisk firmanavn") },
  { name: "cvr", panel: "general", label: () => taxIdLabel() },
  { name: "address", panel: "general", label: () => localeText("Company address", "Firmaadresse") },
  { name: "email", panel: "general", label: () => localeText("Email", "E-mail") },
  { name: "payment_text", panel: "documents", label: () => localeText("Payment details", "Betalingsoplysninger") },
];

function missingCompanyFieldsForInvoice() {
  return COMPANY_FIELDS_FOR_INVOICE.filter(
    (field) => String(companySettings?.[field.name] || "").trim() === "",
  );
}

/* Take the reader to the field itself, open the right tab on the way. */
function goToSettingsField(name, panel = "general") {
  const dialog = document.getElementById("invoice-dialog");
  if (dialog?.open) dialog.close();
  setView("settings");
  activateSettingsPanel(panel);
  const field = document.querySelector(`#settings-form [name="${name}"]`);
  if (!field) return;
  window.setTimeout(() => {
    field.scrollIntoView({ block: "center", behavior: "smooth" });
    try { field.focus({ preventScroll: true }); } catch (_) { field.focus(); }
    field.classList.add("is-flagged");
    window.setTimeout(() => field.classList.remove("is-flagged"), 2600);
  }, 60);
}

/*
 * Says what is missing, and offers to go there.
 *
 * Shown on a draft before anyone presses Finalise, and again if the server
 * refuses the finalisation for the same reason.
 */
function renderCompanyGapNotice() {
  const target = document.getElementById("invoice-error");
  if (!target) return false;
  const missing = missingCompanyFieldsForInvoice();
  if (missing.length === 0) return false;
  target.replaceChildren();
  const intro = document.createElement("p");
  intro.className = "invoice-gap-intro";
  intro.textContent = localeText(
    "The invoice cannot be finalised until the company details are complete:",
    "Fakturaen kan ikke færdiggøres, før firmaoplysningerne er udfyldt:",
  );
  target.appendChild(intro);
  const actions = document.createElement("div");
  actions.className = "invoice-gap-actions";
  missing.forEach((field) => {
    const button = document.createElement("button");
    button.type = "button";
    button.className = "secondary compact";
    button.textContent = field.label();
    button.addEventListener("click", () => goToSettingsField(field.name, field.panel));
    actions.appendChild(button);
  });
  target.appendChild(actions);
  target.hidden = false;
  return true;
}

/*
 * The browser's own confirm() is a system box. It carries the hostname, it
 * cannot be styled, it stops the page dead, and on a phone it reads like a
 * warning from somewhere else entirely. Finalising an invoice is a decision
 * taken inside the app, so the app is where it is asked.
 *
 * Escape and the backdrop both mean no: returnValue stays empty, and a question
 * nobody answered must never be read as a yes.
 */
function confirmDialog({ title, message, confirmLabel, cancelLabel, tone = "primary" } = {}) {
  return new Promise((resolve) => {
    let dialog = document.getElementById("ltc-confirm-dialog");
    if (!dialog) {
      document.body.insertAdjacentHTML(
        "beforeend",
        '<dialog id="ltc-confirm-dialog" class="ltc-confirm-dialog" aria-labelledby="ltc-confirm-title">' +
          '<form method="dialog" class="ltc-confirm-body">' +
          '<h2 id="ltc-confirm-title"></h2>' +
          '<p class="ltc-confirm-message"></p>' +
          '<div class="ltc-confirm-actions">' +
          '<button type="submit" value="cancel" class="secondary" data-confirm-cancel></button>' +
          '<button type="submit" value="confirm" class="primary" data-confirm-ok></button>' +
          "</div></form></dialog>",
      );
      dialog = document.getElementById("ltc-confirm-dialog");
    }
    dialog.querySelector("#ltc-confirm-title").textContent = title || localeText("Confirm", "Bekræft");
    dialog.querySelector(".ltc-confirm-message").textContent = message || "";
    const ok = dialog.querySelector("[data-confirm-ok]");
    const cancel = dialog.querySelector("[data-confirm-cancel]");
    ok.textContent = confirmLabel || localeText("Continue", "Fortsæt");
    cancel.textContent = cancelLabel || localeText("Cancel", "Annullér");
    ok.classList.toggle("danger", tone === "danger");
    dialog.returnValue = "";
    /*
     * Do not wait for the close event alone.
     *
     * A dialog form closes the dialog by itself and sets returnValue, and the
     * close event is supposed to follow. Measured here, it does not always
     * arrive - the box shut, returnValue read "confirm", and no event came.
     * A promise that never settles would leave the button doing nothing at
     * all, which is worse than the system box it replaced. Whichever of the
     * three signals arrives first answers the question, and only once.
     */
    const form = dialog.querySelector("form");
    let settled = false;
    /*
     * The attribute is the truth. Events can be missed; "open" cannot: the
     * dialog carries it while it is up and loses it when it goes, whichever
     * way it was closed - button, Escape, or code elsewhere closing it.
     */
    const observer = new MutationObserver(() => {
      if (!dialog.open) finish(dialog.returnValue === "confirm");
    });
    const finish = (value) => {
      if (settled) return;
      settled = true;
      observer.disconnect();
      form.removeEventListener("submit", onSubmit);
      dialog.removeEventListener("cancel", onCancel);
      dialog.removeEventListener("close", onClose);
      resolve(value);
    };
    const onSubmit = (event) => finish((event.submitter?.value || dialog.returnValue) === "confirm");
    const onCancel = () => finish(false);
    const onClose = () => finish(dialog.returnValue === "confirm");
    form.addEventListener("submit", onSubmit);
    dialog.addEventListener("cancel", onCancel);
    dialog.addEventListener("close", onClose);
    dialog.showModal();
    observer.observe(dialog, { attributes: true, attributeFilter: ["open"] });
    cancel.focus();
  });
}

/*
 * A notification is about one thing, so it opens that thing.
 *
 * Sending the reader to a list was half an answer, and in practice less: the
 * list keeps whatever status filter was last used, so a notice about a sent
 * invoice could land on a list filtered to paid, where that invoice is not
 * shown at all. The record's own id travels with the notification and always
 * has; nothing used it. The global search already knows how to open each kind.
 */
async function openNotificationTarget(view, entityId) {
  if (!entityId) return;
  try {
    await openGlobalSearchResult(view, entityId);
  } catch (exception) {
    showToast(
      exception?.message || localeText("The record could not be opened.", "Posten kunne ikke åbnes."),
      "error",
    );
  }
}

function invoiceIsOverdue(invoice) {
  // Cancelled in full: there is nothing left to collect, so it is not
  // overdue either - and the counter must agree with the badge.
  if (invoice?.credited) return false;
  if (!invoice || invoice.is_credit_note || invoice.status !== "sent" || !invoice.due_date) return false;
  const due = new Date(`${String(invoice.due_date).slice(0, 10)}T23:59:59`);
  return !Number.isNaN(due.getTime()) && due.getTime() < Date.now();
}

function invoiceDisplayStatus(invoice) {
  if (invoice?.credited && !invoice?.is_credit_note) return "credited";
  return invoiceIsOverdue(invoice) ? "overdue" : String(invoice?.status || "draft");
}

function invoiceDisplayStatusLabel(invoice) {
  if (invoice?.is_credit_note) {
    return `${localeText("Credit note", "Kreditnota")} · ${labelForInvoiceStatus(invoice?.status)}`;
  }
  /*
   * Cancelled in full by a credit note. It reads as paid in the database
   * because nothing is outstanding on it - but nobody paid it, and calling it
   * paid puts money in the figures that was never received.
   */
  if (invoice?.credited) return localeText("Credited", "Krediteret");
  if (invoice?.partly_paid) {
    return invoiceIsOverdue(invoice)
      ? localeText("Partly paid · overdue", "Delvist betalt · over forfald")
      : localeText("Partly paid", "Delvist betalt");
  }
  return invoiceIsOverdue(invoice) ? localeText("Overdue", "Over forfald") : labelForInvoiceStatus(invoice?.status);
}

/**
 * What is still owed on an invoice, excluding VAT: part payments and credit
 * notes are already taken off outstanding_minor, and the VAT goes in
 * proportion. A credit note counts nothing here - its amount is already off
 * the invoice it belongs to.
 */
function outstandingExVat(invoice) {
  if (invoice?.is_credit_note) return 0;
  const subtotal = Number(invoice?.subtotal_minor || 0);
  const total = Number(invoice?.total_minor || 0);
  if (invoice?.outstanding_minor === undefined || total <= 0) return subtotal;
  return Math.round((Number(invoice.outstanding_minor) * subtotal) / total);
}

/** Whether the invoice is still owed: issued, and not yet paid. */
function invoiceIsOutstanding(invoice) {
  return ["finalized", "booked", "sent"].includes(String(invoice?.status || ""));
}

/**
 * The public ids of every document that a full credit cancels: the invoice and
 * the credit note that cancels it.
 *
 * Only the invoice carries the `credited` flag - a credit note keeps its own
 * status so it can still be found under "Færdiggjort" while it waits to be
 * sent. The amounts need the other half as well, though: leaving the invoice
 * out while its credit note stays in subtracts the amount once instead of
 * cancelling it, which is how a total that should not have moved fell by
 * exactly the credited amount.
 */
function cancelledInvoiceIds(list) {
  const credited = new Set(
    (list || []).filter((invoice) => invoice?.credited).map((invoice) => String(invoice.public_id || "")),
  );
  const cancelled = new Set(credited);
  for (const invoice of list || []) {
    if (!invoice?.is_credit_note) continue;
    if (credited.has(String(invoice.original_invoice_public_id || ""))) {
      cancelled.add(String(invoice.public_id || ""));
    }
  }
  return cancelled;
}

function renderInvoiceStats(stats = {}) {
  const overdue = invoices.filter(invoiceIsOverdue).length;
  const cancelled = cancelledInvoiceIds(invoices);
  const counts = (invoice) => !cancelled.has(String(invoice?.public_id || ""));
  /*
   * Hele fakturabogen, og det staar paa kortene.
   *
   * Taellerne kommer fra serveren, beloebene regnes her paa alt, der er
   * hentet - og /invoices henter alt, uden sidetal. Det betyder ogsaa, at en
   * kunde, der er holdt ude af tallene, er med her: fakturaen er udstedt og
   * bogfoert, og i fakturabogen findes den. Derfor staar Fakturaer med et
   * andet beloeb end Kunder, og derfor skal raekkerne i modalen vise hver
   * enkelt faktura - saa forskellen kan udpeges frem for at skulle gaettes.
   */
  const bogen = localeText("Every invoice in the book", "Alle fakturaer i bogen");
  const parMedUd = localeText(
    "A credited invoice and its credit note leave together",
    "En krediteret faktura og dens kreditnota går ud sammen",
  );
  const tael = (label, matches) => {
    const rows = invoices.filter(matches).map((invoice) => invoiceStatRow(invoice, null, ""));
    return {
      label,
      value: rows.length,
      detail: {
        eyebrow: localeText("Invoices", "Fakturaer"),
        label,
        value: String(rows.length),
        note: bogen,
        rows,
        emptyText: localeText("No invoice matches.", "Ingen faktura passer."),
      },
    };
  };
  /*
   * Taellerne paa kortene har hidtil staaet med serverens tal. De bliver
   * staaende: skulle serveren og det indlaeste vaere uenige, er det serveren,
   * der har set hele bogen. Raekkerne er det indlaeste, og er de to uenige,
   * siger noten det.
   */
  /*
   * Serveren lægger en krediteret faktura og en kreditnota i hver sin spand,
   * uden for statustallene: en faktura, der er annulleret i fuldt omfang,
   * læser som "betalt" uden at nogen har betalt, og en kreditnota er ikke
   * penge, nogen venter på. Rækkerne skal følge samme regel, ellers kan
   * modalen ikke nå kortets tal - "Sendt" stod med 2 og viste 7.
   */
  const egenStatus = (invoice) => !invoice?.credited && !invoice?.is_credit_note;
  const taelServer = (label, value, matches) => {
    const rows = invoices.filter(matches).map((invoice) => invoiceStatRow(invoice, null, ""));
    return {
      label,
      value,
      detail: {
        eyebrow: localeText("Invoices", "Fakturaer"),
        label,
        value: String(value),
        note: statRowsNote(bogen, value, rows),
        rows,
        emptyText: localeText("No invoice matches.", "Ingen faktura passer."),
      },
    };
  };
  const pengeKort = (label, matches, amount, note) => {
    const rows = byAmount(
      invoices.filter(matches).map((invoice) => invoiceStatRow(invoice, amount(invoice), "")),
    );
    const total = invoices.reduce((sum, invoice) => sum + (matches(invoice) ? amount(invoice) : 0), 0);
    return {
      label,
      value: formatMoney(total),
      detail: {
        eyebrow: localeText("Invoices", "Fakturaer"),
        label,
        value: formatMoney(total),
        note,
        rows,
        emptyText: localeText("There is nothing here.", "Der er ingenting her."),
      },
    };
  };
  const faktureretTekst = localeText("Total invoice amount (excl. VAT)", "Samlet fakturabeløb (ekskl. moms)");
  const udestaaendeTekst = localeText("Total outstanding (excl. VAT)", "Samlet udestående (ekskl. moms)");
  const betaltTekst = localeText("Total paid (excl. VAT)", "Samlet betalt (ekskl. moms)");
  renderStatCards("#invoice-stats", "invoices", [
    taelServer(localeText("Drafts", "Kladder"), Number(stats.draft || 0), (i) => egenStatus(i) && String(i.status || "") === "draft"),
    taelServer(
      localeText("Finalised", "Færdiggjort"),
      Number(stats.finalized || stats.booked || 0),
      (i) => egenStatus(i) && ["finalized", "booked"].includes(String(i.status || "")),
    ),
    taelServer(
      localeText("Sent", "Sendt"),
      Math.max(0, Number(stats.sent || 0) - overdue),
      (i) => egenStatus(i) && String(i.status || "") === "sent" && !invoiceIsOverdue(i),
    ),
    taelServer(localeText("Paid", "Betalt"), Number(stats.paid || 0), (i) => egenStatus(i) && String(i.status || "") === "paid"),
    tael(localeText("Overdue", "Over forfald"), invoiceIsOverdue),
    /*
     * Kreditnota-kortet er vaek. Krediteret bliver: den siger, at en faktura
     * er annulleret, og det er en tilstand, man handler paa. Kreditnotaen
     * selv er den anden halvdel af samme rettelse, og at taelle begge var at
     * skrive det samme to gange. Status-filteret har stadig begge - der er
     * det to forskellige lister, ikke to tal om det samme.
     */
    ...(Number(stats.credited || 0)
      ? [
          taelServer(
            localeText("Credited", "Krediteret"),
            Number(stats.credited),
            (i) => Boolean(i.credited),
          ),
        ]
      : []),
    pengeKort(
      faktureretTekst,
      counts,
      (invoice) => Number(invoice.subtotal_minor || 0),
      bogen + ". " + parMedUd,
    ),
    pengeKort(
      udestaaendeTekst,
      (invoice) => counts(invoice) && invoiceIsOutstanding(invoice),
      outstandingExVat,
      localeText(
        "Finalised and sent invoices. Drafts and paid ones are left out",
        "Færdiggjorte og sendte fakturaer. Kladder og betalte er ude",
      ),
    ),
    pengeKort(
      betaltTekst,
      (invoice) => counts(invoice) && String(invoice?.status || "") === "paid",
      (invoice) => Number(invoice.subtotal_minor || 0),
      bogen + ". " + parMedUd,
    ),
  ]);
}

function escapeHtml(value = "") {
  return String(value).replace(
    /[&<>'"]/g,
    (char) =>
      ({ "&": "&amp;", "<": "&lt;", ">": "&gt;", "'": "&#39;", '"': "&quot;" })[
        char
      ],
  );
}

function labelForSource(source) {
  return (
    {
      contact_form: "Contact form",
      other_form: "Other form",
      manual: "Manual",
      phone: "Phone",
      website: "Website",
      direct: localeText("Direct visit", "Direkte besøg"),
      meta: "Meta",
      google: "Google",
      bing: "Bing",
      other_search: localeText("Other search engine", "Anden søgemaskine"),
      no_consent: localeText("Tracking declined", "Ingen samtykke"),
    unknown: localeText("Unknown", "Ukendt"),
      referral: "Referral",
      bbr_direct: "BBR lookup",
      price_calculator: "Price calculator",
    }[String(source || "").toLowerCase()] ||
    source ||
    "Unknown"
  );
}

/*
 * How the visit arrived, beside where from.
 *
 * Google Ads and a Google search are both Google. Without this the two are
 * one number, and no one can tell what the advertising actually brought in.
 */
function labelForMedium(medium) {
  return (
    {
      /*
       * Samme to ord som rapporten bruger. Stod der "organisk" her og
       * "SEO" der, var det to navne paa den samme ting - og det var
       * praecis det, der gjorde listen svaer at laese.
       */
      cpc: "Ads",
      organic: "SEO",
      social: localeText("social", "socialt"),
      referral: localeText("link", "link"),
      none: "",
      website: "",
      email: localeText("email", "e-mail"),
    }[String(medium || "").toLowerCase()] ?? String(medium || "")
  );
}

function labelForActionType(type) {
  return (
    {
      meeting: localeText("Meeting", "Møde"),
      inspection: localeText("Inspection", "Besigtigelse"),
      phone: localeText("Phone call", "Telefon"),
      email: localeText("Email", "E-mail"),
      followup: localeText("Follow-up", "Opfølgning"),
      other: localeText("Other", "Anden handling"),
    }[String(type || "").toLowerCase()] || localeText("Action", "Handling")
  );
}

function actionTypeOptions(selected = "followup") {
  return [
    ["followup", localeText("Follow-up", "Opfølgning")],
    ["meeting", localeText("Meeting", "Møde")],
    ["inspection", localeText("Inspection", "Besigtigelse")],
    ["phone", localeText("Phone", "Telefon")],
    ["email", localeText("Email", "E-mail")],
    ["other", localeText("Other", "Anden handling")],
  ]
    .map(
      ([value, label]) =>
        `<option value="${value}"${value === selected ? " selected" : ""}>${escapeHtml(label)}</option>`,
    )
    .join("");
}

function defaultActionDateTimeLocal() {
  const date = new Date(Date.now() + 60 * 60 * 1000);
  date.setSeconds(0, 0);
  const local = new Date(date.getTime() - date.getTimezoneOffset() * 60000);
  return local.toISOString().slice(0, 16);
}

function formatDateTime(value) {
  if (!value) return "—";
  const date = parseUtcDateTime(value);
  if (!date) return String(value).replace(" ", " · ");
  return new Intl.DateTimeFormat(uiDateLocale, {
    day: "2-digit",
    month: "2-digit",
    year: "numeric",
    hour: "2-digit",
    minute: "2-digit",
  }).format(date);
}

/**
 * The small lines under an invoice's status badge.
 *
 * "Over forfald" says the deadline passed; it says nothing about what has been
 * done since. A reminder that went out last Tuesday, a handover to the debt
 * collection portal, a phone call - those are what decide whether this row
 * still needs anything, and having them here means the list answers "and then
 * what?" without opening the invoice.
 *
 * The payment reminder is Lead to Cash's own, so it is built here. Everything
 * else arrives on invoice.status_notes from whichever plugin owns it, already
 * worded and already sanitised server-side; this function only prints it.
 */
function invoiceStatusNotes(invoice) {
  const notes = [];

  /*
   * Hvor meget der er betalt, og hvor meget der mangler.
   *
   * Badgen kan kun sige "Delvist betalt". Tallene stod kun inde i fakturaen,
   * og det er dem, rækken bliver læst for - den, der skimmer listen, vil vide
   * hvor meget der udestår, ikke bare at noget gør.
   */
  if (invoice?.partly_paid || (invoice?.partly_credited && invoice?.status !== "paid")) {
    const dele = [];
    if (Number(invoice?.paid_minor || 0) > 0) {
      dele.push(`${localeText("paid", "betalt")} ${formatMoney(invoice.paid_minor || 0)}`);
    }
    if (Number(invoice?.credited_minor || 0) > 0) {
      dele.push(`${localeText("credited", "krediteret")} ${formatMoney(invoice.credited_minor || 0)}`);
    }
    dele.push(`${localeText("still owed", "mangler")} ${formatMoney(invoice?.outstanding_minor || 0)}`);
    notes.push({ tone: "success", label: dele.join(" \u00b7 ") });
  }

  const reminder = invoice?.payment_reminder || {};
  const remindedAt = String(reminder.last_sent_at || "");
  if (remindedAt) {
    const count = Number(reminder.count || 0);
    const label = `${localeText("Reminder sent", "Påmindelse sendt")} ${formatNoteDate(remindedAt)}`;
    notes.push({ tone: "warning", label: count > 1 ? `${label} (${count})` : label });
  }

  (Array.isArray(invoice?.status_notes) ? invoice.status_notes : []).forEach((note) => {
    const label = String(note?.label || "").trim();
    if (label) notes.push({ tone: String(note?.tone || "muted"), label });
  });

  if (!notes.length) return "";
  return `<div class="status-notes">${notes
    .map(
      (note) =>
        `<small class="status-note tone-${escapeHtml(note.tone)}">${escapeHtml(note.label)}</small>`,
    )
    .join("")}</div>`;
}

/** A date short enough to sit under a badge without widening the column. */
function formatNoteDate(value) {
  if (!value) return "";
  const date = parseUtcDateTime(value);
  if (!date) return String(value).slice(0, 10);
  return new Intl.DateTimeFormat(uiDateLocale, {
    day: "2-digit",
    month: "2-digit",
    year: "numeric",
  }).format(date);
}

function nextActionClass(value) {
  if (!value) return "";
  const date = parseUtcDateTime(value);
  if (!date) return "";
  const diff = date.getTime() - Date.now();
  if (diff < 0) return " is-overdue";
  if (diff < 7 * 86400000) return " is-upcoming";
  return "";
}

/**
 * Tal ved siden af hvert valg i et filter.
 *
 * Tallet er, hvor mange rækker man får, hvis man vælger netop det — med
 * skærmens øvrige filtre og søgning talt med. Ellers ville "Telefon (18)"
 * stå over en liste, der viser fire, og så er tallet værre end ingenting.
 *
 * Grundteksten gemmes første gang og læses fra skærmen, EFTER oversættelses-
 * laget har været forbi. Lægges tallet i stedet på den engelske kildetekst,
 * står der "Follow-up (10)" i en dansk skærm: oversætteren slår teksten op
 * som helhed og har ikke "Follow-up (10)" i sin ordbog.
 */
function filterTal(select, taelFor) {
  if (!select) return;
  for (const option of select.options) {
    if (option.dataset.grundtekst === undefined) {
      option.dataset.grundtekst = option.textContent.replace(/\s*\(\d+\)$/, "");
    }
    option.textContent = `${option.dataset.grundtekst} (${taelFor(option.value)})`;
  }
}

/**
 * Hvor mange rækker netop dette valg giver, de øvrige filtre urørt.
 *
 * Vælgeren sættes et øjeblik og stilles tilbage igen, så skærmens egen
 * filtrering kan svare. Det er med vilje: regnede tællingen sine egne regler
 * ud, kunne de to nå at sige hver sit, og så ville tallet love noget, listen
 * ikke holder. At sætte value fra kode udløser ingen change-hændelse.
 */
function antalMedValg(select, vaerdi, filtrer) {
  const foer = select.value;
  select.value = vaerdi;
  try {
    return filtrer().length;
  } finally {
    select.value = foer;
  }
}

/** Begge vælgere på en skærm, talt med hinanden. */
function filterTalFor(vaelgere, filtrer) {
  for (const id of vaelgere) {
    const select = $(id);
    if (select) filterTal(select, (vaerdi) => antalMedValg(select, vaerdi, filtrer));
  }
}

function filteredLeads() {
  const search = String($("#lead-search")?.value || "").trim();
  const statusFilter = String($("#lead-status-filter")?.value || "active");
  const sourceFilter = String($("#lead-source-filter")?.value || "all");
  /*
   * Hylden vælges her, ikke på serveren.
   *
   * Arkivering er ikke en status, det er en hylde, og de to sæt hentes begge
   * hjem. Spurgte vi kun serveren om det viste sæt, kunne filtret ikke sige,
   * hvor mange arkiverede der er, uden at hente dem — og et "Arkiveret (0)"
   * over to arkiverede henvendelser er en fejl, ikke en oplysning.
   */
  const saet = statusFilter === "archived" ? henvendelsesSaet.arkiverede : henvendelsesSaet.aktive;
  return saet.filter((lead) => {
    const status = normalizeStatus(lead.status);
    // The server already returns only archived leads (any status) when
    // statusFilter is "archived", and only non-archived leads otherwise -
    // status matching below is skipped for the archived view accordingly.
    if (statusFilter !== "archived") {
      if (statusFilter === "active" && LUKKEDE_STATUSSER.includes(status))
        return false;
      if (
        !["active", "all"].includes(statusFilter) &&
        status !== statusFilter
      )
        return false;
    }
    if (sourceFilter !== "all" && String(lead.source || "") !== sourceFilter)
      return false;
    if (!search) return true;
    const contact = lead.contact || {};
    /*
     * Nummeret stod i raekken og kunne ikke findes. To ting spaerrede:
     * sammenligningen var tegn for tegn, saa et nummer med mellemrum eller
     * landekode aldrig matchede de bare cifre, man taster - og Pro soegte i
     * Phone med stort P, som serveren ikke leverer, mens Free havde phone med
     * lille. Begge stavemaader staar med nu, saa ingen af udgaverne afhaenger
     * af hvilken serveren sender.
     */
    return soegTraef(
      search,
      [
        contact.name,
        contact.email,
        contact.phone,
        contact.Phone,
        contact.work_address,
        lead.subject,
        lead.description,
        labelForSource(lead.source),
        labelForStatus(lead.status),
      ],
      [contact.phone, contact.Phone],
    );
  });
}

function renderLeads() {
  const visible = filteredLeads();
  filterTalFor(["#lead-status-filter", "#lead-source-filter"], filteredLeads);
  $("#empty-state").hidden = visible.length !== 0;
  const count = $("#lead-result-count");
  if (count) count.textContent = String(visible.length);
  $("#lead-rows").innerHTML = visible
    .map(
      (lead) => `
    <tr class="lead-row${attentionClass("enquiries", lead.public_id)}" data-id="${escapeHtml(lead.public_id)}" tabindex="0" aria-label="Open ${escapeHtml(lead.contact?.name || "enquiry")}">
      <td><span class="received-at">${escapeHtml(formatDateTime(lead.intake_received_at || lead.created_at))}</span></td>
      <td><span class="source-label">${escapeHtml(labelForSource(lead.source))}</span>${(() => {
        const under = [labelForMedium(lead.medium), lead.campaign].filter(Boolean).join(" · ");
        return under ? `<br><span class="muted small">${escapeHtml(under)}</span>` : "";
      })()}</td>
      <td><div class="lead-subject"><strong>${escapeHtml(lead.subject || "")}</strong><small>${escapeHtml(lead.form_name || lead.intent || "")}</small></div></td>
      <td><div class="contact-stack"><strong>${escapeHtml(lead.contact?.name || "Unknown")}</strong>${leadFlagsExistingCustomer(lead) ? `<span class="badge existing-customer-badge" title="${escapeHtml(localeText("This contact already exists in your customer register.", "Denne kontakt findes allerede i kundekartoteket."))}">${escapeHtml(localeText("Existing customer", "Eksisterende kunde"))}</span>` : ""}<small>${escapeHtml(lead.contact?.phone || lead.contact?.email || "")}</small></div></td>
      <td>${escapeHtml(lead.contact?.work_address || lead.contact?.billing_address || "")}</td>
      <td><span class="badge">${escapeHtml(labelForStatus(lead.status))}</span>${lead.archived ? `<br><span class="badge existing-customer-badge">${escapeHtml(localeText("Archived", "Arkiveret"))}</span>` : ""}</td>
      <td>${escapeHtml((lead.responsible_user_names || []).join(", ") || lead.assigned_user_name || "Unassigned")}</td>
      <td><span class="next-action${nextActionClass(lead.next_action_at)}">${lead.next_action_at ? `${escapeHtml(labelForActionType(lead.next_action_type))}<br>${escapeHtml(formatDateTime(lead.next_action_at))}` : "—"}</span></td>
    </tr>`,
    )
    .join("");
}

function filteredInvoices() {
  const filter = String($("#invoice-status-filter")?.value || "active");
  return invoices.filter((invoice) => {
    const displayStatus = invoiceDisplayStatus(invoice);
    /*
     * A credit note that has been sent is finished: there is nothing to chase,
     * nothing to collect, and no due date. Leaving it under "Active" puts a
     * negative amount in a list that is meant to show outstanding work. One
     * that is still a draft or not sent yet is work, and stays.
     */
    if (filter === "active") {
      if (invoice.is_credit_note) return !["sent", "paid"].includes(invoice.status);
      return invoice.status !== "paid" && !invoice.credited;
    }
    if (filter === "overdue") return displayStatus === "overdue";
    // Credit notes only. The invoice a credit note cancels is not itself a
    // credit note, and listing the pair together made the same job appear
    // twice under a heading that promised one kind of document.
    if (filter === "credit_notes") return Boolean(invoice.is_credit_note);
    if (filter === "credited") return Boolean(invoice.credited);
    if (filter === "reminders") return Number(invoice?.payment_reminder?.count || 0) > 0;
    return invoice.status === filter && !invoice.credited;
  });
}

function renderInvoices() {
  const visible = filteredInvoices();
  filterTalFor(["#invoice-status-filter"], filteredInvoices);
  $("#invoice-empty-state").hidden = visible.length !== 0;
  $("#invoice-rows").innerHTML = visible
    .map((invoice) => {
      const displayStatus = invoiceDisplayStatus(invoice);
      return `
    <tr class="invoice-row${attentionClass("invoices", invoice.public_id)}" data-id="${escapeHtml(invoice.public_id)}" tabindex="0" aria-label="${escapeHtml(localeText("Open invoice for", "Åbn faktura for"))} ${escapeHtml(invoice.customer?.name || localeText("customer", "kunde"))}">
      <td><strong>${escapeHtml(invoice.customer?.name || "Unknown")}</strong><br><span class="muted">${escapeHtml(invoice.customer?.email || "")}</span></td>
      <td>${escapeHtml(invoice.invoice_number || "Draft")}</td>
      <td>${escapeHtml(invoice.job_number || invoice.origin?.job_number || invoice.origin?.subject || "—")}</td>
      <td><span class="badge status-${escapeHtml(displayStatus)}">${escapeHtml(invoiceDisplayStatusLabel(invoice))}</span>${invoiceStatusNotes(invoice)}</td>
      <td>${escapeHtml(invoice.due_date || "—")}</td>
      <td class="num">${amountWithVat(invoice.total_minor, invoice.subtotal_minor)}</td>
    </tr>`;
    }).join("");
}

/**
 * The VAT-exclusive amount under an invoice total.
 *
 * The big figure stays what the document says, because that is what the
 * customer pays and what turns up on the bank statement. The small one is the
 * turnover figure every other total on the page is measured in, so the list can
 * be read either way without anyone dividing by 1,25 in their head. Nothing is
 * printed when there is no VAT - a repeated number is just noise.
 */
/**
 * An amount as the app counts it, with the document's own figure underneath.
 *
 * The headline is excl. VAT, because that is turnover and it is what every
 * other total in the app is measured in. The small line keeps the inclusive
 * figure, which is what the customer pays and what turns up on the bank
 * statement - so a row can still be matched against an invoice or a payment
 * without anyone multiplying by 1,25 in their head. With no VAT there is only
 * one number, and repeating it would be noise.
 */
/**
 * What the work on the books is worth, counted on the jobs.
 *
 * An enquiry is not value and neither is a customer. Value appears the moment
 * somebody writes down what a job costs, so the figure is the invoiced total
 * plus the budget on the jobs nobody has invoiced yet - and nothing else. The
 * earlier card estimated a won value from enquiries, averaging over the ones
 * carrying no figure at all; it answered a question nobody asked.
 *
 * One number, no footnotes. The breakdown is already on the page: Faktureret
 * stands in the next card, and the jobs awaiting an invoice are the job list.
 * Repeating them under the total only made the card harder to read.
 *
 * Alle fem beloeb staar her, i minor units, og hverken skaermen eller filen
 * regner selv. Filen havde ingen af dem med: den naermeste raekke hed ogsaa
 * "Faktureret i alt", men talte kun det, der var henfoert til en vundet
 * henvendelse i perioden, og det er den, man laeser som totalen, naar
 * totalen ikke er der. Skaermen formaterer tallene, filen deler med 100.
 */
/*
 * Oekonomien paa en opgaveraekke: totalen oeverst, det fakturerede under.
 *
 * Her stod kun ét tal, og det var det fakturerede, saa snart der var sendt én
 * regning. En opgave med 16.000 aftalt og 4.000 faktureret stod som 4.000 -
 * og saa lignede den en lille opgave ved siden af otte store, mens de 12.000,
 * der stadig mangler, ikke var til at se nogen steder paa raekken.
 *
 * Totalen er den stoerste af det aftalte, det fakturerede og opgavens eget
 * beloeb. Samme regel som kundekartotekets "det stoerste af budget og
 * faktureret": er der faktureret mere end aftalt, er det, der faktisk blev
 * sendt regning paa, det sande tal.
 *
 * Linjen under staar kun, naar der er faktureret noget. Er der ikke, siger
 * totalen alt, og en ekstra linje med nul ville kun stoeje.
 *
 * Er der baade et budget og en timepris med tid paa, staar tidens eget beloeb
 * ogsaa under. Uden den linje kan man hverken se hvad timeprisen svarer til,
 * eller at budgettet var det, der taalte.
 */
function jobEconomyCell(j) {
  const faktureret = Number(j.invoiced_subtotal_minor ?? j.invoiced_ex_vat_minor ?? 0);
  const total = jobTotalExVat(j);
  const tid = Number(j.time_value_ex_vat_minor || 0);

  if (total <= 0) {
    return "—";
  }

  const linjer = [];
  if (faktureret > 0) {
    linjer.push(
      `${escapeHtml(formatMoney(faktureret))} ${escapeHtml(localeText("invoiced", "faktureret"))}`,
    );
  }
  if (tid > 0 && tid !== total) {
    linjer.push(`${escapeHtml(formatMoney(tid))} ${escapeHtml(localeText("by time", "efter tid"))}`);
  }

  return (
    escapeHtml(formatMoney(total)) +
    linjer
      .map((linje) => `<small class="muted job-time-value">${linje}</small>`)
      .join("")
  );
}

function reportMoneyFigures(k) {
  const invoiced = Number(k.invoiced_ex_vat_minor ?? k.invoiced_minor ?? 0);
  /*
   * Kun ét felt til det ufakturerede. Reservetallet job_expected fulgte en
   * anden regel - det udelukkede kun en opgave, hvis fakturaen pegede direkte
   * paa den - saa det samme tal kunne blive to forskellige alt efter
   * serverversion. Det regnes samme sted som kundelistens kolonne, saa de to
   * skaerme ikke kan sige hver sit om det samme arbejde.
   */
  const expected = Number(k.uninvoiced_value_ex_vat_minor || 0);
  return [
    [localeText("Quote value (excl. VAT)", "Tilbudsværdi (ekskl. moms)"), Number(k.quote_value_ex_vat_minor ?? k.quote_value_minor ?? 0)],
    [localeText("Job value (excl. VAT)", "Samlet opgaveværdi (ekskl. moms)"), invoiced + expected],
    [localeText("Invoiced (excl. VAT)", "Faktureret (ekskl. moms)"), invoiced],
    [localeText("Paid (excl. VAT)", "Betalt (ekskl. moms)"), Number(k.paid_ex_vat_minor ?? k.paid_minor ?? 0)],
    [localeText("Outstanding (excl. VAT)", "Udestående (ekskl. moms)"), Number(k.outstanding_ex_vat_minor ?? k.outstanding_minor ?? 0)],
  ];
}

function amountWithVat(inclusiveMinor, exclusiveMinor) {
  const inclusive = Number(inclusiveMinor || 0);
  const exclusive = Number(exclusiveMinor ?? inclusive);
  const headline = `<strong>${escapeHtml(formatMoney(exclusive))}</strong>`;
  if (!inclusive || exclusive === inclusive) return headline;
  return `${headline}<br><span class="muted amount-exvat">${escapeHtml(formatMoney(inclusive))} ${escapeHtml(localeText("incl. VAT", "inkl. moms"))}</span>`;
}

/**
 * Det anslaaede, med kilden under.
 *
 * Et budget og et estimat er ikke lige meget vaerd, og et tal, der ikke siger
 * hvad det er, kan ikke efterproeves. Staar der kun én af delene, siger
 * underlinjen hvilken; staar der begge, staar de hver for sig.
 */
function uninvoicedCell(customer) {
  const budget = Number(customer.job_budget_not_invoiced_ex_vat_minor || 0);
  const estimate = Number(customer.lead_estimate_not_invoiced_ex_vat_minor || 0);
  const total = Number(customer.estimated_not_invoiced_ex_vat_minor || 0);
  const headline = escapeHtml(formatMoney(total));
  if (!total) return headline;
  /*
   * Falder de to dele ikke sammen med totalen, svarer serveren efter en aeldre
   * udgave af reglerne. Saa er det aerligere at tie om opdelingen end at
   * gaette paa den.
   */
  if (budget + estimate !== total) return headline;
  const parts = [];
  if (budget) parts.push(`${escapeHtml(localeText("job budget", "opgavebudget"))} ${escapeHtml(formatMoney(budget))}`);
  if (estimate) parts.push(`${escapeHtml(localeText("estimate", "estimat"))} ${escapeHtml(formatMoney(estimate))}`);
  return `${headline}<br><span class="muted amount-exvat">${parts.join(" \u00b7 ")}</span>`;
}

/**
 * Totallinjen under kundelisten.
 *
 * Den foelger ikke filteret. Alle tallene regnes over de kunder, der taeller
 * med i tallene, og bliver staaende naar man soeger eller skifter status -
 * ellers ville en kolonnesum og rapportens tal sige hver sit uden at nogen
 * kunne se hvorfor.
 */
function fillCustomerTotals(invoiced, budget, estimate, total, outstanding, counted) {
  const row = $("#customer-totals");
  if (!row) return;
  const note = localeText(
    `All ${counted} customers counted in the figures, whatever is filtered`,
    `Alle ${counted} kunder der tæller med, uanset filter`,
  );
  row.innerHTML = `
      <th scope="row" colspan="5">${escapeHtml(localeText("Total", "I alt"))}<br><span class="muted amount-exvat">${escapeHtml(note)}</span></th>
      <td class="num">${escapeHtml(formatMoney(invoiced))}</td>
      <td class="num">${escapeHtml(formatMoney(budget + estimate))}</td>
      <td class="num"><strong>${escapeHtml(formatMoney(total))}</strong></td>
      <td class="num">${escapeHtml(formatMoney(outstanding))}</td>
      <td></td>`;
}

/*
 * Momsen paa opgavens budget.
 *
 * Feltet hedder "Forventet omsaetning (ekskl. moms)", og etiketten var ikke
 * nok: et tilbud skriver begge tal side om side - "2.765,00 eksl moms (kr.
 * 3.456,25 inkl. moms)" - og det inklusive blev skrevet ind. Et budget med
 * moms i staar 25 % for hoejt i kundevaerdien, og paa en aaben opgave taeller
 * det stoerste af budget og faktureret, saa det forkerte tal vinder.
 *
 * Derfor vises det tal, man IKKE skrev. Skriver man det inklusive ind, staar
 * der straks et inklusivt beloeb, der ikke passer med tilbuddet.
 */
function jobBudgetVatRate() {
  const rate = Number(config.economic?.defaultVatRate ?? 0);
  return rate > 0 ? rate : 0;
}

/*
 * Fingeraftrykket: et inklusivt beloeb afledt af en rund pris ender paa
 * ,25 / ,50 / ,75 og gaar lige op divideret med momssatsen. Runde tal kan
 * ikke afsloeres - 20.000 kan vaere begge dele, og intet her kan se det.
 */
function jobBudgetLooksInclusive(amount, rate) {
  if (!(amount > 0) || !(rate > 0)) return 0;
  if (Number.isInteger(amount)) return 0;
  const withoutVat = Math.round((amount / (1 + rate / 100)) * 100) / 100;
  return Number.isInteger(withoutVat) ? withoutVat : 0;
}

function renderJobBudgetVat() {
  const input = $("#job-form")?.elements?.budget;
  const mirror = $("#job-budget-vat");
  const hint = $("#job-budget-vat-hint");
  if (!input || !mirror || !hint) return;
  const rate = jobBudgetVatRate();
  const amount = Number(String(input.value).replace(",", ".")) || 0;
  mirror.textContent =
    rate > 0 && amount > 0
      ? localeText(
          `= ${formatMoney(Math.round(amount * (1 + rate / 100) * 100))} incl. VAT`,
          `= ${formatMoney(Math.round(amount * (1 + rate / 100) * 100))} inkl. moms`,
        )
      : "";
  const exVat = jobBudgetLooksInclusive(amount, rate);
  hint.hidden = !exVat;
  if (!exVat) return;
  hint.innerHTML = `${escapeHtml(
    localeText(
      `${formatMoney(Math.round(amount * 100))} looks like it includes VAT — excluding VAT that is ${formatMoney(Math.round(exVat * 100))}`,
      `${formatMoney(Math.round(amount * 100))} ser ud til at være inkl. moms — ekskl. moms er ${formatMoney(Math.round(exVat * 100))}`,
    ),
  )} <button type="button" class="button-link" data-budget-ex-vat="${exVat}">${escapeHtml(
    localeText("Use that", "Brug det"),
  )}</button>`;
}

document.addEventListener("input", (event) => {
  if (event.target?.name === "budget" && event.target.closest("#job-form")) renderJobBudgetVat();
});

document.addEventListener("click", (event) => {
  const button = event.target.closest?.("[data-budget-ex-vat]");
  if (!button) return;
  const input = $("#job-form")?.elements?.budget;
  if (!input) return;
  input.value = String(button.dataset.budgetExVat);
  input.dispatchEvent(new Event("input", { bubbles: true }));
  input.focus();
});

/*
 * Valgfrie datoer kan ryddes igen.
 *
 * Bagsiden kunne det hele tiden: et tomt felt bliver til NULL. Men en
 * datetime-local og en date kan kun toemmes med tastaturet, og paa en telefon
 * aabner de en vaelger, der ikke har et "ryd" - saa en dato, der var sat ved
 * et uheld, kunne kun flyttes, aldrig fjernes.
 *
 * Og den slags dato forsvinder ikke af sig selv. En opgave med en passeret
 * frist staar maerket som forfalden og taelles i menuen, indtil fristen
 * passerer - men den er jo allerede passeret. Et tilbud med en forkert
 * "Gyldig til" staar udloebet. En henvendelse med en forkert "Modtaget"
 * taelles i den forkerte maaned.
 *
 * Knappen saettes paa hvert felt, der ikke er paakraevet. Fakturadato,
 * tilbudsdato, forfaldsdato, start og slut skal have en vaerdi og faar ingen.
 * Den vises kun naar der staar noget; en Ryd-knap uden noget at rydde er
 * stoej.
 */
const clearableDateSelector =
  'input[type="date"]:not([required]), input[type="datetime-local"]:not([required])';

function refreshDateClearButtons() {
  $$(clearableDateSelector).forEach((input) => {
    const button = input.parentElement?.querySelector(":scope > [data-clear-date]");
    if (button) button.hidden = String(input.value || "").trim() === "";
  });
}

function addDateClearButtons() {
  $$(clearableDateSelector).forEach((input) => {
    if (input.parentElement?.querySelector(":scope > [data-clear-date]")) return;
    const button = document.createElement("button");
    button.type = "button";
    button.className = "secondary compact date-clear";
    button.dataset.clearDate = "";
    button.textContent = localeText("Clear", "Ryd");
    button.title = localeText("Clear the date", "Ryd datoen");
    button.hidden = String(input.value || "").trim() === "";
    input.insertAdjacentElement("afterend", button);
    input.parentElement?.classList.add("has-date-clear");
  });
}

document.addEventListener("input", (event) => {
  const target = event.target;
  if (target?.matches?.(clearableDateSelector)) refreshDateClearButtons();
});

/*
 * En dialog fyldes ud i kode, og det udloeser ingen input-haendelse. Et klik
 * gaar forud for enhver aabning, saa feltet laeses igen lige efter - det er
 * billigt, og det er den eneste maade at naa dem alle uden at skulle finde
 * hvert eneste sted, en formular udfyldes.
 */
document.addEventListener("click", (event) => {
  const button = event.target.closest?.("[data-clear-date]");
  if (button) {
    const input = button.previousElementSibling;
    if (input?.matches?.(clearableDateSelector)) {
      input.value = "";
      input.dispatchEvent(new Event("input", { bubbles: true }));
      input.focus();
    }
    return;
  }
  setTimeout(refreshDateClearButtons, 0);
});

addDateClearButtons();

/*
 * Oversigtskort, man kan klikke paa.
 *
 * Et tal, man ikke kan se bagsiden af, kan ikke efterproeves. Hver gang noget
 * er blevet fundet i denne app, er det sket ved at regne et tal fra hinanden i
 * haanden - og to kort kunne staa med hvert sit beloeb under samme ord, uden
 * at nogen kunne se hvorfor.
 *
 * Derfor beskriver kortet selv sin bagside, og én modal laeser beskrivelsen.
 * Beskrivelsen har tre dele, og alle tre er valgfrie:
 *
 *   note   hvilken population tallet er regnet over. Den er ikke pynt: nogle
 *          kort regner over alt, andre over det filtrerede, og staar det ikke
 *          der, bytter man ét uforklarligt tal ud med et andet.
 *   parts  mellemregningen. Delene skal summere til tallet; goer de ikke,
 *          siger modalen det hoejt frem for at lade som ingenting.
 *   rows   raekkerne bag. Hver raekke kan aabne sin egen post.
 */
let statDialogRows = [];
/* Et svar, der naar frem efter modalen er lukket eller skiftet, skal ikke
   tegne sig ind i den forkerte opgoerelse. */
let statDialogToken = 0;

function statCardsHtml(cards, options = {}) {
  const cardClass = String(options.cardClass || "stat");
  const labelClass = options.labelClass === undefined ? "muted" : String(options.labelClass);
  const labelAttr = labelClass ? ` class="${labelClass}"` : "";
  return cards
    .map((card, index) => {
      const label = escapeHtml(String(card.label));
      const value = escapeHtml(String(card.value));
      const inner = `<span${labelAttr}>${label}</span><strong>${value}</strong>`;
      if (!card.detail) {
        return `<div class="${cardClass}">${inner}</div>`;
      }
      return `<button type="button" class="${cardClass} stat-clickable" data-stat-index="${index}" aria-haspopup="dialog">${inner}</button>`;
    })
    .join("");
}

/*
 * Raekkerne i modalen.
 *
 * Tre slags poster bliver raekker, og de har hver sin naevner: fakturaen
 * hedder kundens navn med fakturanummeret under, opgaven hedder sit nummer
 * med kunden under, og henvendelsen hedder kontakten med emnet under. Det er
 * den samme navngivning som i tabellen paa siden - ellers skal man laese
 * raekken to gange for at finde ud af, hvad den peger paa.
 *
 * minor baeres med, ogsaa naar raekken ikke viser et beloeb: byAmount()
 * sorterer og filtrerer paa den, og en taellerliste skal hverken sorteres
 * eller filtreres efter penge.
 */
function invoiceStatRow(invoice, minor, meta) {
  const nummer = invoice.invoice_number || localeText("Draft", "Kladde");
  return {
    label: invoice.customer?.name || localeText("Unknown", "Ukendt"),
    meta: [nummer, meta].filter(Boolean).join(" · "),
    value: minor === null ? invoiceDisplayStatusLabel(invoice) : formatMoney(minor),
    minor: Number(minor || 0),
    open: () => void openInvoice(invoice.public_id),
  };
}

function jobStatRow(job, minor) {
  return {
    label: job.job_number || localeText("Draft", "Kladde"),
    meta: [job.customer_name, job.title].filter(Boolean).join(" · "),
    value: minor === null ? jobStatus[job.status] || job.status : formatMoney(minor),
    minor: Number(minor || 0),
    open: () => void openJob(job),
  };
}

function leadStatRow(lead) {
  return {
    label: lead.contact?.name || localeText("Unknown", "Ukendt"),
    meta: [lead.subject, formatDateTime(lead.intake_received_at || lead.created_at)]
      .filter(Boolean)
      .join(" · "),
    value: labelForSource(lead.source),
    minor: 0,
    open: () => void openLead(lead.public_id),
  };
}

/*
 * Naar taelleren kommer fra serveren og raekkerne fra det indlaeste.
 *
 * Henvendelseslisten stopper ved 100. Taelleren goer ikke, og saa kan modalen
 * ikke vise det, kortet paastaar. Det skal staa paa skaermen frem for at se
 * ud som om raekkerne er hele sandheden.
 */
function statRowsNote(note, value, rows) {
  const mangler = Number(value || 0) - rows.length;
  if (mangler <= 0) return note;
  const halv = localeText(
    ` — the list shows the ${rows.length} loaded`,
    ` — listen viser de ${rows.length} indlæste`,
  );
  return note + halv;
}

/* Beskrivelserne, gemt pr. oversigt, saa klikket kan finde dem igen. */
const statCardDetails = {};

/** Kortene tegnes, og beskrivelserne gemmes ved siden af. */
function renderStatCards(target, group, cards, options = {}) {
  const host = $(target);
  if (!host) return;
  statCardDetails[group] = cards.map((card) => card.detail || null);
  host.dataset.statGroup = group;
  host.innerHTML = statCardsHtml(cards, options);
}

function openStatDialog(detail) {
  const dialog = $("#stat-dialog");
  if (!dialog || !detail) return;
  if (!$("#stat-dialog-rownote")) {
    const note = document.createElement("p");
    note.id = "stat-dialog-rownote";
    note.className = "stat-part-mismatch";
    note.hidden = true;
    $("#stat-dialog-rows").insertAdjacentElement("beforebegin", note);
  }
  $("#stat-dialog-eyebrow").textContent = detail.eyebrow || localeText("Overview", "Oversigt");
  $("#stat-dialog-title").textContent = detail.label || "";
  $("#stat-dialog-value").textContent = detail.value || "";
  const note = $("#stat-dialog-note");
  note.textContent = detail.note || "";
  note.hidden = !detail.note;

  /*
   * Mellemregningen, og en kontrol af den.
   *
   * Delene skal give tallet. Giver de ikke, er beskrivelsen og tallet uenige,
   * og det er praecis den slags, kortene er bygget for at afsloere - saa det
   * skal staa paa skaermen og ikke i en konsol.
   */
  const parts = Array.isArray(detail.parts) ? detail.parts.filter((p) => p) : [];
  const partsHost = $("#stat-dialog-parts");
  partsHost.hidden = parts.length === 0;
  if (parts.length) {
    const sum = parts.reduce((total, part) => total + Number(part.minor || 0), 0);
    const mismatch = detail.totalMinor !== undefined && sum !== Number(detail.totalMinor);
    partsHost.innerHTML =
      parts
        .map(
          (part) =>
            `<div class="stat-part"><span>${escapeHtml(String(part.label))}</span><strong>${escapeHtml(String(part.value))}</strong></div>`,
        )
        .join("") +
      `<div class="stat-part stat-part-sum"><span>${escapeHtml(localeText("Total", "I alt"))}</span><strong>${escapeHtml(String(detail.value || ""))}</strong></div>` +
      (mismatch
        ? `<p class="stat-part-mismatch">${escapeHtml(
            localeText(
              "The parts do not add up to the total. The breakdown comes from an older server than the figure.",
              "Delene giver ikke totalen. Opdelingen kommer fra en ældre server end tallet.",
            ),
          )}</p>`
        : "");
  }

  /*
   * Raekkerne kan komme senere.
   *
   * Hovedsiden henter med vilje ikke de store lister, saa siden aabner
   * hurtigt. Et kort derfra henter dem foerst, naar nogen spoerger - og
   * modalen aabner med det samme frem for at staa og vente paa et klik, der
   * saa ud til ikke at virke. statDialogToken sikrer, at et svar, der naar
   * frem efter man har lukket og aabnet et andet kort, ikke tegner sig ind i
   * den forkerte modal.
   */
  statDialogRows = Array.isArray(detail.rows) ? detail.rows : [];
  const token = ++statDialogToken;
  renderStatDialogRows(statDialogRows, detail);
  if (!dialog.open) dialog.showModal();
  if (typeof detail.loadRows === "function") {
    const empty = $("#stat-dialog-empty");
    empty.hidden = false;
    empty.textContent = localeText("Loading…", "Henter…");
    Promise.resolve()
      .then(() => detail.loadRows())
      .then((rows) => {
        if (token !== statDialogToken) return;
        statDialogRows = Array.isArray(rows) ? rows : [];
        renderStatDialogRows(statDialogRows, detail);
      })
      .catch(() => {
        if (token !== statDialogToken) return;
        statDialogRows = [];
        renderStatDialogRows([], detail, localeText(
          "The rows could not be loaded.",
          "Rækkerne kunne ikke hentes.",
        ));
      });
  }
}

/*
 * Raekkerne tegnes, og de taelles efter.
 *
 * Baerer kortet et beloeb, skal raekkerne give det. Goer de ikke, er kortet
 * og dets egen forklaring uenige - og det er netop dén slags, det hele her er
 * bygget for at afsloere. Saa det staar paa skaermen, ikke i en konsol.
 */
function renderStatDialogRows(rows, detail, fejl) {
  const rowsHost = $("#stat-dialog-rows");
  const empty = $("#stat-dialog-empty");
  empty.hidden = rows.length > 0 && !fejl;
  empty.textContent =
    fejl || detail.emptyText || localeText("Nothing to show.", "Der er ingenting at vise.");
  rowsHost.innerHTML = rows
    .map((row, index) => {
      const inner = `<span class="stat-row-name">${escapeHtml(String(row.label))}${
        row.meta ? `<small class="muted">${escapeHtml(String(row.meta))}</small>` : ""
      }</span><span class="stat-row-value">${escapeHtml(String(row.value ?? ""))}</span>`;
      return row.open
        ? `<button type="button" class="stat-row stat-row-open" data-stat-row="${index}">${inner}</button>`
        : `<div class="stat-row">${inner}</div>`;
    })
    .join("");

  const advarsel = $("#stat-dialog-rownote");
  const beloeb = detail.totalMinor;
  const kanTaelles =
    beloeb !== undefined && rows.length > 0 && rows.every((row) => typeof row.minor === "number");
  const sum = kanTaelles ? rows.reduce((total, row) => total + row.minor, 0) : null;
  const uenig = kanTaelles && sum !== Number(beloeb);
  advarsel.hidden = !uenig;
  advarsel.textContent = uenig
    ? localeText(
        `The rows add up to ${formatMoney(sum)}, not to the figure above.`,
        `Rækkerne giver ${formatMoney(sum)}, ikke tallet ovenfor.`,
      )
    : "";
}

document.addEventListener("click", (event) => {
  const close = event.target.closest?.("#close-stat");
  if (close) {
    $("#stat-dialog")?.close();
    return;
  }
  const row = event.target.closest?.("[data-stat-row]");
  if (row) {
    const open = statDialogRows[Number(row.dataset.statRow)]?.open;
    $("#stat-dialog")?.close();
    if (typeof open === "function") open();
    return;
  }
  const card = event.target.closest?.("[data-stat-index]");
  if (!card) return;
  /*
   * Hovedsidens kort kan ogsaa traekkes rundt. Haandtaget er en knap inde i
   * kortet, og mens man omrokerer, er et klik en flytning - ingen af delene
   * skal aabne en opgoerelse.
   */
  if (card.classList.contains("kpi-card") && (kpiOrderMode || event.target.closest?.(".kpi-drag-handle")))
    return;
  const group = card.closest("[data-stat-group]")?.dataset.statGroup;
  const detail = statCardDetails[group]?.[Number(card.dataset.statIndex)];
  if (detail) openStatDialog(detail);
});

/** En kunderaekke i en modal: navn, hvad den bidrager med, og vejen ind. */
function customerStatRow(customer, minor, meta) {
  return {
    label: customer.name || localeText("Unknown", "Ukendt"),
    meta,
    value: formatMoney(minor),
    minor,
    open: () => void openCustomer(customer.public_id),
  };
}

/** Stoerst foerst, og kun dem der faktisk bidrager. */
function byAmount(rows) {
  return rows.filter((row) => Number(row.minor || 0) !== 0).sort((a, b) => Number(b.minor) - Number(a.minor));
}

function renderCustomerStats() {
  /*
   * Beloebene regnes kun paa de kunder, der taeller med i tallene.
   *
   * En kontakt kan vaere slaaet fra med "hold ude af tallene" - typisk en
   * testkontakt. Rapporten respekterer flaget; de her summer gjorde ikke, og
   * tre proevefakturaer paa en krone fik "Faktureret netto" til at staa 3,00
   * kr. over rapportens tal. Raekken viser stadig sit eget beloeb; det er
   * sandt om den kunde. Det er summen, flaget handler om.
   */
  const counted = customers.filter((customer) => !customer.excluded_from_figures);
  const totalOutstanding = counted.reduce(
    (sum, customer) => sum + Number(customer.outstanding_ex_vat_minor ?? customer.outstanding_minor ?? 0),
    0,
  );
  const totalJobs = customers.reduce(
    (sum, customer) => sum + Number(customer.job_count || 0),
    0,
  );
  const invoicedCustomers = customers.filter(
    (customer) => Number(customer.invoice_count || 0) > 0,
  ).length;
  /*
   * De to summer staar ved siden af udestaaende, fordi de svarer paa hver sit
   * spoergsmaal om de samme kunder: hvad der er sendt regning paa, hvad der
   * ligger paa opgaverne uden at vaere faktureret, og hvad der mangler at
   * blive betalt. Hver for sig er de til at misforstaa; sammen er de ikke.
   */
  const totalInvoiced = counted.reduce(
    (sum, customer) => sum + Number(customer.invoiced_net_ex_vat_minor || 0),
    0,
  );
  const totalEstimated = counted.reduce(
    (sum, customer) => sum + Number(customer.estimated_not_invoiced_ex_vat_minor || 0),
    0,
  );
  /*
   * De to kilder bag det anslaaede, hver for sig.
   *
   * Et budget staar paa en opgave, der findes. Et estimat er et tal, nogen
   * skoennede paa en henvendelse, hvor der aldrig blev lavet en opgave. Lagt
   * sammen uden at sige hvad der var hvad, kunne totalen ikke efterproeves -
   * og det var praecis derfor kundelistens tal ikke kunne stemmes af mod
   * rapporten.
   */
  const totalJobBudget = counted.reduce(
    (sum, customer) => sum + Number(customer.job_budget_not_invoiced_ex_vat_minor || 0),
    0,
  );
  const totalLeadEstimate = counted.reduce(
    (sum, customer) => sum + Number(customer.lead_estimate_not_invoiced_ex_vat_minor || 0),
    0,
  );
  /*
   * Hvad kunderne er vaerd i alt: regningen plus det, der ligger og venter.
   *
   * Regnet over alle kunder, der taeller med - aldrig over det filtrerede. Et
   * filter er et spoergsmaal om hvem man vil se paa, ikke om hvad huset er
   * vaerd, og en total, der faldt naar man valgte "Aktive", kunne hverken
   * sammenlignes med rapporten eller med sig selv fra i gaar.
   */
  const totalValue = totalInvoiced + totalEstimated;
  fillCustomerTotals(totalInvoiced, totalJobBudget, totalLeadEstimate, totalValue, totalOutstanding, counted.length);
  /*
   * Bagsiden af hvert kort.
   *
   * "Kunder" taeller alle kontakter; pengekortene kun dem, der taeller med i
   * tallene. De to tal er derfor med vilje forskellige, og modalen siger det,
   * saa forskellen ikke skal gaettes.
   */
  const alle = localeText(`All ${customers.length} customers`, `Alle ${customers.length} kunder`);
  const medregnet = localeText(
    `The ${counted.length} customers counted in the figures`,
    `De ${counted.length} kunder der tæller med i tallene`,
  );
  const udeladt = customers.length - counted.length;
  const udeladtNote = udeladt
    ? localeText(
        ` — ${udeladt} kept out`,
        ` — ${udeladt} holdt ude af tallene`,
      )
    : "";
  const kr = (minor) => formatMoney(minor);

  renderStatCards("#customer-stats", "customers", [
    {
      label: "Customers",
      value: customers.length,
      detail: {
        eyebrow: localeText("Customer directory", "Kundekartotek"),
        label: "Customers",
        value: String(customers.length),
        note: alle + udeladtNote,
        rows: customers.map((customer) => ({
          label: customer.name || localeText("Unknown", "Ukendt"),
          meta: customer.excluded_from_figures
            ? localeText("Not in the figures", "Ikke med i tallene")
            : labelForEngagement(customer),
          value: "",
          open: () => void openCustomer(customer.public_id),
        })),
      },
    },
    {
      label: localeText("Jobs", "Opgaver"),
      value: totalJobs,
      detail: {
        eyebrow: localeText("Customer directory", "Kundekartotek"),
        label: localeText("Jobs", "Opgaver"),
        value: String(totalJobs),
        note: localeText(
          "Counted on every customer, whatever is filtered",
          "Talt på alle kunder, uanset filter",
        ),
        rows: customers
          .filter((customer) => Number(customer.job_count || 0) > 0)
          .sort((a, b) => Number(b.job_count) - Number(a.job_count))
          .map((customer) => ({
            label: customer.name || localeText("Unknown", "Ukendt"),
            value: String(Number(customer.job_count || 0)),
            open: () => void openCustomer(customer.public_id),
          })),
        emptyText: localeText("No customer has a job yet.", "Ingen kunde har en opgave endnu."),
      },
    },
    {
      label: "With invoice",
      value: invoicedCustomers,
      detail: {
        eyebrow: localeText("Customer directory", "Kundekartotek"),
        label: "With invoice",
        value: String(invoicedCustomers),
        note: alle,
        rows: customers
          .filter((customer) => Number(customer.invoice_count || 0) > 0)
          .sort((a, b) => Number(b.invoice_count) - Number(a.invoice_count))
          .map((customer) => ({
            label: customer.name || localeText("Unknown", "Ukendt"),
            meta: customer.excluded_from_figures
              ? localeText("Not in the figures", "Ikke med i tallene")
              : "",
            value: localeText(
              `${Number(customer.invoice_count || 0)} invoices`,
              `${Number(customer.invoice_count || 0)} fakturaer`,
            ),
            open: () => void openCustomer(customer.public_id),
          })),
      },
    },
    {
      label: localeText("Invoiced net (excl. VAT)", "Faktureret netto (ekskl. moms)"),
      value: kr(totalInvoiced),
      detail: {
        eyebrow: localeText("Customer directory", "Kundekartotek"),
        label: localeText("Invoiced net (excl. VAT)", "Faktureret netto (ekskl. moms)"),
        value: kr(totalInvoiced),
        note: medregnet,
        rows: byAmount(
          counted.map((customer) =>
            customerStatRow(customer, Number(customer.invoiced_net_ex_vat_minor || 0), ""),
          ),
        ),
      },
    },
    {
      label: localeText("Left to invoice (excl. VAT)", "Mangler at blive faktureret (ekskl. moms)"),
      value: kr(totalEstimated),
      detail: {
        eyebrow: localeText("Customer directory", "Kundekartotek"),
        label: localeText("Left to invoice (excl. VAT)", "Mangler at blive faktureret (ekskl. moms)"),
        value: kr(totalEstimated),
        note: medregnet,
        totalMinor: totalEstimated,
        parts: [
          { label: localeText("Job budget left to invoice", "Opgavebudget, ikke faktureret"), value: kr(totalJobBudget), minor: totalJobBudget },
          { label: localeText("Estimate on the enquiry", "Estimat på henvendelsen"), value: kr(totalLeadEstimate), minor: totalLeadEstimate },
        ],
        rows: byAmount(
          counted.map((customer) => {
            const budget = Number(customer.job_budget_not_invoiced_ex_vat_minor || 0);
            const estimat = Number(customer.lead_estimate_not_invoiced_ex_vat_minor || 0);
            const kilde = budget && estimat
              ? localeText("job budget and estimate", "opgavebudget og estimat")
              : budget
                ? localeText("job budget", "opgavebudget")
                : estimat
                  ? localeText("estimate", "estimat")
                  : "";
            return customerStatRow(customer, Number(customer.estimated_not_invoiced_ex_vat_minor || 0), kilde);
          }),
        ),
      },
    },
    {
      label: localeText("Total customer value (excl. VAT)", "Samlet kundeværdi (ekskl. moms)"),
      value: kr(totalValue),
      detail: {
        eyebrow: localeText("Customer directory", "Kundekartotek"),
        label: localeText("Total customer value (excl. VAT)", "Samlet kundeværdi (ekskl. moms)"),
        value: kr(totalValue),
        note: medregnet,
        totalMinor: totalValue,
        parts: [
          { label: localeText("Invoiced net", "Faktureret netto"), value: kr(totalInvoiced), minor: totalInvoiced },
          { label: localeText("Job budget left to invoice", "Opgavebudget, ikke faktureret"), value: kr(totalJobBudget), minor: totalJobBudget },
          { label: localeText("Estimate on the enquiry", "Estimat på henvendelsen"), value: kr(totalLeadEstimate), minor: totalLeadEstimate },
        ],
        rows: byAmount(
          counted.map((customer) =>
            customerStatRow(customer, Number(customer.total_value_ex_vat_minor || 0), ""),
          ),
        ),
      },
    },
    {
      label: localeText("Outstanding (excl. VAT)", "Udestående (ekskl. moms)"),
      value: kr(totalOutstanding),
      detail: {
        eyebrow: localeText("Customer directory", "Kundekartotek"),
        label: localeText("Outstanding (excl. VAT)", "Udestående (ekskl. moms)"),
        value: kr(totalOutstanding),
        note: medregnet,
        rows: byAmount(
          counted.map((customer) =>
            customerStatRow(
              customer,
              Number(customer.outstanding_ex_vat_minor ?? customer.outstanding_minor ?? 0),
              "",
            ),
          ),
        ),
        emptyText: localeText("Nothing is outstanding.", "Der er intet udestående."),
      },
    },
  ]);
}

/** Kundens status, som listen skriver den. */
function labelForEngagement(customer) {
  return String(customer.engagement_status || "active") === "completed"
    ? localeText("Completed", "Afsluttet")
    : localeText("Active", "Aktiv");
}

function filteredCustomers() {
  const search = String($("#customer-search")?.value || "").trim();
  const statusFilter = String($("#customer-engagement-filter")?.value || "active");

  return customers.filter((customer) => {
    const engagementStatus =
      String(customer.engagement_status || "active") === "completed"
        ? "completed"
        : "active";
    if (statusFilter !== "all" && engagementStatus !== statusFilter) return false;
    if (!search) return true;
    /* Samme regel som alle de andre felter: ordene i vilkaarlig raekkefoelge,
       og nummeret paa cifrene uanset hvordan det er skrevet. */
    return soegTraef(
      search,
      [
        customer.name,
        customer.company_name,
        customer.contact_person,
        customer.cvr,
        customer.email,
        customer.phone,
        customer.Phone,
        customer.work_address,
        customer.billing_address,
      ],
      [customer.phone, customer.Phone],
    );
  });
}

function labelForEngagementStatus(status) {
  return status === "completed"
    ? localeText("Completed", "Afsluttet")
    : localeText("Active", "Aktiv");
}

function sortedCustomers(list) {
  const { by, dir } = customerSort;
  const factor = dir === "asc" ? 1 : -1;
  const sorted = [...list].sort((a, b) => {
    if (by === "name") {
      return factor * String(a.name || "").localeCompare(String(b.name || ""), config.economic?.dateLocale || "en-GB");
    }
    if (by === "address") {
      return (
        factor *
        String(a.work_address || a.billing_address || "").localeCompare(
          String(b.work_address || b.billing_address || ""),
          config.economic?.dateLocale || "en-GB",
        )
      );
    }
    if (by === "status") {
      return factor * String(a.engagement_status || "active").localeCompare(String(b.engagement_status || "active"));
    }
    if (by === "outstanding") {
      return factor * (Number(a.outstanding_minor || 0) - Number(b.outstanding_minor || 0));
    }
    return factor * (String(a.last_activity_at || "").localeCompare(String(b.last_activity_at || "")));
  });
  return sorted;
}

function updateCustomerSortIndicators() {
  $$(".customer-table th[data-sort]").forEach((th) => {
    th.classList.toggle("is-sorted", th.dataset.sort === customerSort.by);
    th.classList.toggle("is-sorted-asc", th.dataset.sort === customerSort.by && customerSort.dir === "asc");
    th.setAttribute("aria-sort", th.dataset.sort === customerSort.by ? (customerSort.dir === "asc" ? "ascending" : "descending") : "none");
  });
}

/*
 * Kundefiltret talte sine egne tre tal og så ikke søgefeltet, så der kunne
 * stå "Aktive (41)" over en liste med to. Nu tæller det som alle de andre
 * filtre: med det, der ellers er slået til.
 */
function updateCustomerFilterCounts() {
  filterTalFor(["#customer-engagement-filter"], () => sortedCustomers(filteredCustomers()));
}

function renderCustomers() {
  const body = $("#customer-rows");
  if (!body) return;
  updateCustomerFilterCounts();
  const visible = sortedCustomers(filteredCustomers());
  const emptyState = $("#customer-empty-state");
  const statusFilter = String($("#customer-engagement-filter")?.value || "active");
  const hasSearch = String($("#customer-search")?.value || "").trim() !== "";
  if (emptyState) {
    emptyState.hidden = visible.length !== 0;
    if (visible.length === 0) {
      emptyState.textContent = hasSearch
        ? localeText("No customers match the search and filter.", "Ingen kunder matcher søgningen og filteret.")
        : statusFilter === "completed"
          ? localeText("No completed customers.", "Ingen afsluttede kunder.")
          : statusFilter === "active"
            ? localeText("No active customers.", "Ingen aktive kunder.")
            : localeText("No customers yet. A won enquiry appears here automatically.", "Ingen kunder endnu. En vundet henvendelse vises automatisk her.");
    }
  }
  $("#customer-result-count").textContent = String(visible.length);
  updateCustomerSortIndicators();
  body.innerHTML = visible
    .map(
      (customer) => {
        /*
         * Afsluttet, og intet at vise for det: ingen opgave, ingen faktura,
         * ingen krone - hverken faktureret, anslaaet eller udestaaende. Det er
         * enten en kunde der aldrig blev til noget, eller en der er lukket for
         * tidligt, og begge dele er vaerd at faa oeje paa naar listen loebes
         * igennem. Derfor et maerke paa raekken i stedet for seks nuller, man
         * selv skal laegge sammen.
         */
        const noEconomy =
          String(customer.engagement_status || "") === "completed" &&
          !Number(customer.job_count || 0) &&
          !Number(customer.invoice_count || 0) &&
          !Number(customer.invoiced_net_ex_vat_minor || 0) &&
          !Number(customer.estimated_not_invoiced_ex_vat_minor || 0) &&
          !Number(customer.outstanding_minor || 0);
        const noEconomyTitle = localeText(
          "Completed without any economy: no job, no invoice and no amount.",
          "Afsluttet uden nogen \u00f8konomi: ingen opgave, ingen faktura og intet bel\u00f8b.",
        );
        return `
    <tr class="customer-row${noEconomy ? " customer-row-no-economy" : ""}${attentionClass("customers", customer.public_id)}"${noEconomy ? ` title="${escapeHtml(noEconomyTitle)}"` : ""} data-id="${escapeHtml(customer.public_id)}" tabindex="0" aria-label="Open ${escapeHtml(customer.name || "customer")}">
      <td><div class="customer-name"><strong>${escapeHtml(customer.name || "Unknown")}</strong>${customer.lead_count ? "" : `<span class="badge existing-customer-badge" title="${escapeHtml(localeText("No enquiry is linked to this customer. Nothing can hang a price, a job or an invoice on, and the customer stays out of the enquiry figures. An enquiry can be added at any time from the customer record.", "Der er ingen henvendelse på denne kunde. Der er dermed intet at hænge en pris, en opgave eller en faktura på, og kunden står uden for henvendelsestallene. En henvendelse kan oprettes på kundekortet når som helst."))}">${escapeHtml(localeText("No enquiry", "Ingen henvendelse"))}</span>`}${customer.excluded_from_figures ? `<span class="badge existing-customer-badge" title="${escapeHtml(localeText("Kept out of the figures. The amounts on this row are real, but they are in no total on the page.", "Holdt ude af tallene. Beløbene på denne række er rigtige nok, men de indgår ikke i nogen total på siden."))}">${escapeHtml(localeText("Not in the figures", "Ikke med i tallene"))}</span>` : ""}${String(customer.engagement_status || "active") !== "completed" && !Number(customer.job_count || 0) ? `<span class="badge existing-customer-badge" title="${escapeHtml(localeText("The customer is active but has no job. There is nothing to put the work on, nothing to budget, and an invoice can only be written straight on the customer - where neither the job list nor its figures will ever see it.", "Kunden er aktiv, men har ingen opgave. Der er intet at lægge arbejdet på, intet at budgettere, og en faktura kan kun skrives direkte på kunden - hvor hverken opgavelisten eller dens tal nogensinde ser den."))}">${escapeHtml(localeText("No job", "Ingen opgave"))}</span>` : ""}<small class="customer-contact">${escapeHtml(customer.phone || "\u2014")}${customer.email ? ` \u00b7 ${escapeHtml(customer.email)}` : ""}</small><small>${localeText("Contact created", "Kontakt oprettet")} ${escapeHtml(String(customer.created_at || "").slice(0, 10))}</small></div></td>
      <td>${escapeHtml(customer.work_address || customer.billing_address || "—")}</td>
      <td><select class="customer-status-select" data-status-select data-id="${escapeHtml(customer.public_id)}" aria-label="${escapeHtml(localeText("Customer status", "Kundestatus"))}"><option value="active"${customer.engagement_status !== "completed" ? " selected" : ""}>${escapeHtml(localeText("Active", "Aktiv"))}</option><option value="completed"${customer.engagement_status === "completed" ? " selected" : ""}>${escapeHtml(localeText("Completed", "Afsluttet"))}</option></select></td>
      <td><strong>${Number(customer.lead_count || 0)}</strong></td>
      <td><strong>${Number(customer.invoice_count || 0)}</strong></td>
      <td class="num">${escapeHtml(formatMoney(Number(customer.invoiced_net_ex_vat_minor || 0)))}</td>
      <td class="num">${uninvoicedCell(customer)}</td>
      <td class="num"><strong>${escapeHtml(formatMoney(Number(customer.total_value_ex_vat_minor || 0)))}</strong></td>
      <td class="num">${amountWithVat(customer.outstanding_minor, customer.outstanding_ex_vat_minor)}</td>
      <td>${escapeHtml(formatDateTime(customer.last_activity_at))}</td>
    </tr>`;
      },
    )
    .join("");
}

/*
 * Saetter kundens status, og spoerger foerst hvis en opgave stadig er aaben.
 *
 * Opgaven forsvinder ikke af at kunden lukkes - men den holder op med at
 * ligge oeverst, og dens budget bliver ved at staa i tallene som arbejde,
 * der venter paa en regning. Derfor skal det siges hoejt, og med opgavens
 * nummer, saa der ikke skal ledes efter den.
 *
 * Serveren naevner de aabne opgaver i sit afslag, saa spoergsmaalet kan
 * navngive dem. Samme form som den dobbelte opgave.
 */
async function updateCustomerEngagementStatus(publicId, status) {
  const customer = customers.find((item) => item.public_id === publicId);
  const previous = customer?.engagement_status || "active";
  if (customer) customer.engagement_status = status;
  let openJobs = null;
  const send = (body) =>
    request(`/customers/${publicId}?compact=1`, {
      method: "PATCH",
      body: JSON.stringify(body),
      successMessage: localeText("Customer status updated.", "Kundestatus opdateret."),
      onErrorData: (data) => {
        if (data?.code === "customer_open_jobs") openJobs = data?.data || data;
      },
    });
  try {
    try {
      await send({ engagement_status: status });
    } catch (error) {
      if (!openJobs) throw error;
      const list = (openJobs.open_jobs || [])
        .map((job) => "\u2022 " + [job.job_number, job.title].filter(Boolean).join("  "))
        .join("\n");
      /*
       * Det var et spoergsmaal foer, og det kunne besvares med ja. Nu er det et
       * afslag: tallene regner med, at en lukket kunde ikke har levende
       * arbejde, saa en aaben opgave bag en lukket kunde er arbejde, ingen kan
       * se vaerdien af. Opgaverne naevnes med nummer, saa der ikke skal ledes.
       */
      throw new Error(
        localeText(
          `The customer has open jobs and cannot be completed:\n\n${list}\n\nClose them first.`,
          `Kunden har åbne opgaver og kan ikke afsluttes:\n\n${list}\n\nLuk dem først.`,
        ),
      );
    }
    renderCustomers();
  } catch (e) {
    if (customer) customer.engagement_status = previous;
    renderCustomers();
    throw e;
  }
}

function fillCustomer(customerPayload) {
  activeCustomer = customerPayload;
  const customer = customerPayload.customer || {};
  const summary = customerPayload.summary || {};
  const form = $("#customer-detail-form");
  $("#customer-detail-title").textContent = customer.name || localeText("Customer", "Kunde");
  $("#customer-detail-meta").textContent =
    localeText(`Contact created ${formatDateTime(customer.created_at)} · last updated ${formatDateTime(customer.updated_at)}`, `Kontakt oprettet ${formatDateTime(customer.created_at)} · senest opdateret ${formatDateTime(customer.updated_at)}`);
  formValue(form, "public_id", customer.public_id);
  fillContactFields(form, customer);
  const udeladt = form.elements.excluded_from_figures;
  if (udeladt) udeladt.checked = Boolean(customer.excluded_from_figures);
  const responsibleUsers = Array.isArray(customer.responsible_users)
    ? customer.responsible_users
    : [];
  const responsibleContainer = $("#customer-responsible-users");
  if (responsibleContainer) {
    responsibleContainer.innerHTML = responsibleUsers.length
      ? responsibleUsers
          .map(
            (user) =>
              `<span class="responsible-chip">${escapeHtml(user.name || `User ${user.id}`)}</span>`,
          )
          .join("")
      : `<span class="muted small">${escapeHtml(localeText("No responsible user found.", "Ingen ansvarlig fundet."))}</span>`;
  }
  /*
   * The same people are often a customer twice on purpose - privately and
   * through their company. Those are two customers with two sets of enquiries
   * and two sets of books, so nothing is merged; this line is how someone who
   * opened the wrong one finds the other.
   */
  const relatedCustomers = customerPayload.related_customers || [];
  const relatedBox = $("#customer-related-customers");
  if (relatedBox) {
    relatedBox.hidden = relatedCustomers.length === 0;
    relatedBox.innerHTML = relatedCustomers.length
      ? `<span class="muted small">${escapeHtml(
          localeText("Also a customer as", "Ogs\u00e5 kunde som"),
        )}</span>${relatedCustomers
          .map(
            (other) =>
              `<button type="button" class="customer-related-link" data-customer-id="${escapeHtml(
                other.public_id,
              )}">${escapeHtml(other.name || localeText("Customer", "Kunde"))}${
                other.is_company
                  ? ` <span class="customer-related-kind">${escapeHtml(localeText("business", "erhverv"))}</span>`
                  : ` <span class="customer-related-kind">${escapeHtml(localeText("private", "privat"))}</span>`
              }</button>`,
          )
          .join("")}`
      : "";
  }
  $("#customer-summary").innerHTML = [
    [localeText("Enquiries", "Henvendelser"), Number(summary.lead_count || 0)],
    [localeText("Won", "Vundne"), Number(summary.won_lead_count || 0)],
    [localeText("Invoices", "Fakturaer"), Number(summary.invoice_count || 0)],
    [localeText("Outstanding (excl. VAT)", "Udestående (ekskl. moms)"), formatMoney(summary.outstanding_ex_vat_minor ?? summary.outstanding_minor ?? 0)],
  ]
    .map(
      ([label, value]) =>
        `<div class="stat"><span class="muted">${escapeHtml(String(label))}</span><strong>${escapeHtml(String(value))}</strong></div>`,
    )
    .join("");
  const invoicedByLead = invoicedTotalsByLead(customerPayload.invoices || []);
  const customerLeads = customerPayload.leads || [];
  $("#customer-leads-empty").hidden = customerLeads.length !== 0;
  $("#customer-lead-rows").innerHTML = customerLeads
    .map(
      (lead) =>
        `<tr class="customer-related-row" data-lead-id="${escapeHtml(lead.public_id)}" tabindex="0"><td><strong>${escapeHtml(lead.subject || "")}</strong></td><td><span class="badge">${escapeHtml(labelForStatus(lead.status))}</span>${lead.archived ? ` <span class="badge existing-customer-badge">${escapeHtml(localeText("Archived", "Arkiveret"))}</span>` : ""}</td><td>${escapeHtml(labelForSource(lead.source))}</td><td>${escapeHtml(formatDateTime(lead.created_at))}</td><td class="num">${leadValueCell(lead, invoicedByLead)}</td></tr>`,
    )
    .join("");
  void loadDocuments("customer");
  resetCustomerActionEditor();
  syncCustomerAddActionButton();
  renderCustomerActions(customerPayload.actions || []);
  renderCustomerTimeline(customerPayload.timeline || []);
  const customerInvoices = customerPayload.invoices || [];
  $("#customer-detail-invoices").innerHTML = customerInvoices.length
    ? customerInvoices
        .map(
          (invoice) =>
            `<button type="button" class="customer-invoice-item" data-invoice-id="${escapeHtml(invoice.public_id)}"><span><strong>${escapeHtml(invoice.invoice_number || localeText("Invoice draft", "Fakturakladde"))}</strong><small>${escapeHtml(invoiceDisplayStatusLabel(invoice))} · ${escapeHtml(invoice.origin?.subject || localeText("No enquiry reference", "Uden henvendelsesreference"))}${invoice.due_date ? ` · ${localeText("Due", "Forfalder")} ${escapeHtml(invoice.due_date)}` : ""}</small></span><span class="customer-invoice-total">${escapeHtml(formatMoney(invoice.total_minor || 0))}</span></button>`,
        )
        .join("")
    : `<p class="muted small">${localeText("The customer has no invoices yet.", "Kunden har ingen fakturaer endnu.")}</p>`;
  const undoConversionButton = $("#undo-customer-conversion");
  if (undoConversionButton) {
    undoConversionButton.hidden = !Boolean(customer.can_undo_conversion);
    undoConversionButton.dataset.customerId = String(customer.public_id || "");
  }
  $("#customer-detail-loading").hidden = true;
  form.hidden = false;
  offerJobForCustomer(customerPayload);
}

/* Kunder, der er blevet spurgt i denne session. Spoergsmaalet staar ved magt,
   saa laenge der ingen opgave er, men det skal stilles én gang - ikke hver gang
   kortet aabnes. */
const jobOfferAsked = new Set();

/**
 * En aktiv kunde uden en eneste opgave.
 *
 * Der er intet at laegge arbejdet paa og intet at budgettere, og en faktura kan
 * kun skrives direkte paa kunden - hvor hverken opgavelisten eller dens tal
 * nogensinde ser den. Derfor spoerges der, naar kortet aabnes, og et ja gaar
 * direkte videre til opgaveformularen med kunden udfyldt.
 *
 * Afsluttede kunder spoerges ikke. Der kommer ikke mere paa dem, og en opgave
 * kan heller ikke oprettes paa dem.
 */
function offerJobForCustomer(customerPayload) {
  const customer = customerPayload?.customer || {};
  const id = String(customer.public_id || "");
  if (!id || jobOfferAsked.has(id)) return;
  if (String(customer.engagement_status || "active") === "completed") return;
  if ((Array.isArray(customerPayload?.jobs) ? customerPayload.jobs : []).length) return;
  jobOfferAsked.add(id);
  const ask = window.confirm(
    localeText(
      "This customer has no job.\n\nThere is nothing to put the work on and nothing to budget, and an invoice can only be written straight on the customer.\n\nCreate a job now?",
      "Denne kunde har ingen opgave.\n\nDer er intet at lægge arbejdet på og intet at budgettere, og en faktura kan kun skrives direkte på kunden.\n\nVil du oprette en?",
    ),
  );
  if (ask) $("#customer-new-job")?.click();
}

/* Jump to the other customer record for the same people. */
document.addEventListener("click", (event) => {
  const link = event.target.closest?.(".customer-related-link");
  if (!link?.dataset.customerId) return;
  void openCustomer(link.dataset.customerId);
});

async function openCustomer(publicId) {
  const dialog = $("#customer-dialog");
  const form = $("#customer-detail-form");
  form.hidden = true;
  $("#customer-detail-loading").hidden = false;
  $("#customer-detail-loading").textContent = localeText("Loading customer record…", "Indlæser kundekort…");
  $("#customer-detail-error").hidden = true;
  $("#customer-save-status").textContent = "";
  if (!dialog.open) dialog.showModal();
  try {
    fillCustomer(await request(`/customers/${publicId}`));
  } catch (exception) {
    $("#customer-detail-loading").textContent = exception.message;
  }
}

async function saveCustomer(form, shouldClose) {
  const raw = Object.fromEntries(new FormData(form));
  const error = $("#customer-detail-error");
  const buttons = Array.from(form.querySelectorAll('button[type="submit"]'));
  error.hidden = true;
  $("#customer-save-status").textContent = localeText("Saving…", "Gemmer…");
  buttons.forEach((button) => (button.disabled = true));
  try {
    const response = await request(`/customers/${raw.public_id}`, {
      method: "PATCH",
      body: JSON.stringify({
        ...readContactFields(form),
        excluded_from_figures: Boolean(form.elements.excluded_from_figures?.checked),
      }),
    });
    const updatedCustomer = response.customer || {};
    activeCustomer = response;
    const customerIndex = customers.findIndex(
      (customer) => customer.public_id === raw.public_id,
    );
    if (customerIndex >= 0) {
      customers[customerIndex] = { ...customers[customerIndex], ...updatedCustomer };
    }
    /*
     * Det rettede navn ind i begge hylder, ikke kun den viste.
     *
     * Her stod kun "leads = leads.map(...)". Da filtrets tal gjorde det
     * noedvendigt at holde de arkiverede ved siden af, blev 'leads' den
     * kopi, skaermen viser, og en rettelse kun i den ville vaere vaek igen
     * ved naeste optegning.
     */
    const medRettetKontakt = (liste) =>
      liste.map((lead) =>
        lead?.contact?.public_id === raw.public_id
          ? { ...lead, contact: { ...lead.contact, ...updatedCustomer } }
          : lead,
      );
    leads = medRettetKontakt(leads);
    henvendelsesSaet = {
      aktive: medRettetKontakt(henvendelsesSaet.aktive),
      arkiverede: medRettetKontakt(henvendelsesSaet.arkiverede),
    };
    fillCustomer(activeCustomer);
    renderCustomers();
    renderCustomerStats();
    renderLeads();
    renderDashboardTables();
    $("#customer-save-status").textContent = localeText("Saved", "Gemt");
    if (shouldClose) $("#customer-dialog").close();
  } catch (exception) {
    $("#customer-save-status").textContent = "";
    error.textContent = exception.message;
    error.hidden = false;
    error.scrollIntoView({ block: "nearest", behavior: "smooth" });
  } finally {
    buttons.forEach((button) => (button.disabled = false));
  }
}

function toDateTimeLocal(value) {
  if (!value) return "";
  return String(value).replace(" ", "T").slice(0, 16);
}

// ---------------------------------------------------------------------------
// Customer identity and addresses
//
// A contact is either a private individual or a company. Company records carry
// a company name, a VAT number and a contact person; the company name is what
// the rest of the app shows as the customer's name, so renaming a company
// renames it on its enquiries, invoices and PDFs too.
//
// Addresses are held as street, postcode, city and country. The server keeps
// the composed free-text field it has always stored in step with those parts,
// which is what existing documents and the accounting export still read.
// ---------------------------------------------------------------------------
const CONTACT_IDENTITY_FIELDS = [
  "customer_type",
  "name",
  "company_name",
  "cvr",
  "contact_person",
  "email",
  "phone",
];
const ADDRESS_PREFIXES = ["work", "billing"];
const ADDRESS_SUFFIXES = ["address", "street", "postcode", "city", "country"];
const CONTACT_ADDRESS_FIELDS = ADDRESS_PREFIXES.flatMap((prefix) =>
  ADDRESS_SUFFIXES.map((suffix) => `${prefix}_${suffix}`),
);
const CONTACT_FIELDS = [...CONTACT_IDENTITY_FIELDS, ...CONTACT_ADDRESS_FIELDS];

// ISO 3166-1 alpha-2. The names are resolved by the browser, so they follow
// the user's own language without shipping a translation table.
const COUNTRY_CODES =
  "AD AE AF AG AI AL AM AO AQ AR AS AT AU AW AX AZ BA BB BD BE BF BG BH BI BJ BL BM BN BO BQ BR BS BT BV BW BY BZ CA CC CD CF CG CH CI CK CL CM CN CO CR CU CV CW CX CY CZ DE DJ DK DM DO DZ EC EE EG EH ER ES ET FI FJ FK FM FO FR GA GB GD GE GF GG GH GI GL GM GN GP GQ GR GS GT GU GW GY HK HM HN HR HT HU ID IE IL IM IN IO IQ IR IS IT JE JM JO JP KE KG KH KI KM KN KP KR KW KY KZ LA LB LC LI LK LR LS LT LU LV LY MA MC MD ME MF MG MH MK ML MM MN MO MP MQ MR MS MT MU MV MW MX MY MZ NA NC NE NF NG NI NL NO NP NR NU NZ OM PA PE PF PG PH PK PL PM PN PR PS PT PW PY QA RE RO RS RU RW SA SB SC SD SE SG SH SI SJ SK SL SM SN SO SR SS ST SV SX SY SZ TC TD TF TG TH TJ TK TL TM TN TO TR TT TV TW TZ UA UG UM US UY UZ VA VC VE VG VI VN VU WF WS XK YE YT ZA ZM ZW".split(
    " ",
  );

let countryNamesCache = null;
function countryName(code) {
  if (!countryNamesCache) {
    try {
      countryNamesCache = new Intl.DisplayNames([documentLocaleTag()], {
        type: "region",
      });
    } catch (error) {
      countryNamesCache = { of: (value) => value };
    }
  }
  try {
    return countryNamesCache.of(code) || code;
  } catch (error) {
    return code;
  }
}

function documentLocaleTag() {
  return localeText("en", "da");
}

// Sorted by name in the reader's own language, with the company's own country
// pinned to the top since most customers share it.
let countryOptionsCache = "";
let countryOptionsCacheKey = "";
function countryOptionsHtml() {
  const home = String(companySettings.country || config.economic?.country || "")
    .trim()
    .toUpperCase();
  const cacheKey = `${home}|${documentLocaleTag()}`;
  if (countryOptionsCache && countryOptionsCacheKey === cacheKey) return countryOptionsCache;
  countryOptionsCacheKey = cacheKey;
  const entries = COUNTRY_CODES.map((code) => ({ code, name: countryName(code) })).sort(
    (a, b) => a.name.localeCompare(b.name, documentLocaleTag()),
  );
  const pinned = entries.filter((entry) => entry.code === home);
  const rest = entries.filter((entry) => entry.code !== home);
  countryOptionsCache = [
    `<option value="">${escapeHtml(localeText("Not stated", "Ikke angivet"))}</option>`,
    ...[...pinned, ...rest].map(
      (entry) => `<option value="${entry.code}">${escapeHtml(entry.name)}</option>`,
    ),
  ].join("");
  return countryOptionsCache;
}

// Called after settings are saved: the pinned country may have changed, so the
// options have to be rebuilt rather than left as they were first rendered.
function refreshCountrySelects() {
  countryOptionsCache = "";
  document.querySelectorAll("select[data-country-select]").forEach((select) => {
    delete select.dataset.countryFilled;
  });
  fillCountrySelects();
}

/**
 * Keeps the two branding colours together when the user wants one colour.
 *
 * No new setting: the checkbox simply reflects whether the two are already the
 * same, so the state survives a reload without anything being stored, and
 * editing the accent by hand quietly breaks the link rather than fighting the
 * user. The checkbox has no name, so it never reaches the server.
 */
function bindBrandColorLink() {
  const link = $("#brand-colors-linked");
  const form = $("#settings-form");
  if (!link || !form || link.dataset.bound === "1") return;
  const primary = form.elements.namedItem("primary_color");
  const accent = form.elements.namedItem("accent_color");
  if (!primary || !accent) return;
  link.dataset.bound = "1";
  link.addEventListener("change", () => {
    if (link.checked) accent.value = primary.value;
  });
  primary.addEventListener("input", () => {
    if (link.checked) accent.value = primary.value;
  });
  accent.addEventListener("input", () => {
    if (accent.value !== primary.value) link.checked = false;
  });
}

function syncBrandColorLink() {
  const link = $("#brand-colors-linked");
  const form = $("#settings-form");
  if (!link || !form) return;
  const primary = form.elements.namedItem("primary_color");
  const accent = form.elements.namedItem("accent_color");
  if (!primary || !accent) return;
  link.checked = primary.value.toLowerCase() === accent.value.toLowerCase();
}

function fillCountrySelects(root = document) {
  root.querySelectorAll("select[data-country-select]").forEach((select) => {
    if (select.dataset.countryFilled === "1") return;
    const current = select.value;
    select.innerHTML = countryOptionsHtml();
    select.value = current;
    select.dataset.countryFilled = "1";
  });
}

// The company's own country, chosen in settings. Applied to address fields that
// have no country yet — never to one a record already states, so an existing
// foreign address is left alone.
function defaultCountryCode() {
  return String(companySettings.country || config.economic?.country || "")
    .trim()
    .toUpperCase();
}

function applyDefaultCountry(form) {
  const code = defaultCountryCode();
  if (!code || !form) return;
  ["work_country", "billing_country"].forEach((field) => {
    const select = form.elements?.namedItem?.(field);
    if (select && !String(select.value || "").trim()) select.value = code;
  });
}

// Shows the fields that belong to the chosen type, and moves the "required"
// mark with them: a company is identified by its company name, a private
// customer by their name, and the browser must not block a submit on a field
// nobody can see.
function applyCustomerType(form) {
  if (!form || !form.elements.customer_type) return;
  const type = customerTypeOf(form) === "company" ? "company" : "private";
  const isCompany = type === "company";
  form.querySelectorAll(".identity-company").forEach((node) => {
    node.hidden = !isCompany;
  });
  form.querySelectorAll(".identity-private").forEach((node) => {
    node.hidden = isCompany;
  });
  const name = form.elements.name;
  const companyName = form.elements.company_name;
  if (name) name.required = !isCompany;
  if (companyName) companyName.required = isCompany;
}

function customerTypeOf(form) {
  const field = form.elements.customer_type;
  if (!field) return "private";
  if (field instanceof RadioNodeList || typeof field.value === "string") {
    return String(field.value || "private");
  }
  return "private";
}

function setCustomerType(form, type) {
  const field = form.elements.customer_type;
  if (!field) return;
  const wanted = type === "company" ? "company" : "private";
  const radios = form.querySelectorAll('input[name="customer_type"]');
  if (radios.length) {
    radios.forEach((radio) => {
      radio.checked = radio.value === wanted;
    });
  } else {
    field.value = wanted;
  }
}

function fillContactFields(form, contact) {
  if (!form) return;
  const data = contact || {};
  fillCountrySelects(form);
  setCustomerType(form, String(data.customer_type || "") === "company" ? "company" : "private");
  CONTACT_FIELDS.filter((field) => field !== "customer_type").forEach((field) => {
    const element = contactElement(form, field);
    if (element) element.value = data[field] ?? "";
  });
  applyCustomerType(form);
  refreshBillingSameAsWork(form);
  setVatLookupStatus(form, "");
}

// Only the fields this particular form actually has: the invoice dialog has no
// contact person, the quote dialog has addresses but no identity.
function readContactFields(form) {
  const payload = {};
  if (!form) return payload;
  CONTACT_FIELDS.forEach((field) => {
    if (field === "customer_type") {
      if (form.elements.customer_type) payload.customer_type = customerTypeOf(form);
      return;
    }
    const element = contactElement(form, field);
    if (element) payload[field] = String(element.value ?? "");
  });
  return payload;
}

// Some dialogs still spell the phone field "Phone", the name it has carried
// since the first release; look for both rather than renaming stored data.
function contactElement(form, field) {
  return (
    form.elements.namedItem(field) ||
    (field === "phone" ? form.elements.namedItem("Phone") : null)
  );
}

function setVatLookupStatus(form, message, tone = "muted") {
  const status = form?.querySelector(".vat-lookup-status");
  if (!status) return;
  status.textContent = message;
  status.classList.toggle("error", tone === "error");
  status.classList.toggle("warn", tone === "warn");
  status.classList.toggle("ok", tone === "ok");
}

// Fills the company name and address from the EU VAT register. Never clears a
// field the user already filled in — a lookup helps, it does not overwrite.
async function lookupVatNumber(form, button) {
  const input = form?.elements?.cvr;
  if (!input) return;
  const vatNumber = String(input.value || "").trim();
  if (!vatNumber) {
    setVatLookupStatus(form, localeText("Enter a VAT number first.", "Indtast et momsnummer først."), "error");
    return;
  }
  const country = String(form.elements.billing_country?.value || form.elements.work_country?.value || "");
  if (button) button.disabled = true;
  setVatLookupStatus(form, localeText("Looking up…", "Slår op…"));
  try {
    const result = await request(
      `/vat-lookup?vat_number=${encodeURIComponent(vatNumber)}&country=${encodeURIComponent(country)}`,
      { feedback: false },
    );
    if (!result.valid && !result.cvr_found) {
      setVatLookupStatus(form, vatLookupMessage(result), "error");
      return;
    }
    if (result.details_withheld) {
      setVatLookupStatus(
        form,
        localeText(
          "The VAT number is valid, but this country does not disclose the company name and address.",
          "Momsnummeret er gyldigt, men dette land oplyser ikke firmanavn og adresse.",
        ),
        "ok",
      );
      return;
    }
    const setIfEmpty = (field, value) => {
      const element = form.elements.namedItem(field);
      if (element && !String(element.value || "").trim() && value) element.value = value;
    };
    setIfEmpty("company_name", result.company_name);
    ADDRESS_PREFIXES.forEach((prefix) => {
      setIfEmpty(`${prefix}_street`, result.street);
      setIfEmpty(`${prefix}_postcode`, result.postcode);
      setIfEmpty(`${prefix}_city`, result.city);
      setIfEmpty(`${prefix}_country`, result.country === "EL" ? "GR" : result.country);
    });
    setVatLookupStatus(
      form,
      result.valid
        ? localeText(`Found: ${result.company_name}`, `Fundet: ${result.company_name}`)
        : vatLookupMessage(result),
      result.valid ? "ok" : "warn",
    );
  } catch (error) {
    setVatLookupStatus(form, localeText("The lookup failed.", "Opslaget mislykkedes."), "error");
  } finally {
    if (button) button.disabled = false;
  }
}

// The lookup runs on the server, so its messages are translated here, where
// the interface language lives. The server's own text is the fallback.
function vatLookupMessage(result) {
  switch (String(result.error_code || "")) {
    case "missing":
      return localeText("Enter a VAT number first.", "Indtast et momsnummer først.");
    case "cvr_only":
      return localeText(
        `${result.company_name} is in the Danish CVR register but has no VAT number. Name and address have been filled in — invoice without VAT only if that is actually agreed.`,
        `${result.company_name} står i CVR, men har intet momsnummer. Navn og adresse er udfyldt — fakturér kun uden moms, hvis det rent faktisk er aftalt.`,
      );
    case "cvr_ceased":
      return localeText(
        `${result.company_name} is in the Danish CVR register but has ceased trading. Name and address have been filled in — check before invoicing.`,
        `${result.company_name} står i CVR, men er ophørt. Navn og adresse er udfyldt — tjek det, før der faktureres.`,
      );
    case "not_supported":
      return localeText(
        "Automatic lookup only works for EU VAT numbers — fill the fields in by hand.",
        "Automatisk opslag virker kun for momsnumre i EU — udfyld felterne i hånden.",
      );
    case "unreachable":
      return localeText(
        "The VAT register could not be reached. Try again, or fill the fields in by hand.",
        "Momsregistret kunne ikke nås. Prøv igen, eller udfyld felterne i hånden.",
      );
    case "http_error":
    case "unreadable":
      return localeText(
        "The VAT register gave an unexpected answer. Try again later.",
        "Momsregistret svarede uventet. Prøv igen senere.",
      );
    case "not_registered":
      return localeText(
        "That VAT number is not registered in the EU VAT register.",
        "Momsnummeret findes ikke i EU's momsregister.",
      );
    default:
      return result.error || localeText("The VAT number was not found.", "Momsnummeret blev ikke fundet.");
  }
}

// One delegated listener for every dialog, so forms opened later are covered.
document.addEventListener("click", (event) => {
  const button = event.target.closest?.(".vat-lookup");
  if (!button) return;
  event.preventDefault();
  lookupVatNumber(button.closest("form"), button);
});

document.addEventListener("change", (event) => {
  const target = event.target;
  if (target?.name !== "customer_type") return;
  applyCustomerType(target.closest("form"));
});

// The address exactly as the server will compose it from the split fields.
function composeAddressPreview(form, prefix = "billing") {
  const value = (name) => String(form.elements[`${prefix}_${name}`]?.value ?? "").trim();
  const street = value("street");
  const locality = [value("postcode"), value("city")].filter(Boolean).join(" ");
  const composed = [street, locality].filter(Boolean).join("\n");
  return composed || String(form.elements[`${prefix}_address`]?.value ?? "");
}

// Browsers offer to save an address when a form that looks like one has values
// and then goes away — which is what closing a customer record looks like.
// autocomplete="off" does not stop it: Chromium deliberately ignores that hint
// on address forms. Clearing the fields on close does, because there is then no
// address left to import. It also keeps one record's details from lingering in
// a dialog that is reopened for another.
const ADDRESS_BEARING_DIALOGS = [
  "#customer-create-dialog",
  "#lead-dialog",
  "#quote-dialog",
  "#detail-dialog",
  "#customer-dialog",
  "#invoice-dialog",
  "#job-dialog",
];

// Chromium and Edge only offer to store an address when the browser itself
// performs a form submission. Every form below already sends its data with
// fetch() and calls preventDefault() in its submit handler, but the submit
// event is still browser-initiated, so autofill counts it as a completed
// address form and offers to remember the customer. Cancelling the activation
// and raising a synthetic SubmitEvent instead keeps every existing handler,
// every submit button and the Enter key working while removing the signal
// autofill needs. autocomplete="off" cannot do this: Chromium deliberately
// ignores it on address fields. Note that these are form ids, not dialog ids —
// #settings-form is a settings section, not a dialog.
const ADDRESS_BEARING_FORMS = [
  "#settings-form",
  "#customer-create-form",
  "#lead-form",
  "#detail-form",
  "#customer-detail-form",
  "#quote-form",
  "#invoice-form",
  "#job-form",
];

function neutraliseAddressFormSubmission() {
  ADDRESS_BEARING_FORMS.forEach((selector) => {
    const form = $(selector);
    if (!form) return;
    // Bubble phase, so click handlers on the button itself still run first and
    // may still cancel the save the way they do today.
    form.addEventListener("click", (event) => {
      if (event.defaultPrevented || event.button !== 0) return;
      const button = event.target?.closest?.(
        'button[type="submit"], input[type="submit"]',
      );
      if (!button || button.form !== form || button.disabled) return;
      // Cancels the browser's submission; the default action has not run yet.
      event.preventDefault();
      if (typeof form.reportValidity === "function" && !form.reportValidity()) return;
      try {
        form.dispatchEvent(
          new SubmitEvent("submit", {
            bubbles: true,
            cancelable: true,
            submitter: button,
          }),
        );
      } catch (error) {
        // No SubmitEvent constructor: fall back to a real submission rather
        // than leaving the button dead. The autofill prompt is the lesser evil.
        form.requestSubmit?.(button);
      }
    });
  });
}

function clearAddressFieldsOnClose() {
  ADDRESS_BEARING_DIALOGS.forEach((selector) => {
    const dialog = $(selector);
    if (!dialog) return;
    dialog.addEventListener("close", () => {
      dialog.querySelectorAll("form").forEach((form) => {
        try {
          form.reset();
        } catch (error) {
          /* A form mid-teardown must not break closing the dialog. */
        }
        // reset() restores the markup defaults, which for fields filled from
        // the server is whatever the HTML said — usually empty, but be explicit.
        CONTACT_FIELDS.concat(["customer_name", "customer_email"]).forEach((field) => {
          const element = form.elements?.namedItem?.(field);
          if (element && "value" in element) element.value = "";
        });
        // reset() restores values but not the state applyBillingSameAsWork set,
        // which would otherwise leave the next record's billing address locked.
        applyBillingSameAsWork(form);
      });
    });
  });
}

// A billing address that simply follows the work address. The checkbox is not
// stored: on load it is ticked when the two addresses already match, which is
// both true and one less field to keep in sync on the server.
const ADDRESS_PART_SUFFIXES = ["street", "postcode", "city", "country"];

function workAddressParts(form) {
  return ADDRESS_PART_SUFFIXES.map((suffix) =>
    String(form.elements[`work_${suffix}`]?.value ?? "").trim(),
  );
}

function billingAddressParts(form) {
  return ADDRESS_PART_SUFFIXES.map((suffix) =>
    String(form.elements[`billing_${suffix}`]?.value ?? "").trim(),
  );
}

function copyWorkAddressToBilling(form) {
  ADDRESS_PART_SUFFIXES.forEach((suffix) => {
    const from = form.elements[`work_${suffix}`];
    const to = form.elements[`billing_${suffix}`];
    if (from && to) to.value = from.value;
  });
}

// Disabled controls are skipped by FormData, and readContactFields reads the
// elements directly, so the copied values are still submitted.
function applyBillingSameAsWork(form) {
  const checkbox = form?.elements?.billing_separate_from_work;
  if (!checkbox) return;
  // Nothing to mirror without a work address (the invoice dialog has none);
  // hide the option rather than locking fields for no reason.
  const wrapper = checkbox.closest(".address-same-as");
  if (!form.elements.work_street) {
    checkbox.checked = false;
    if (wrapper) wrapper.hidden = true;
    return;
  }
  if (wrapper) wrapper.hidden = false;
  const fieldset = form.querySelector('[data-address="billing"]');
  const separate = checkbox.checked;
  const mirrored = !separate;
  if (mirrored) copyWorkAddressToBilling(form);
  ADDRESS_PART_SUFFIXES.forEach((suffix) => {
    const field = form.elements[`billing_${suffix}`];
    if (!field) return;
    if (field.tagName === "SELECT") {
      // readOnly is a no-op on a select, so disable it. readContactFields reads
      // elements directly, so the copied value is still submitted.
      field.disabled = mirrored;
    } else {
      field.readOnly = mirrored;
    }
  });
  if (fieldset) fieldset.classList.toggle("is-mirrored", mirrored);
}

function syncBillingSameAsWork(form) {
  const checkbox = form?.elements?.billing_separate_from_work;
  if (!checkbox || checkbox.checked || !form.elements.work_street) return;
  copyWorkAddressToBilling(form);
}

// Ticked when the addresses already match and at least one of them says
// something, so an empty pair does not look deliberately mirrored.
function refreshBillingSameAsWork(form) {
  const checkbox = form?.elements?.billing_separate_from_work;
  if (!checkbox) return;
  const work = workAddressParts(form);
  const billing = billingAddressParts(form);
  const hasBilling = billing.some(Boolean);
  checkbox.checked = hasBilling && work.join("\u0000") !== billing.join("\u0000");
  applyBillingSameAsWork(form);
}

document.addEventListener("change", (event) => {
  const target = event.target;
  if (target?.name === "billing_separate_from_work") {
    applyBillingSameAsWork(target.closest("form"));
    return;
  }
  if (typeof target?.name === "string" && target.name.startsWith("work_")) {
    syncBillingSameAsWork(target.closest("form"));
  }
});

document.addEventListener("input", (event) => {
  const target = event.target;
  if (typeof target?.name === "string" && target.name.startsWith("work_")) {
    syncBillingSameAsWork(target.closest("form"));
  }
});

function formValue(form, name, value) {
  const field = form.elements.namedItem(name);
  if (field) field.value = value ?? "";
}

// Shared markup for one action row, used both on the enquiry card
// (#lead-actions-list) and the customer card (#customer-actions-list).
// A customer's actions can originate from several different enquiries, so
// each row carries its own data-lead-id to know which enquiry to PATCH —
// actions used to be read-only there, which meant a "Planned" action could
// never be edited, completed or corrected again once its enquiry became a
// customer.
function buildActionItemHtml(action, { extraItemClass = "", extraBodyClass = "", showOrigin = false } = {}) {
  const completed = Boolean(action.completed);
  const statusLabel = completed
    ? localeText("Completed", "Udført")
    : localeText("Planned", "Planlagt");
  const note = String(action.note || "");
  const origin = showOrigin && action.lead_subject
    ? `<div class="lead-action-provenance muted small">${escapeHtml(localeText("From enquiry", "Fra henvendelse"))}: ${escapeHtml(action.lead_subject)}</div>`
    : "";
  return `<details class="lead-action-item${extraItemClass}${completed ? " is-completed" : ""}" data-action-id="${escapeHtml(action.public_id)}"${action.lead_public_id ? ` data-lead-id="${escapeHtml(action.lead_public_id)}"` : ""}>
    <summary>
      <span class="lead-action-summary-main"><strong>${escapeHtml(action.title || labelForActionType(action.action_type))}</strong><span>${escapeHtml(formatDateTime(action.scheduled_at))}${showOrigin && action.lead_subject ? ` · ${escapeHtml(action.lead_subject)}` : ""}</span></span>
      <span class="lead-action-summary-meta"><span class="action-state ${completed ? "is-completed" : "is-planned"}">${escapeHtml(statusLabel)}</span><span class="lead-action-chevron" aria-hidden="true"></span></span>
    </summary>
    <div class="lead-action-body${extraBodyClass}">
      <div class="lead-action-fields">
        <label>${escapeHtml(localeText("Action", "Handling"))}<select data-action-field="action_type"${completed ? " disabled" : ""}>${actionTypeOptions(action.action_type)}</select></label>
        <label>${escapeHtml(localeText("Date and time", "Dato og tidspunkt"))}<input data-action-field="scheduled_at" type="datetime-local" value="${escapeHtml(toDateTimeLocal(action.scheduled_at))}"${completed ? " disabled" : ""}></label>
        <label class="full">${escapeHtml(localeText("Text / note", "Tekst / note"))}<textarea data-action-field="note" rows="3"${completed ? " disabled" : ""}>${escapeHtml(note)}</textarea></label>
      </div>
      ${origin}
      <div class="lead-action-foot">
        <span class="muted small">${completed && action.completed_at ? `${escapeHtml(localeText("Completed", "Udført"))} ${escapeHtml(formatDateTime(action.completed_at))}${action.completed_by_name ? ` · ${escapeHtml(action.completed_by_name)}` : ""}` : `${escapeHtml(localeText("Created", "Oprettet"))} ${escapeHtml(formatDateTime(action.created_at))}`}</span>
        <div class="lead-action-buttons">
          ${completed
            ? `<button type="button" class="secondary compact" data-action-op="reopen">${escapeHtml(localeText("Reopen", "Genåbn"))}</button>`
            : `<button type="button" class="secondary compact" data-action-op="complete">${escapeHtml(localeText("Mark completed", "Markér udført"))}</button><button type="button" class="secondary compact" data-action-op="save">${escapeHtml(localeText("Save changes", "Gem ændringer"))}</button>`}
          <button type="button" class="danger compact" data-action-op="delete">${escapeHtml(localeText("Delete", "Slet"))}</button>
        </div>
      </div>
      <p class="error lead-action-row-error" hidden></p>
    </div>
  </details>`;
}

function renderLeadActions(actions = []) {
  const list = $("#lead-actions-list");
  const empty = $("#lead-actions-empty");
  if (!list || !empty) return;
  const sorted = [...actions].sort((a, b) => {
    const byCreated = String(b.created_at || "").localeCompare(String(a.created_at || ""));
    return byCreated || String(b.public_id || "").localeCompare(String(a.public_id || ""));
  });
  empty.hidden = sorted.length !== 0;
  list.innerHTML = sorted.map((action) => buildActionItemHtml(action)).join("");
}

function renderCustomerActions(actions = []) {
  const list = $("#customer-actions-list");
  const empty = $("#customer-actions-empty");
  if (!list || !empty) return;
  const sorted = [...actions].sort((a, b) => String(b.created_at || "").localeCompare(String(a.created_at || "")));
  empty.hidden = sorted.length !== 0;
  list.innerHTML = sorted
    .map((action) =>
      buildActionItemHtml(action, {
        extraItemClass: " customer-action-item",
        extraBodyClass: " customer-action-body",
        showOrigin: true,
      }),
    )
    .join("");
}

function eventCategory(event) {
  if (String(event.event_type || "").startsWith("lead_action_") || event.event_type === "lead_action_added") {
    return localeText("Action", "Handling");
  }
  if (event.event_type === "note_added") return localeText("Internal note", "Intern note");
  return localeText("Activity", "Aktivitet");
}

/*
 * What an enquiry is worth, as the customer card should show it.
 *
 * An estimate is a guess, and it stops being the interesting number the moment
 * the work has been invoiced. So once there is an issued invoice on the
 * enquiry, the invoiced amount replaces the estimate and says so. Drafts do not
 * count - nothing has been invoiced until the document is issued - and credit
 * notes are included with their negative amount, so a credited job falls back
 * to showing nothing invoiced rather than money that was handed back.
 */
function invoicedTotalsByLead(invoices) {
  const totals = new Map();
  (invoices || []).forEach((invoice) => {
    if (!["finalized", "sent", "paid"].includes(String(invoice.status || ""))) return;
    const leadId = invoice.origin?.lead_public_id;
    if (!leadId) return;
    totals.set(leadId, (totals.get(leadId) || 0) + Number(invoice.total_minor || 0));
  });
  return totals;
}

function leadValueCell(lead, invoicedByLead) {
  const invoiced = invoicedByLead?.get(lead.public_id) || 0;
  if (invoiced > 0) {
    return `<strong>${escapeHtml(formatMoney(invoiced))}</strong><br><span class="muted small">${escapeHtml(
      localeText("Invoiced", "Faktureret"),
    )}</span>`;
  }
  const estimate = Number(lead.estimated_value_minor || 0);
  if (estimate > 0) {
    return `${escapeHtml(formatMoney(estimate))}<br><span class="muted small">${escapeHtml(
      localeText("Estimate", "Estimat"),
    )}</span>`;
  }
  return "—";
}

function renderCustomerTimeline(timeline = []) {
  const container = $("#customer-timeline");
  if (!container) return;
  container.innerHTML = timeline.length
    ? timeline
        .map((event) => {
          const provenance = event.lead_subject
            ? `<div class="timeline-origin">${escapeHtml(localeText("Enquiry", "Henvendelse"))}: ${escapeHtml(event.lead_subject)}</div>`
            : "";
          return `<article class="timeline-item">
            <strong>${escapeHtml(eventCategory(event))}</strong>
            ${provenance}
            <p>${escapeHtml(eventText(event))}</p>
            <div class="timeline-meta">${escapeHtml(event.actor_name || "System")} · ${escapeHtml(formatDateTime(event.created_at))}</div>
          </article>`;
        })
        .join("")
    : `<p class="muted">${escapeHtml(localeText("No activity yet.", "Ingen aktivitet endnu."))}</p>`;
}

function eventText(event) {
  const payload = event.payload || {};
  if (event.event_type === "mileage_trip_recorded" || event.event_type === "mileage_trip_updated") {
    const km = Number(payload.distance_km || 0).toLocaleString(undefined, { minimumFractionDigits: 1, maximumFractionDigits: 1 });
    const amount = Number(payload.reimbursement_amount || 0).toLocaleString(undefined, { minimumFractionDigits: 2, maximumFractionDigits: 2 });
    const verbEn = event.event_type === "mileage_trip_updated" ? "Mileage updated" : "Mileage recorded";
    const verbDa = event.event_type === "mileage_trip_updated" ? "Kørsel opdateret" : "Kørsel registreret";
    const reimbursement = Number(payload.reimbursement_amount || 0) > 0 ? ` · ${amount} ${payload.currency || "DKK"}` : "";
    return localeText(
      `${verbEn} · ${km} km${reimbursement}${payload.purpose ? ` · ${payload.purpose}` : ""}.`,
      `${verbDa} · ${km} km${reimbursement}${payload.purpose ? ` · ${payload.purpose}` : ""}.`,
    );
  }
  if (event.event_type === "lead_created")
    return localeText(
      `Enquiry created with status ${labelForStatus(payload.status)}.`,
      `Henvendelse oprettet med status ${labelForStatus(payload.status)}.`,
    );
  if (event.event_type === "status_changed")
    return localeText(
      `Status changed from ${labelForStatus(payload.from)} to ${labelForStatus(payload.to)}.`,
      `Status ændret fra ${labelForStatus(payload.from)} til ${labelForStatus(payload.to)}.`,
    );
  if (event.event_type === "archived")
    return localeText("Enquiry archived.", "Henvendelse arkiveret.");
  if (event.event_type === "unarchived")
    return localeText("Enquiry unarchived.", "Henvendelse afarkiveret.");
  if (event.event_type === "note_added")
    return payload.note || localeText("Internal note added.", "Intern note tilføjet.");
  if (event.event_type === "lead_action_added" || event.event_type === "lead_action_created")
    return payload.scheduled_at
      ? localeText(
          `${payload.title || labelForActionType(payload.action_type)} planned for ${formatDateTime(payload.scheduled_at)}.`,
          `${payload.title || labelForActionType(payload.action_type)} planlagt til ${formatDateTime(payload.scheduled_at)}.`,
        )
      : localeText("Action added.", "Handling tilføjet.");
  if (event.event_type === "lead_action_updated")
    return localeText(
      `${payload.title || labelForActionType(payload.action_type)} was updated${payload.scheduled_at ? ` · ${formatDateTime(payload.scheduled_at)}` : ""}.`,
      `${payload.title || labelForActionType(payload.action_type)} blev opdateret${payload.scheduled_at ? ` · ${formatDateTime(payload.scheduled_at)}` : ""}.`,
    );
  if (event.event_type === "lead_action_postponed")
    return localeText(
      `${payload.title || labelForActionType(payload.action_type)} was postponed to ${formatDateTime(payload.scheduled_at)}.`,
      `${payload.title || labelForActionType(payload.action_type)} blev udsat til ${formatDateTime(payload.scheduled_at)}.`,
    );
  if (event.event_type === "lead_action_logged")
    return localeText(
      `${payload.title || labelForActionType(payload.action_type)} was registered as completed${payload.scheduled_at ? ` · ${formatDateTime(payload.scheduled_at)}` : ""}.`,
      `${payload.title || labelForActionType(payload.action_type)} blev registreret som udført${payload.scheduled_at ? ` · ${formatDateTime(payload.scheduled_at)}` : ""}.`,
    );
  if (event.event_type === "lead_action_completed")
    return localeText(
      `${payload.title || labelForActionType(payload.action_type)} was marked completed.`,
      `${payload.title || labelForActionType(payload.action_type)} blev markeret som udført.`,
    );
  if (event.event_type === "lead_action_reopened")
    return localeText(
      `${payload.title || labelForActionType(payload.action_type)} was reopened${payload.scheduled_at ? ` · ${formatDateTime(payload.scheduled_at)}` : ""}.`,
      `${payload.title || labelForActionType(payload.action_type)} blev genåbnet${payload.scheduled_at ? ` · ${formatDateTime(payload.scheduled_at)}` : ""}.`,
    );
  if (event.event_type === "lead_action_deleted")
    return localeText(
      `${payload.title || labelForActionType(payload.action_type)} was deleted.`,
      `${payload.title || labelForActionType(payload.action_type)} blev slettet.`,
    );
  if (event.event_type === "invoice_created") return "Invoice draft created.";
  if (event.event_type === "invoice_duplicated") return "Invoice copied to a new draft.";
  if (event.event_type === "invoice_updated") return "The invoice draft was updated.";
  if (event.event_type === "invoice_reopened")
    return localeText(
      `Invoice ${payload.invoice_number || ""} reopened for correction before delivery.`,
      `Faktura ${payload.invoice_number || ""} genåbnet for rettelse før afsendelse.`,
    );
  if (event.event_type === "invoice_draft_created") return "Invoice draft created from the enquiry.";
  if (event.event_type === "invoice_draft_discarded") return "The untouched invoice draft was closed and removed.";
  if (event.event_type === "invoice_draft_duplicated") return "An invoice was copied to a new draft.";
  if (event.event_type === "invoice_partial_payment")
    return localeText(
      `Part payment of ${formatMoney(payload.amount_minor || 0)} recorded — ${formatMoney(payload.outstanding_minor || 0)} still owed.`,
      `Delbetaling på ${formatMoney(payload.amount_minor || 0)} registreret — ${formatMoney(payload.outstanding_minor || 0)} mangler.`,
    );
  if (event.event_type === "invoice_status_changed")
    return `Invoice status changed from ${labelForInvoiceStatus(payload.from)} to ${labelForInvoiceStatus(payload.to)}${payload.invoice_number ? ` · ${payload.invoice_number}` : ""}.`;
  if (event.event_type === "invoice_email_sent")
    return `Invoice sent by email from ${payload.sender || "the selected sender"} to ${payload.recipient || "the recipient"}.`;
  if (event.event_type === "invoice_email_resent")
    return `Invoice resent by email from ${payload.sender || "the selected sender"} to ${payload.recipient || "the recipient"}.`;
  if (event.event_type === "customer_updated") {
    const fields = Array.isArray(payload.fields) ? payload.fields : [];
    return localeText(`Customer updated: ${fields.join(", ")}.`, `Kunde opdateret: ${fields.join(", ")}.`);
  }
  if (event.event_type === "lead_updated") {
    const fields = Array.isArray(payload.fields) ? payload.fields : [];
    const labels = {
      subject: "job",
      description: "description",
      assigned_user_id: "owner",
      "contact.name": "customer name",
      "contact.email": "email",
      "contact.phone": "phone",
      "contact.work_address": "work address",
      "contact.billing_address": "billing address",
    };
    return `Updated ${fields.map((field) => labels[field] || field).join(", ")}.`;
  }
  return localeText("Activity recorded.", "Aktivitet registreret.");
}

function renderTimeline(timeline = []) {
  $("#timeline").innerHTML = timeline.length
    ? timeline
        .map((event) => `
    <article class="timeline-item">
      <strong>${escapeHtml(eventCategory(event))}</strong>
      ${String(event.event_type || "").startsWith("lead_action_") || event.event_type === "lead_action_added" ? (event.payload?.scheduled_at ? `<div class="action-date">${escapeHtml(formatDateTime(event.payload.scheduled_at))}</div>` : "") : ""}
      <p>${escapeHtml(eventText(event))}</p>
      <div class="timeline-meta">${escapeHtml(event.actor_name || "System")} · ${escapeHtml(formatDateTime(event.created_at))}</div>
    </article>`)
        .join("")
    : `<p class="muted">${escapeHtml(localeText("No activity yet.", "Ingen aktivitet endnu."))}</p>`;
}

function renderInvoiceTimeline(timeline = []) {
  $("#invoice-timeline").innerHTML = timeline.length
    ? timeline
        .map(
          (event) => `
    <article class="timeline-item">
      <strong>${escapeHtml(event.event_type === "invoice_email_sent" || event.event_type === "invoice_email_resent" ? "Email" : "Activity")}</strong>
      <p>${escapeHtml(eventText(event))}</p>
      <div class="timeline-meta">${escapeHtml(event.actor_name || "System")} · ${escapeHtml(formatDateTime(event.created_at))}</div>
    </article>`,
        )
        .join("")
    : '<p class="muted">No invoice activity yet.</p>';
}

function renderCustomerInvoices(lead = activeLead) {
  const container = $("#customer-invoice-list");
  const contactId = lead?.contact?.public_id;
  if (!container || !contactId) return;
  const customerInvoices = invoices.filter(
    (invoice) => invoice.contact_public_id === contactId,
  );
  if (!customerInvoices.length) {
    container.innerHTML =
      `<p class="muted small">${localeText("The customer has no invoices yet.", "Kunden har ingen fakturaer endnu.")}</p>`;
    return;
  }
  container.innerHTML = customerInvoices
    .map((invoice) => {
      const reference =
        invoice.lead_public_id === lead.public_id
          ? localeText("This enquiry", "Denne henvendelse")
          : invoice.lead_public_id
            ? localeText("Other enquiry", "Anden henvendelse")
            : localeText("No enquiry", "Uden henvendelse");
      return `<button type="button" class="customer-invoice-item" data-invoice-id="${escapeHtml(invoice.public_id)}">
      <span><strong>${escapeHtml(invoice.invoice_number || invoiceDisplayStatusLabel(invoice))}</strong><small>${escapeHtml(reference)} · ${escapeHtml(invoice.invoice_date || invoice.created_at || "")}</small></span>
      <span class="customer-invoice-total">${escapeHtml(formatMoney(invoice.total_minor || 0))}</span>
    </button>`;
    })
    .join("");
}

/**
 * Warns that this customer has written in before.
 *
 * The duplicate check when a customer is created catches the same person
 * arriving twice; it says nothing once they are one customer with two
 * enquiries. That is the case worth knowing about here, because everything the
 * report attributes by customer - invoices and jobs with no enquiry of their
 * own - then has to be split by date rather than read off, and the split is a
 * guess. Seeing it on the enquiry is the cheapest moment to put it right.
 */
function renderDuplicateEnquiryNotice(lead) {
  const notice = $("#detail-duplicate-notice");
  if (!notice) return;
  const contactId = lead?.contact?.public_id || "";
  // An empty list means the enquiries have not loaded, not that there are none.
  if (!contactId || !Array.isArray(leads) || leads.length === 0) {
    notice.hidden = true;
    return;
  }
  const others = leads.filter(
    (other) => other?.contact?.public_id === contactId && other?.public_id !== lead.public_id,
  );
  if (others.length === 0) {
    notice.hidden = true;
    return;
  }
  const subjects = others
    .map((other) => String(other.subject || "").trim())
    .filter(Boolean)
    .slice(0, 3)
    .join(", ");
  const headline =
    others.length === 1
      ? localeText("This customer already has another enquiry.", "Denne kunde har allerede en anden henvendelse.")
      : `${localeText("This customer already has", "Denne kunde har allerede")} ${others.length} ${localeText("other enquiries.", "andre henvendelser.")}`;
  notice.textContent = subjects ? `${headline} ${subjects}` : headline;
  notice.hidden = false;
}

/*
 * Hvor henvendelsen kom fra, når noget fortalte det.
 *
 * Kilde og medium står allerede i linjen ovenfor. De to her er dem, der
 * afgør hvilken annonce der betalte for henvendelsen, og de har været gemt
 * hele tiden uden nogensinde at blive vist: `campaign` i sin egen kolonne,
 * og hele landingssidens adresse i `source_page`.
 *
 * Kampagnefeltet er tomt for Google-trafik, fordi auto-tagging sender
 * gclid og gad_campaignid - ikke utm_campaign, som sporingen læser. Men
 * den samme adresse bærer ID'et. Står kampagnen tom, læses det derfor ud
 * af adressen i stedet, mærket som det det er: et ID fra adressen, ikke et
 * navn nogen har skrevet.
 */
function renderLeadAttribution(lead) {
  const row = $("#detail-attribution");
  if (!row) return;
  const pageRaw = String(lead.source_page || "").trim();
  let url = null;
  try {
    url = pageRaw ? new URL(pageRaw) : null;
  } catch (exception) {
    url = null;
  }
  /*
   * Adressen er skrevet af den intake, der oprettede henvendelsen - her af
   * en formular på et website, andre steder af hvad man nu har koblet på.
   * Serveren kører den gennem esc_url_raw() og fjerner alt uden for
   * WordPress' tilladte protokoller, men et link i en admin-flade skal ikke
   * hvile på, at skrivevejen opførte sig ordentligt. Er det ikke http eller
   * https, bliver adressen vist som tekst i stedet for som noget, man kan
   * komme til at klikke på.
   */
  const linkable = !!url && (url.protocol === "https:" || url.protocol === "http:");
  let campaign = String(lead.campaign || "").trim();
  let fromUrl = false;
  if (!campaign && url) {
    campaign = String(
      url.searchParams.get("utm_campaign") || url.searchParams.get("gad_campaignid") || "",
    ).trim();
    fromUrl = campaign !== "";
  }
  const parts = [];
  if (campaign) {
    const label = fromUrl
      ? localeText("Campaign (from the address)", "Kampagne (fra adressen)")
      : localeText("Campaign", "Kampagne");
    parts.push(`${label}: <strong>${escapeHtml(campaign)}</strong>`);
  }
  if (pageRaw) {
    // Hele adressen er lang og støjende - vært og sti er det, et menneske
    // kan bruge. Resten er stadig tæt på: den er både link og titeltekst.
    const shown = url ? `${url.host}${url.pathname}` : pageRaw;
    const label = localeText("Landing page", "Landingsside");
    parts.push(
      linkable
        ? `${label}: <a href="${escapeHtml(pageRaw)}" target="_blank" rel="noopener noreferrer" title="${escapeHtml(pageRaw)}">${escapeHtml(shown)}</a>`
        : `${label}: <span title="${escapeHtml(pageRaw)}">${escapeHtml(shown)}</span>`,
    );
  }
  row.innerHTML = parts.join(" · ");
  row.hidden = parts.length === 0;
}

function fillDetail(lead) {
  activeLead = lead;
  const form = $("#detail-form");
  const contact = lead.contact || {};
  $("#detail-title").textContent =
    contact.name || lead.subject || "Customer enquiry";
  // What the enquiry came in through, when anything told us. An intake writes
  // `medium` in words a person can read, and this is where they show. Lead to
  // Cash never learns what the words mean - it only passes them on.
  const intakeMedium = String(lead.medium || "").trim();
  // When the enquiry arrived, if that is known, rather than when the row was
  // made. For everything from the website they are the same moment; for one
  // typed in later they are not, and the first is the one being asked about.
  const receivedAt = String(lead.intake_received_at || "").trim();
  const whenLabel = receivedAt
    ? `${localeText("received", "modtaget")} ${formatDateTime(receivedAt)}`
    : `${localeText("created", "oprettet")} ${formatDateTime(lead.created_at)}`;
  $("#detail-meta").textContent =
    `${lead.source || "Manual"}${intakeMedium ? ` · ${intakeMedium}` : ""} · ${whenLabel}`;
  renderLeadAttribution(lead);
  formValue(form, "public_id", lead.public_id);
  formValue(form, "source", String(lead.source || "manual").toLowerCase());
  formValue(form, "received_at", inputDateTime(lead.intake_received_at || ""));
  fillContactFields(form, contact);
  formValue(form, "status", normalizeStatus(lead.status) || "new");
  fillResponsibleUserSelect(
    form.elements.responsible_user_ids,
    lead.responsible_user_ids || [],
    Number(lead.assigned_user_id || 0),
  );
  formValue(form, "subject", lead.subject);
  formValue(form, "description", lead.description);
  formValue(form, "estimated_value", lead.estimated_value_minor ? formatMoneyInput(lead.estimated_value_minor) : "");
  formValue(form, "estimated_value_note", lead.estimated_value_note || "");
  renderLeadActions(lead.actions || []);
  void loadDocuments("lead");
  renderTimeline(lead.timeline || []);
  renderCustomerInvoices(lead);
  renderDuplicateEnquiryNotice(lead);

  // A lead's contact only owns real invoices once it has become a customer;
  // before that, the estimated-value panel takes the same slot.
  const contactIsCustomer = (contact.status || "prospect") === "customer";
  const economyPanel = $("#lead-economy-panel");
  const invoicesPanel = $("#lead-invoices-panel");
  if (economyPanel) economyPanel.hidden = contactIsCustomer;
  if (invoicesPanel) invoicesPanel.hidden = !contactIsCustomer;

  const existingCustomerWarning = $("#lead-existing-customer-warning");
  if (existingCustomerWarning) existingCustomerWarning.hidden = !leadFlagsExistingCustomer(lead);

  // Enquiries are archived, never deleted (an enquiry that became a customer
  // is that customer's history, looked up by contact_id from this very lead
  // row - deleting it would silently wipe that history). The one button
  // toggles between archiving and unarchiving depending on current state.
  const archiveButton = $("#archive-lead");
  if (archiveButton) {
    archiveButton.textContent = lead.archived
      ? localeText("Unarchive enquiry", "Afarkivér henvendelse")
      : localeText("Archive enquiry", "Arkivér henvendelse");
  }
  const archivedNotice = $("#lead-archived-notice");
  if (archivedNotice) archivedNotice.hidden = !lead.archived;

  updateResponsibleRequirement(form, $("#lead-missing-responsible-warning"));

  $("#detail-loading").hidden = true;
  $("#detail-content").hidden = false;
}

async function openLead(publicId) {
  const dialog = $("#detail-dialog");
  $("#detail-content").hidden = true;
  $("#detail-loading").hidden = false;
  $("#detail-loading").textContent = "Loading customer record…";
  $("#detail-error").hidden = true;
  $("#note-error").hidden = true;
  $("#detail-save-status").textContent = "";
  dialog.showModal();
  try {
    await ensureAssignableUsers();
    fillDetail(await request(`/leads/${publicId}`));
  } catch (exception) {
    $("#detail-loading").textContent = exception.message;
  }
}

function formatMoney(minor) {
  const economic = config.economic || {};
  return new Intl.NumberFormat(economic.dateLocale || "en-GB", {
    style: "currency",
    currency: economic.currency || "EUR",
  }).format((Number(minor) || 0) / 100);
}

function formatMoneyInput(minor) {
  return new Intl.NumberFormat(config.economic?.dateLocale || "en-GB", {
    useGrouping: false,
    minimumFractionDigits: 2,
    maximumFractionDigits: 2,
  }).format((Number(minor) || 0) / 100);
}

function vatOptions(selected) {
  const economic = config.economic || {};
  const rates =
    Array.isArray(economic.vatRates) && economic.vatRates.length
      ? economic.vatRates
      : [0];
  const selectedRate = Number(selected ?? economic.defaultVatRate ?? 0);
  return rates
    .map(
      (rate) =>
        `<option value="${Number(rate)}"${Number(rate) === selectedRate ? " selected" : ""}>${Number(rate)} %</option>`,
    )
    .join("");
}

const lineUnits = [
  ["hours", "Hours", "Timer"],
  ["km", "Kilometres", "Kilometer"],
  ["pcs", "Pieces", "Stk."],
  ["days", "Days", "Dage"],
  ["weeks", "Weeks", "Uger"],
  ["months", "Months", "Måneder"],
  ["m", "Metres", "Meter"],
  ["m2", "Square metres (m²)", "Kvadratmeter (m²)"],
  ["m3", "Cubic metres (m³)", "Kubikmeter (m³)"],
  ["kg", "Kilograms", "Kilogram"],
  ["l", "Litres", "Liter"],
  ["fixed", "Fixed price", "Fast pris"],
];
function normalizedUnit(value) {
  const raw = String(value || "hours")
    .toLowerCase()
    .trim();
  // Every spelling a line could have been stored under: the canonical keys, both
  // dropdown labels, and the free text older versions wrote. This list has to
  // stay in step with InvoicePdfService::UNIT_ALIASES - if a spelling is missing
  // here the dropdown falls back to its first option and the next save silently
  // changes the unit on the invoice.
  return (
    {
      timer: "hours",
      time: "hours",
      hour: "hours",
      kilometres: "km",
      kilometers: "km",
      kilometer: "km",
      "stk.": "pcs",
      stk: "pcs",
      piece: "pcs",
      pieces: "pcs",
      dag: "days",
      dage: "days",
      day: "days",
      uge: "weeks",
      uger: "weeks",
      week: "weeks",
      måned: "months",
      måneder: "months",
      month: "months",
      metres: "m",
      meters: "m",
      meter: "m",
      "m²": "m2",
      "m³": "m3",
      "square metres (m²)": "m2",
      "kvadratmeter (m²)": "m2",
      "cubic metres (m³)": "m3",
      "kubikmeter (m³)": "m3",
      kilograms: "kg",
      kilogram: "kg",
      litres: "l",
      liters: "l",
      liter: "l",
      "fixed price": "fixed",
      "fast pris": "fixed",
    }[raw] || raw
  );
}
const documentUnitWords = {
  hours: ["hours", "timer"],
  km: ["km", "km"],
  pcs: ["pcs", "stk."],
  days: ["days", "dage"],
  weeks: ["weeks", "uger"],
  months: ["months", "måneder"],
  m: ["m", "m"],
  m2: ["m²", "m²"],
  m3: ["m³", "m³"],
  kg: ["kg", "kg"],
  l: ["l", "l"],
  fixed: ["fixed price", "fast pris"],
};

// The editor's dropdown speaks the interface language; the document speaks the
// business language, so the preview and the PDF must agree on this one.
function documentUnitLabel(unit) {
  // normalizedUnit() already treats an empty value as "hours", which is the same
  // fallback InvoicePdfService uses - the preview must not show something else.
  const key = normalizedUnit(unit);
  const match = lineUnits.find(([value]) => value === key);
  if (!match) return String(unit || "").trim();
  return documentText(documentUnitWords[key][0], documentUnitWords[key][1]);
}

function unitOptions(selected) {
  const current = normalizedUnit(selected);
  const danish = isDanishLocale;
  return lineUnits
    .map(
      ([value, en, da]) =>
        `<option value="${value}"${value === current ? " selected" : ""}>${danish ? da : en}</option>`,
    )
    .join("");
}

function normalizeLocalizedNumber(value) {
  let normalized = String(value ?? "").trim().replace(/\s|kr\.?/gi, "");
  if (isDanishLocale) {
    normalized = normalized.replace(/\./g, "").replace(",", ".");
  } else {
    normalized = normalized.replace(/,/g, "");
  }
  return normalized.replace(/[^0-9.+-]/g, "");
}

function parseMoneyToMinor(value) {
  const amount = Number(normalizeLocalizedNumber(value));
  return Number.isFinite(amount) && amount >= 0 ? Math.round(amount * 100) : NaN;
}

function parseQuantity(value) {
  const quantity = Number(normalizeLocalizedNumber(value));
  return Number.isFinite(quantity) && quantity > 0 ? quantity : NaN;
}

function quoteLineTemplate(line = {}) {
  return `<div class="invoice-line quote-line"><label class="line-description">Description<input data-field="description" value="${escapeHtml(line.description || "")}" required></label><label>Quantity<input data-field="quantity" inputmode="decimal" value="${escapeHtml(line.quantity ?? 1)}" required></label><label>Unit<select data-field="unit" required>${unitOptions(line.unit)}</select></label><label>Unit price<input data-field="unit_price" inputmode="decimal" value="${escapeHtml(formatMoneyInput(line.unit_price_minor || 0))}" required></label><label>Discount %<input data-field="discount" inputmode="decimal" value="${escapeHtml(line.discount_percent || 0)}"></label><label>VAT<select data-field="vat">${vatOptions(line.vat_rate)}</select></label><button type="button" class="icon remove-quote-line" aria-label="Remove">×</button></div>`;
}

function quotePayload(form) {
  return {
    customer_id: form.elements.customer_id.value,
    lead_id: form.elements.lead_id.value,
    title: form.elements.title.value,
    quote_number: form.elements.quote_number?.value || "",
    quote_date: form.elements.quote_date.value,
    valid_until: form.elements.valid_until.value,
    ...readContactFields(form),
    introduction: form.elements.introduction.value,
    payment_terms: form.elements.payment_terms.value,
    terms: form.elements.terms.value,
    responsible: form.elements.responsible.value,
    history_text: form.elements.history_text.value,
    architect: form.elements.architect.value,
    contractor: form.elements.contractor.value,
    phases: readPhaseRepeater("#quote-phases"),
    includes: readIncludeRepeater("#quote-includes"),
    lines: Array.from($("#quote-lines").querySelectorAll(".quote-line")).map(
      (row) => ({
        description: row.querySelector('[data-field="description"]').value,
        quantity: parseQuantity(
          row.querySelector('[data-field="quantity"]').value,
        ),
        unit: row.querySelector('[data-field="unit"]').value,
        unit_price_minor: parseMoneyToMinor(
          row.querySelector('[data-field="unit_price"]').value,
        ),
        discount_percent:
          Number(
            String(row.querySelector('[data-field="discount"]').value).replace(
              ",",
              ".",
            ),
          ) || 0,
        vat_rate: Number(row.querySelector('[data-field="vat"]').value),
      }),
    ),
  };
}

function recalcQuote() {
  let total = 0;
  try {
    quotePayload($("#quote-form")).lines.forEach((l) => {
      const net = Math.round(
        l.quantity * l.unit_price_minor * (1 - l.discount_percent / 100),
      );
      total += net + Math.round((net * l.vat_rate) / 100);
    });
  } catch {}
  $("#quote-total").textContent = formatMoney(total);
}

const OWNER_UNASSIGNED_OPTION = '<option value="">Unassigned</option>';

async function ensureAssignableUsers() {
  if (!jobUsers.length) jobUsers = (await request("/jobs/users")) || [];
  return jobUsers;
}

function selectedResponsibleUserIds(select) {
  if (!select) return [];
  return [...select.selectedOptions]
    .map((option) => Number(option.value || 0))
    .filter((id) => Number.isInteger(id) && id > 0);
}

function fillResponsibleUserSelect(select, selectedIds = [], fallbackId = 0) {
  if (!select) return;
  const wanted = new Set(
    (selectedIds || []).map((id) => Number(id)).filter((id) => id > 0),
  );
  const fallback = Number(fallbackId || 0);
  if (!wanted.size && fallback > 0) wanted.add(fallback);
  select.innerHTML = jobUsers
    .map(
      (user) =>
        `<option value="${Number(user.id)}"${wanted.has(Number(user.id)) ? " selected" : ""}>${escapeHtml(user.name || `User ${user.id}`)}</option>`,
    )
    .join("");
}

function fillQuoteOwnerOptions(select, selected = "") {
  const knownNames = new Set(jobUsers.map((user) => String(user.name || "")));
  const legacyOption =
    selected && !knownNames.has(selected)
      ? `<option value="${escapeHtml(selected)}">${escapeHtml(selected)}</option>`
      : "";
  select.innerHTML =
    OWNER_UNASSIGNED_OPTION +
    legacyOption +
    jobUsers
      .map(
        (user) =>
          `<option value="${escapeHtml(user.name)}">${escapeHtml(user.name)}</option>`,
      )
      .join("");
  select.value = selected;
}

// Finds the enquiry that belongs to a given customer, for auto-linking a new
// quote to it. Prefers the enquiry that actually won (the one that likely
// became this customer); falls back to the most recently created enquiry
// when several are on file for the same contact.
function findLeadForCustomer(customerId) {
  const matches = leads.filter((lead) => lead.contact?.public_id === customerId);
  if (!matches.length) return null;
  const won = matches.find((lead) => lead.status === "won");
  if (won) return won;
  return matches.slice().sort((a, b) => String(b.created_at || "").localeCompare(String(a.created_at || "")))[0];
}

function fillQuote(q = null, presetCustomerId = "", presetLeadId = "") {
  activeQuote = q;
  const form = $("#quote-form");
  form.reset();
  $("#quote-document-status").hidden = true;
  $("#quote-document-status").className = "muted small";
  form.elements.public_id.value = q?.public_id || "";

  const contactMap = new Map();
  customers.forEach((customer) => {
    if (customer?.public_id) contactMap.set(customer.public_id, { ...customer, is_customer: true });
  });
  leads.forEach((lead) => {
    const contact = lead?.contact || {};
    if (!contact.public_id) return;
    const existing = contactMap.get(contact.public_id) || {};
    contactMap.set(contact.public_id, { ...contact, ...existing, is_customer: existing.is_customer === true });
  });
  if (q?.customer_id && q?.customer && !contactMap.has(q.customer_id)) {
    contactMap.set(q.customer_id, { ...q.customer, public_id: q.customer_id, is_customer: false });
  }
  const contacts = Array.from(contactMap.values()).sort((a, b) =>
    String(a.name || "").localeCompare(String(b.name || ""), config.economic?.dateLocale || "en-GB"),
  );
  form.elements.customer_id.innerHTML =
    `<option value="">${localeText("Select customer or enquiry contact", "Vælg kunde eller kontakt fra henvendelse")}</option>` +
    contacts
      .map((contact) => {
        const suffix = contact.is_customer ? "" : ` · ${localeText("enquiry contact", "henvendelseskontakt")}`;
        return `<option value="${escapeHtml(contact.public_id)}">${escapeHtml(contact.name || contact.email || localeText("Unnamed contact", "Kontakt uden navn"))}${escapeHtml(suffix)}</option>`;
      })
      .join("");

  const leadOptions = leads
    .map((lead) => {
      const contactName = lead.contact?.name || lead.contact?.email || localeText("Unknown contact", "Ukendt kontakt");
      const subject = lead.subject || localeText("Enquiry", "Henvendelse");
      return `<option value="${escapeHtml(lead.public_id)}">${escapeHtml(subject)} · ${escapeHtml(contactName)} · ${escapeHtml(labelForStatus(lead.status))}</option>`;
    })
    .join("");
  form.elements.lead_id.innerHTML = `<option value="">${localeText("None", "Ingen")}</option>${leadOptions}`;

  const bindLead = (leadId, prefill = false) => {
    const lead = leads.find((item) => item.public_id === leadId);
    if (!lead) return;
    const contact = lead.contact || {};
    if (contact.public_id) form.elements.customer_id.value = contact.public_id;
    if (!prefill) return;
    if (!form.elements.title.value) form.elements.title.value = lead.subject || "";
    CONTACT_ADDRESS_FIELDS.forEach((field) => {
      const element = form.elements.namedItem(field);
      if (element && !String(element.value || "").trim()) element.value = contact[field] || "";
    });
    if (!form.elements.introduction.value) form.elements.introduction.value = lead.description || "";
  };

  const selectedCustomerId = q?.customer_id || presetCustomerId || "";
  if (selectedCustomerId) form.elements.customer_id.value = selectedCustomerId;
  if (!q && presetLeadId) {
    // Started from a specific enquiry: use exactly that one. It may be missing
    // from the loaded list (archived, or beyond the first page), so add an
    // option for it rather than silently falling back to a different enquiry.
    if (!leads.some((lead) => lead.public_id === presetLeadId)) {
      const label = activeLead?.public_id === presetLeadId
        ? activeLead.subject || localeText("Enquiry", "Henvendelse")
        : localeText("Enquiry", "Henvendelse");
      form.elements.lead_id.insertAdjacentHTML(
        "beforeend",
        `<option value="${escapeHtml(presetLeadId)}">${escapeHtml(label)}</option>`,
      );
    }
    form.elements.lead_id.value = presetLeadId;
    bindLead(presetLeadId, true);
  } else if (q?.lead_id && leads.some((lead) => lead.public_id === q.lead_id)) {
    form.elements.lead_id.value = q.lead_id;
    bindLead(q.lead_id, false);
  } else if (!q && selectedCustomerId) {
    // New quote started from a known customer (e.g. "Create quote" on the
    // customer card): find that customer's own enquiry automatically
    // instead of leaving "Linked enquiry" on "None" for the operator to
    // hunt down manually.
    const autoLead = findLeadForCustomer(selectedCustomerId);
    if (autoLead) {
      form.elements.lead_id.value = autoLead.public_id;
      bindLead(autoLead.public_id, true);
    }
  }

  form.elements.lead_id.onchange = () => bindLead(form.elements.lead_id.value, !q);
  // Customer and linked enquiry stay in sync in both directions: picking a
  // lead fills in its customer (bindLead, above), and picking a customer
  // here automatically finds and selects that customer's own enquiry
  // (falling back to "None" when the customer has no enquiry), rather than
  // just clearing "Linked enquiry" and leaving the operator to hunt for it.
  form.elements.customer_id.onchange = () => {
    const customerId = form.elements.customer_id.value;
    const selectedLead = leads.find((lead) => lead.public_id === form.elements.lead_id.value);
    if (selectedLead?.contact?.public_id === customerId) return;
    const autoLead = customerId ? findLeadForCustomer(customerId) : null;
    if (autoLead) {
      form.elements.lead_id.value = autoLead.public_id;
      bindLead(autoLead.public_id, !q);
    } else {
      form.elements.lead_id.value = "";
    }
  };

  fillQuoteOwnerOptions(form.elements.responsible, q?.responsible || "");
  fillCountrySelects(form);
  CONTACT_ADDRESS_FIELDS.forEach((field) => formValue(form, field, q?.[field]));
  if (!q) applyDefaultCountry(form);
  [
    "title",
    "quote_number",
    "quote_date",
    "valid_until",
    "introduction",
    "payment_terms",
    "terms",
    "architect",
    "contractor",
  ].forEach((name) => {
    form.elements[name].value =
      q?.[name] ||
      (name === "quote_date" ? new Date().toISOString().slice(0, 10) : "");
  });
  // A new quote starts from the company's quote-template defaults (Historik
  // text and the phase/includes checklist); an existing quote keeps whatever
  // it already has, even if empty, so re-opening a quote never silently
  // reintroduces defaults the operator deliberately cleared.
  const templateDefaults = quoteTemplateDefaults || {};
  form.elements.history_text.value = q
    ? q.history_text || ""
    : templateDefaults.history_intro || "";
  if (!q && !form.elements.introduction.value) {
    form.elements.introduction.value = templateDefaults.offer_intro || "";
  }
  renderPhaseRepeater("#quote-phases", q ? q.phases || [] : templateDefaults.default_phases || []);
  renderIncludeRepeater("#quote-includes", q ? q.includes || [] : templateDefaults.default_includes || []);
  $("#quote-lines").innerHTML = (q?.lines?.length ? q.lines : [{}])
    .map(quoteLineTemplate)
    .join("");
  const locked = q && q.status !== "draft";
  Array.from(form.elements).forEach((element) => {
    if (!["BUTTON"].includes(element.tagName) && element.name !== "public_id")
      element.disabled = locked;
  });
  $("#add-quote-line").disabled = locked;
  $("#add-quote-line-from-catalog").disabled = locked;
  $("#add-quote-phase").disabled = locked;
  $("#add-quote-include").disabled = locked;
  $("#quote-document-upload").disabled = locked;
  $("#quote-document-select").disabled = locked;
  $("#quote-dialog-title").textContent = q
    ? `${q.quote_number || localeText("Draft", "Kladde")} · ${q.title || localeText("Quote", "Tilbud")}`
    : localeText("New quote", "Nyt tilbud");
  $("#delete-quote").hidden = !q;
  renderQuoteDocuments(q?.documents || [], locked);
  renderQuoteJobs(q);
  renderQuoteActions();
  recalcQuote();
}

// --- Price catalog: quote-line picker + phase/includes repeaters (shared by
// the quote dialog and the Settings "Quote letter template" card) ---

async function ensurePriceCatalog(force = false) {
  if (!force && priceCatalog.length) return priceCatalog;
  try {
    const data = await request("/price-catalog", { feedback: false });
    priceCatalog = data.items || [];
  } catch {
    priceCatalog = priceCatalog || [];
  }
  return priceCatalog;
}

async function loadQuoteTemplateDefaults(force = false) {
  if (!force && quoteTemplateDefaults) return quoteTemplateDefaults;
  const data = await request("/quote-template", { feedback: false });
  quoteTemplateDefaults = data.template || {};
  return quoteTemplateDefaults;
}

function groupPriceCatalog(items) {
  const groups = new Map();
  items.forEach((item) => {
    const key = item.category || localeText("Other", "Andet");
    if (!groups.has(key)) groups.set(key, []);
    groups.get(key).push(item);
  });
  return groups;
}

// The price sheet's unit labels (stk., estm., T, m2, m, "pr. 10 cm", …) do not
// all map 1:1 onto the quote line editor's fixed unit list, so anything that
// isn't a direct match falls back to "fixed" (quantity × flat price), which
// is always numerically correct regardless of the real-world unit label.
function mapCatalogUnitToLineUnit(unit) {
  const normalized = normalizedUnit(unit);
  return lineUnits.some(([value]) => value === normalized) ? normalized : "fixed";
}

function renderPricePicker(filter = "") {
  const container = $("#price-picker-results");
  if (!container) return;
  const needle = filter.trim().toLowerCase();
  const items = priceCatalog.filter(
    (item) =>
      !needle ||
      [item.name, item.category, item.unit].some((value) =>
        String(value || "").toLowerCase().includes(needle),
      ),
  );
  if (!items.length) {
    container.innerHTML = `<p class="muted small">${escapeHtml(localeText("No matches.", "Ingen resultater."))}</p>`;
    return;
  }
  container.innerHTML = Array.from(groupPriceCatalog(items).entries())
    .map(
      ([category, rows]) => `
      <div class="price-picker-category">${escapeHtml(category)}</div>
      ${rows
        .map(
          (item) => `
        <button type="button" class="price-picker-item" data-price-item="${escapeHtml(item.public_id)}">
          <span><span class="price-picker-name">${escapeHtml(item.name)}</span><br><span class="price-picker-meta">${escapeHtml(item.unit || "")}${item.flags ? " · " + escapeHtml(item.flags) : ""}</span></span>
          <span class="price-picker-price">${escapeHtml(formatMoney(item.unit_price_minor || 0))}</span>
        </button>`,
        )
        .join("")}`,
    )
    .join("");
}

async function openPricePicker() {
  await ensurePriceCatalog();
  const search = $("#price-picker-search");
  if (search) search.value = "";
  renderPricePicker();
  $("#price-picker-dialog").showModal();
}

function addQuoteLineFromCatalogItem(item) {
  $("#quote-lines").insertAdjacentHTML(
    "beforeend",
    quoteLineTemplate({
      description: item.name,
      quantity: 1,
      unit: mapCatalogUnitToLineUnit(item.unit),
      unit_price_minor: item.unit_price_minor,
      discount_percent: 0,
    }),
  );
  recalcQuote();
}

function phaseRowTemplate(phase = {}) {
  return `<div class="quote-template-phase-row" data-phase-row><div class="phase-fields"><input type="text" data-field="title" placeholder="${escapeHtml(localeText("Phase title", "Fasetitel"))}" value="${escapeHtml(phase.title || "")}"><textarea data-field="description" rows="2" placeholder="${escapeHtml(localeText("Description", "Beskrivelse"))}">${escapeHtml(phase.description || "")}</textarea></div><button type="button" class="quote-template-remove" data-remove-row aria-label="Remove">×</button></div>`;
}

function includeRowTemplate(include = {}) {
  return `<div class="quote-template-include-row" data-include-row><input type="checkbox" data-field="included" ${include.included ? "checked" : ""}><input type="text" data-field="label" placeholder="${escapeHtml(localeText("Item", "Punkt"))}" value="${escapeHtml(include.label || "")}"><button type="button" class="quote-template-remove" data-remove-row aria-label="Remove">×</button></div>`;
}

function renderPhaseRepeater(containerSelector, phases) {
  const el = $(containerSelector);
  if (!el) return;
  el.innerHTML = (Array.isArray(phases) ? phases : []).map(phaseRowTemplate).join("");
}

function renderIncludeRepeater(containerSelector, includes) {
  const el = $(containerSelector);
  if (!el) return;
  el.innerHTML = (Array.isArray(includes) ? includes : []).map(includeRowTemplate).join("");
}

function readPhaseRepeater(containerSelector) {
  return $$(`${containerSelector} [data-phase-row]`)
    .map((row) => ({
      title: row.querySelector('[data-field="title"]').value.trim(),
      description: row.querySelector('[data-field="description"]').value.trim(),
    }))
    .filter((phase) => phase.title);
}

function readIncludeRepeater(containerSelector) {
  return $$(`${containerSelector} [data-include-row]`)
    .map((row) => ({
      label: row.querySelector('[data-field="label"]').value.trim(),
      included: row.querySelector('[data-field="included"]').checked,
    }))
    .filter((include) => include.label);
}

// --- Settings: Price list admin card ---

function priceCatalogRowTemplate(item) {
  return `<tr data-price-row="${escapeHtml(item.public_id)}">
    <td><input type="text" data-field="category" value="${escapeHtml(item.category || "")}"></td>
    <td><input type="text" data-field="name" value="${escapeHtml(item.name || "")}"></td>
    <td><input type="text" data-field="unit" value="${escapeHtml(item.unit || "")}"></td>
    <td class="num"><input type="text" inputmode="decimal" data-field="unit_price" value="${escapeHtml(formatMoneyInput(item.unit_price_minor || 0))}"></td>
    <td><input type="text" data-field="flags" class="price-catalog-flags" value="${escapeHtml(item.flags || "")}"></td>
    <td><button type="button" class="price-catalog-remove" data-remove="${escapeHtml(item.public_id)}" aria-label="${escapeHtml(localeText("Delete", "Slet"))}">×</button></td>
  </tr>`;
}

function renderPriceCatalogAdmin(items) {
  const body = $("#price-catalog-rows");
  if (!body) return;
  body.innerHTML =
    items.map(priceCatalogRowTemplate).join("") ||
    `<tr><td colspan="6" class="muted small">${escapeHtml(localeText("No prices yet.", "Ingen priser endnu."))}</td></tr>`;
}

async function loadPriceCatalogAdmin() {
  const items = await ensurePriceCatalog(true);
  renderPriceCatalogAdmin(items);
}

// --- Settings: Quote letter template card ---

async function loadQuoteTemplateAdmin() {
  const template = await loadQuoteTemplateDefaults(true);
  $("#template-history-intro").value = template.history_intro || "";
  $("#template-offer-intro").value = template.offer_intro || "";
  renderPhaseRepeater("#template-phases", template.default_phases || []);
  renderIncludeRepeater("#template-includes", template.default_includes || []);
}

async function openQuote(id = null, presetCustomerId = "", presetLeadId = "") {
  pendingQuoteDocuments = [];
  $("#quote-error").hidden = true;
  $("#quote-status").textContent = "Loading…";
  $("#quote-dialog").showModal();
  try {
    /*
     * Kartoteket blev kun hentet, naar en kunde var valgt paa forhaand.
     * Startede man et tilbud fra Tilbudssiden, stod vaelgeren derfor med
     * henvendelseskontakterne alene, og en kunde uden aaben henvendelse var
     * slet ikke med.
     */
    if (customers.length === 0) await loadCustomers();
    const needsTemplateDefaults = !id && !quoteTemplateDefaults;
    const [quote] = await Promise.all([
      id ? request(`/quotes/${id}`) : Promise.resolve(null),
      ensureAssignableUsers(),
      ensurePriceCatalog(),
      needsTemplateDefaults ? loadQuoteTemplateDefaults() : Promise.resolve(null),
      leads.length === 0 ? loadLeads() : Promise.resolve(null),
    ]);
    fillQuote(quote, presetCustomerId, presetLeadId);
    $("#quote-status").textContent = "";
  } catch (e) {
    $("#quote-error").textContent = e.message;
    $("#quote-error").hidden = false;
  }
}

function renderQuoteDocuments(documents, locked = false) {
  const saved = documents.map(
    (d) =>
      `<div class="document-row"><label><input type="checkbox" data-doc-include="${escapeHtml(d.public_id)}" ${d.include_on_send ? "checked" : ""} ${locked ? "disabled" : ""}> Attach</label><a href="${escapeHtml(DOCUMENT_BASE.replace("/invoices", "/quotes"))}/${escapeHtml(activeQuote.public_id)}/documents/${escapeHtml(d.public_id)}" target="_blank">${escapeHtml(d.filename)}</a><span>${Math.ceil(d.size_bytes / 1024)} KB</span>${locked ? "" : `<button type="button" class="text-button" data-doc-delete="${escapeHtml(d.public_id)}">Delete</button>`}</div>`,
  );
  const pending = pendingQuoteDocuments.map(
    (d) =>
      `<div class="document-row document-pending"><span>${d.status === "uploading" ? "Uploading" : d.status === "error" ? "Failed" : "Ready"}</span><strong>${escapeHtml(d.filename)}</strong><span>${Math.ceil(d.size_bytes / 1024)} KB</span><button type="button" class="text-button" data-temp-doc-delete="${escapeHtml(d.local_id)}">Delete</button>${d.error ? `<small class="error">${escapeHtml(d.error)}</small>` : ""}</div>`,
  );
  $("#quote-documents").innerHTML =
    [...saved, ...pending].join("") ||
    '<p class="muted small">No documents.</p>';
}

function renderQuoteJobs(quote) {
  const section = $("#quote-jobs-section");
  const target = $("#quote-job-list");
  if (!section || !target) return;
  const isWon = quote?.status === "won";
  section.hidden = !isWon;
  if (!isWon) {
    target.innerHTML = "";
    return;
  }
  const items = Array.isArray(quote?.jobs) ? quote.jobs : [];
  target.innerHTML = items.length
    ? items.map((job) => `<button type="button" class="quote-job-item" data-quote-job-id="${escapeHtml(job.public_id)}"><span><strong>${escapeHtml(job.job_number || "Job")}</strong><small>${escapeHtml(job.title || "")}</small></span><span><small>${escapeHtml(jobStatus[job.status] || job.status)} · ${Number(job.invoice_count || 0)} invoice(s)</small></span></button>`).join("")
    : '<p class="muted small">No jobs have been created from this quote yet.</p>';
}

function renderQuoteActions() {
  if (!activeQuote) {
    $("#quote-lifecycle-actions").innerHTML = "";
    return;
  }
  /*
   * Annullér: for det tilbud, der ikke skulle have vaeret sendt.
   *
   * Et tilbud sendt til den forkerte, med den forkerte pris, eller som
   * proeve, er hverken vundet, tabt eller udloebet. Uden den knap maa nogen
   * kalde det noget, det ikke er - og saa lyver tallene. Den staar paa alle
   * de sendte tilstande, fordi fejlen som regel opdages dagen efter.
   */
  const annuller =
    activeQuote.status === "cancelled"
      ? ""
      : `<button type="button" class="secondary" data-quote-action="cancelled">${escapeHtml(localeText("Cancel quote", "Annullér tilbud"))}</button>`;
  const actions =
    activeQuote.status === "draft"
      ? '<button type="button" data-quote-action="send">Mark as sent</button>'
      : activeQuote.status === "sent"
        ? '<button type="button" data-quote-action="won">Won</button><button type="button" class="secondary" data-quote-action="lost">Lost</button><button type="button" class="secondary" data-quote-action="expired">Expired</button><button type="button" class="secondary" data-quote-action="revision">New revision</button>' +
          annuller
        : '<button type="button" class="secondary" data-quote-action="duplicate">Copy to draft</button>' + annuller;
  $("#quote-lifecycle-actions").innerHTML = actions;
}

async function saveQuote(close) {
  const form = $("#quote-form"),
    button = document.activeElement;
  if (!(await confirmQuoteLead(form))) return;
  $("#quote-error").hidden = true;
  $("#quote-status").textContent = "Saving…";
  if (button) button.disabled = true;
  try {
    const body = JSON.stringify(quotePayload(form));
    activeQuote = await request(
      activeQuote ? `/quotes/${activeQuote.public_id}` : "/quotes",
      { method: activeQuote ? "PATCH" : "POST", body },
    );
    await Promise.allSettled(
      pendingQuoteDocuments.map((document) => document.promise).filter(Boolean),
    );
    await loadQuotes();
    const ready = pendingQuoteDocuments.filter(
      (document) => document.status === "ready" && document.token,
    );
    if (ready.length) {
      activeQuote.documents = await request(
        `/quotes/${activeQuote.public_id}/documents/claim`,
        {
          method: "POST",
          body: JSON.stringify({
            tokens: ready.map((document) => document.token),
          }),
        },
      );
      pendingQuoteDocuments = pendingQuoteDocuments.filter(
        (document) => !ready.includes(document),
      );
    }
    if (close) $("#quote-dialog").close();
    else fillQuote(await request(`/quotes/${activeQuote.public_id}`));
    $("#quote-status").textContent = "Saved";
  } catch (e) {
    $("#quote-error").textContent = e.message;
    $("#quote-error").hidden = false;
    $("#quote-status").textContent = "";
  } finally {
    if (button) button.disabled = false;
  }
}

function refreshNewInvoiceRelations() {
  const form = $("#new-invoice-form");
  const customerId = form.elements.customer_id.value;
  const customerLeads = customerId
    ? leads.filter((lead) => lead?.contact?.public_id === customerId)
    : [];
  const customerQuotes = customerId
    ? quotes.filter((quote) => quote.customer_id === customerId)
    : [];
  const customerJobs = customerId
    ? jobs.filter((job) => job.customer_id === customerId)
    : [];
  form.elements.lead_id.innerHTML =
    '<option value="">No enquiry</option>' +
    customerLeads
      .map(
        (lead) =>
          `<option value="${lead.public_id}">${escapeHtml(lead.subject || lead.contact?.name || "Enquiry")}</option>`,
      )
      .join("");
  form.elements.quote_id.innerHTML =
    '<option value="">No quote</option>' +
    customerQuotes
      .map(
        (quote) =>
          `<option value="${quote.public_id}">${escapeHtml(quote.quote_number || quote.title || "Quote")}</option>`,
      )
      .join("");
  form.elements.job_id.innerHTML =
    '<option value="">No job</option>' +
    customerJobs
      .map(
        (job) =>
          `<option value="${job.public_id}">${escapeHtml(job.job_number || "Job")} · ${escapeHtml(job.title || "")}</option>`,
      )
      .join("");
}

async function openNewInvoiceDialog() {
  await Promise.all([
    customers.length ? Promise.resolve() : loadCustomers(),
    leads.length ? Promise.resolve() : loadLeads(),
    quotes.length ? Promise.resolve() : loadQuotes(),
    jobs.length ? Promise.resolve() : loadJobs(),
  ]);
  const form = $("#new-invoice-form");
  form.reset();
  form.elements.customer_id.innerHTML =
    '<option value="">Select customer</option>' +
    customers
      .map(
        (customer) =>
          `<option value="${customer.public_id}">${escapeHtml(customer.name || "Customer")}</option>`,
      )
      .join("");
  refreshNewInvoiceRelations();
  $("#new-invoice-error").hidden = true;
  $("#new-invoice-dialog").showModal();
}

function invoiceLineTemplate(line = {}) {
  const description = line.description || "";
  const isText = String(line.type || line.line_type || "item") === "text";
  if (isText) {
    return `
    <tr class="invoice-line invoice-text-line" data-line-type="text">
      <td colspan="6"><textarea data-field="description" rows="2" aria-label="${escapeHtml(localeText("Invoice text", "Fakturatext"))}" placeholder="${escapeHtml(localeText("Text shown on the invoice without amount", "Tekst på fakturaen uden beløb"))}" required>${escapeHtml(description)}</textarea></td>
      <td><button type="button" class="icon remove-line" aria-label="${escapeHtml(localeText("Remove text line", "Fjern tekstlinje"))}">×</button></td>
    </tr>`;
  }
  const quantity =
    line.quantity ||
    new Intl.NumberFormat(config.economic?.dateLocale || "en-GB", { useGrouping: false, maximumFractionDigits: 3 }).format(Number(line.quantity_milli || 1000) / 1000);
  const unitPrice = formatMoneyInput(line.unit_price_minor || 0);
  const vatRate = Number(line.vat_rate ?? config.economic?.defaultVatRate ?? 0);
  return `
    <tr class="invoice-line" data-line-type="item">
      <td><input data-field="description" value="${escapeHtml(description)}" aria-label="Description" required></td>
      <td><input data-field="quantity" value="${escapeHtml(quantity)}" inputmode="decimal" aria-label="Quantity" required></td>
      <td><select data-field="unit" aria-label="Unit" required>${unitOptions(line.unit)}</select></td>
      <td><input data-field="unit_price" value="${escapeHtml(unitPrice)}" inputmode="decimal" aria-label="Price excl. VAT" required></td>
      <td><select data-field="vat_rate" aria-label="VAT">${vatOptions(vatRate)}</select></td>
      <td class="num line-total">${escapeHtml(formatMoney(line.line_total_minor || 0))}</td>
      <td><button type="button" class="icon remove-line" aria-label="Remove line">×</button></td>
    </tr>`;
}

function renderInvoiceLines(lines = []) {
  const normalized = lines.length
    ? lines
    : [
        {
          description: "",
          quantity: "1",
          unit: "hours",
          unit_price_minor: 0,
          vat_rate: Number(config.economic?.defaultVatRate ?? 0),
        },
      ];
  $("#invoice-lines").innerHTML = normalized.map(invoiceLineTemplate).join("");
  recalculateInvoiceTotals();
}

function collectInvoiceLines() {
  return [...document.querySelectorAll("#invoice-lines .invoice-line")].map(
    (row) => {
      const description = row.querySelector('[data-field="description"]').value.trim();
      if (!description) throw new Error(localeText("All invoice lines must have a description.", "Alle fakturalinjer skal have en beskrivelse."));
      if (row.dataset.lineType === "text") {
        return { type: "text", description };
      }
      const quantity = row.querySelector('[data-field="quantity"]').value.trim();
      const unitPriceMinor = parseMoneyToMinor(row.querySelector('[data-field="unit_price"]').value);
      const vatRate = Number(row.querySelector('[data-field="vat_rate"]').value);
      if (!Number.isFinite(parseQuantity(quantity))) throw new Error(localeText("The quantity must be greater than zero.", "Antallet skal være større end nul."));
      if (!Number.isFinite(unitPriceMinor)) throw new Error(localeText("The unit price is invalid.", "Enhedsprisen er ugyldig."));
      const unit = row.querySelector('[data-field="unit"]').value.trim();
      if (!unit) throw new Error(localeText("The unit is required.", "Enhed er påkrævet."));
      return {
        type: "item",
        description,
        quantity,
        unit,
        unit_price_minor: unitPriceMinor,
        vat_rate: vatRate,
      };
    },
  );
}

function formatLifecycleDate(value) {
  if (!value) return "";
  const date = parseUtcDateTime(value);
  if (!date) return String(value).slice(0, 10);
  return new Intl.DateTimeFormat(uiDateLocale, {
    day: "2-digit",
    month: "short",
    year: "numeric",
  }).format(date);
}

function renderInvoiceLifecycle(invoice) {
  /*
   * A cancelled invoice never reached "paid" - the credit note is what closed
   * it. Lighting up "Betalt" in the stepper tells the user the money came in.
   */
  if (invoice?.credited && !invoice?.is_credit_note) {
    const label = localeText("Credited", "Krediteret");
    $("#invoice-lifecycle").innerHTML = ["draft", "finalized", "sent"]
      .map(
        (key, index) => `
    <li class="lifecycle-step is-complete" data-status="${escapeHtml(key)}">
      <div class="lifecycle-marker" aria-hidden="true">✓</div>
      <div class="lifecycle-copy"><strong>${escapeHtml(labelForInvoiceStatus(key))}</strong><small></small></div>
    </li>`,
      )
      .concat(`
    <li class="lifecycle-step is-current" data-status="credited">
      <div class="lifecycle-marker" aria-hidden="true">4</div>
      <div class="lifecycle-copy"><strong>${escapeHtml(label)}</strong><small>${escapeHtml(localeText("Cancelled by a credit note", "Annulleret af en kreditnota"))}</small></div>
    </li>`)
      .join("");
    return;
  }
  const stages =
    Array.isArray(invoice.lifecycle) && invoice.lifecycle.length
      ? invoice.lifecycle
      : ["draft", "finalized", "sent", "paid"].map((key, index) => ({
          key,
          label: labelForInvoiceStatus(key),
          state: key === invoice.status ? "current" : "upcoming",
          reached: index === 0,
          at: index === 0 ? invoice.created_at : null,
        }));
  $("#invoice-lifecycle").innerHTML = stages
    .map(
      (stage, index) => `
    <li class="lifecycle-step is-${escapeHtml(stage.state || "upcoming")}" data-status="${escapeHtml(stage.key)}">
      <div class="lifecycle-marker" aria-hidden="true">${stage.state === "complete" ? "✓" : escapeHtml(String(index + 1))}</div>
      <div class="lifecycle-copy"><strong>${escapeHtml(stage.label || labelForInvoiceStatus(stage.key))}</strong><small>${escapeHtml(formatLifecycleDate(stage.at) || (stage.state === "current" ? "Aktuel status" : ""))}</small></div>
    </li>`,
    )
    .join("");
}

function setInvoiceEditable(editable, invoice = null) {
  const form = $("#invoice-form");
  form
    .querySelectorAll('input:not([type="hidden"]), textarea, select')
    .forEach((field) => {
      field.disabled = !editable;
    });

  // Electronic-delivery metadata may be added after finalisation without
  // changing the booked invoice content. Full invoice fields only become
  // editable again through the explicit reopen flow below.
  const canEditElectronicDelivery =
    !invoice?.is_credit_note &&
    (editable || ["finalized", "sent"].includes(String(invoice?.status || "")));
  if (canEditElectronicDelivery) {
    form.querySelectorAll(".invoice-einvoice-section input").forEach((field) => {
      field.disabled = false;
    });
  }
  if (form.elements.e_invoice_att_person) {
    form.elements.e_invoice_att_person.value = invoiceCustomerReference(form, invoice);
    form.elements.e_invoice_att_person.readOnly = true;
  }

  // Where the invoice is delivered is not what the invoice says. Freezing the
  // address with the rest meant a mistyped one could never be corrected: the
  // customer card does not reach the invoice, which reads its own copy, so the
  // only way out was to retype it in the send dialog every single time.
  const recipientField = form.elements.customer_email;
  if (recipientField && ["finalized", "sent", "paid"].includes(String(invoice?.status || ""))) {
    recipientField.disabled = false;
    if (!recipientField.dataset.recipientWired) {
      recipientField.dataset.recipientWired = "1";
      recipientField.addEventListener("change", () => {
        persistRecipientEmail();
      });
    }
  }

  // Which job the invoice belongs to is bookkeeping about the invoice, not
  // part of what it says, so it stays open after finalisation. An invoice
  // raised from the customer instead of from the job could otherwise never
  // be attached afterwards, and the job went on showing no economy for work
  // that had been paid for.
  const jobField = form.elements.job_id;
  if (jobField && ["finalized", "sent", "paid"].includes(String(invoice?.status || ""))) {
    jobField.disabled = false;
    if (!jobField.dataset.jobLinkWired) {
      jobField.dataset.jobLinkWired = "1";
      jobField.addEventListener("change", () => {
        persistLinkedJob();
      });
    }
  }

  $("#add-invoice-line").hidden = !editable;
  $("#add-invoice-text-line").hidden = !editable;
  document.querySelectorAll(".remove-line").forEach((button) => {
    button.hidden = !editable;
  });
  $("#invoice-draft-actions").hidden = !editable;
}

function configureInvoiceActions(invoice) {
  const nextButton = $("#invoice-next-status");
  const labels = {
    finalized: "Finalise invoice",
    sent: "Mark as sent",
    paid: "Mark as paid",
  };
  const nextStatus = invoice.next_status || null;
  const canAdvanceDirectly =
    ["finalized", "sent", "paid"].includes(nextStatus) &&
    !(nextStatus === "finalized" && invoice.status !== "draft");
  nextButton.hidden = !canAdvanceDirectly;
  nextButton.dataset.status = canAdvanceDirectly ? nextStatus : "";
  nextButton.textContent = labels[nextStatus] || "";

  const finalized = ["finalized", "sent", "paid"].includes(invoice.status);
  $("#invoice-download").hidden = !finalized;
  const reopenButton = $("#invoice-reopen");
  if (reopenButton) {
    reopenButton.hidden = !Boolean(invoice.can_reopen);
    reopenButton.title = invoice.can_reopen
      ? localeText(
          "Reopen this invoice for correction before it is sent or transferred to accounting.",
          "Genåbn fakturaen for rettelse, før den sendes eller overføres til regnskab.",
        )
      : String(invoice.reopen_block_reason || "");
  }
  $("#duplicate-invoice").hidden = Boolean(invoice.is_credit_note);
  $("#create-credit-note").hidden = Boolean(invoice.is_credit_note) || !["sent", "paid"].includes(invoice.status);
}

function populateInvoiceJobSelect(form, invoice, jobsError = null) {
  const select = form.elements.job_id;
  const selectedJobId = String(
    invoice.job_id ||
      invoice.job_public_id ||
      invoice.origin?.job_public_id ||
      "",
  );
  const invoiceCustomerId = String(
    invoice.contact_public_id || invoice.owner?.contact_public_id || "",
  );
  const matchingJobs = jobs.filter(
    (job) =>
      String(
        job.customer_id ||
          job.contact_public_id ||
          job.customer?.public_id ||
          "",
      ) === invoiceCustomerId,
  );
  if (
    selectedJobId &&
    !matchingJobs.some((job) => String(job.public_id || "") === selectedJobId)
  ) {
    matchingJobs.unshift({
      public_id: selectedJobId,
      job_number:
        invoice.job_number ||
        invoice.origin?.job_number ||
        localeText("Linked job", "Tilknyttet opgave"),
      title: invoice.origin?.job_title || invoice.origin?.subject || "",
    });
  }

  const unavailableOption = jobsError
    ? `<option value="" disabled>${escapeHtml(localeText("Job list unavailable — saved link preserved", "Opgavelisten kunne ikke indlæses — den gemte tilknytning er bevaret"))}</option>`
    : "";
  select.innerHTML =
    `<option value="">${escapeHtml(localeText("No job", "Ingen opgave"))}</option>` +
    matchingJobs
      .map(
        (job) =>
          `<option value="${escapeHtml(String(job.public_id || ""))}">${escapeHtml(job.job_number || localeText("Job", "Opgave"))} · ${escapeHtml(job.title || "")}</option>`,
      )
      .join("") +
    unavailableOption;
  select.value = selectedJobId;

  // A stale or partially loaded job collection must never blank a saved relation.
  if (selectedJobId && select.value !== selectedJobId) {
    select.insertAdjacentHTML(
      "beforeend",
      `<option value="${escapeHtml(selectedJobId)}">${escapeHtml(invoice.job_number || localeText("Linked job", "Tilknyttet opgave"))}</option>`,
    );
    select.value = selectedJobId;
  }
  select.dataset.loadState = jobsError ? "error" : "ready";
  select.title = jobsError
    ? localeText(
        "The job list could not be refreshed. The saved linked job is preserved.",
        localeText("The job list could not be reloaded. The saved job link is preserved.", "Opgavelisten kunne ikke genindlæses. Den gemte opgavetilknytning er bevaret."),
      )
    : "";
}

function fillInvoice(invoice, options = {}) {
  activeInvoice = invoice;
  const form = $("#invoice-form");
  const customer = invoice.customer || {};
  $("#invoice-eyebrow").textContent = invoiceDisplayStatusLabel(invoice);
  $("#invoice-title").textContent =
    invoice.invoice_number || `${invoice.is_credit_note ? localeText("Credit note draft", "Kreditnotakladde") : "Draft"} · ${customer.name || "kunde"}`;
  $("#invoice-meta").textContent =
    `${invoiceDisplayStatusLabel(invoice)} · created ${formatDateTime(invoice.created_at)}`;
  if (invoice.partly_paid || (invoice.partly_credited && invoice.status !== "paid")) {
    const parts = [];
    if (Number(invoice.paid_minor || 0) > 0) parts.push(`${localeText("paid", "betalt")} ${formatMoney(invoice.paid_minor || 0)}`);
    if (Number(invoice.credited_minor || 0) > 0) parts.push(`${localeText("credited", "krediteret")} ${formatMoney(invoice.credited_minor || 0)}`);
    parts.push(`${localeText("still owed", "mangler")} ${formatMoney(invoice.outstanding_minor || 0)}`);
    $("#invoice-meta").textContent += ` · ${parts.join(" · ")}`;
  }
  const ownerText = invoice.lead_public_id
    ? `Owned by the customer · linked to enquiry: ${invoice.origin?.subject || "enquiry"}`
    : "Owned by the customer · no enquiry reference";
  $("#invoice-owner").textContent = ownerText;
  formValue(form, "public_id", invoice.public_id);
  formValue(form, "customer_name", customer.name);
  formValue(form, "customer_email", customer.email);
  /*
   * The att. line. It lives in the invoice's own copy of the customer, so
   * changing it here changes this one document and leaves the customer record
   * alone - which is the whole point: the invoice goes to the bookkeeper, the
   * customer card still names the person you talk to. The server drops a
   * contact person on a private customer, so the field is only offered for a
   * company.
   */
  formValue(form, "contact_person", customer.contact_person);
  const attLabel = form.elements.contact_person?.closest("label");
  if (attLabel) attLabel.hidden = customer.customer_type !== "company";
  fillCountrySelects(form);
  ["billing_address", "billing_street", "billing_postcode", "billing_city", "billing_country"].forEach(
    (field) => formValue(form, field, customer[field]),
  );
  populateInvoiceJobSelect(form, invoice, options.jobsError || null);
  formValue(form, "invoice_date", invoice.invoice_date);
  formValue(form, "payment_terms", invoice.payment_terms || "custom");
  formValue(form, "due_date", invoice.due_date);
  formValue(form, "note", invoice.note);
  // A credit note has no due date - it is immediate - so the two fields that
  // only exist to produce one are taken off the form. The date input is
  // `required`, and the browser blocks a submit on an empty required field
  // before any of our code runs, so clearing the attribute is what actually
  // lets the note be saved.
  setInvoiceDueDateFields(form, !invoice.is_credit_note);
  const eInvoice = invoice.e_invoice || {};
  if (form.elements.e_invoice_enabled) form.elements.e_invoice_enabled.checked = Boolean(eInvoice.enabled);
  formValue(form, "e_invoice_ean", eInvoice.ean || "");
  formValue(form, "e_invoice_att_person", String(customer.name || eInvoice.att_person || "").trim());
  formValue(form, "e_invoice_order_reference", eInvoice.order_reference || "");
  renderInvoiceLines(invoice.lines || []);
  renderInvoiceLifecycle(invoice);
  renderInvoiceTimeline(invoice.timeline || []);
  setInvoiceEditable(
    Boolean(invoice.is_editable ?? invoice.status === "draft"),
    invoice,
  );
  configureInvoiceActions(invoice);
  $("#invoice-loading").hidden = true;
  form.hidden = false;
  // The preview only renders once the form is visible (renderInvoicePreview
  // bails while it is hidden, which is the case throughout fillInvoice).
  renderInvoicePreview();
}

async function openInvoice(publicId, prefetched = null, options = {}) {
  const dialog = $("#invoice-dialog");
  const form = $("#invoice-form");
  form.hidden = true;
  $("#invoice-loading").hidden = false;
  $("#invoice-loading").textContent = localeText(
    "Loading invoice and linked jobs…",
    localeText("Loading invoice and linked jobs…", "Indlæser faktura og tilknyttede opgaver…"),
  );
  $("#invoice-error").hidden = true;
  $("#invoice-save-status").textContent = "";
  activeInvoiceWasCreatedInSession = Boolean(options.newDraft);
  if (!dialog.open) dialog.showModal();
  try {
    let jobsError = null;
    const invoicePromise = request(`/invoices/${publicId}`).catch(
      (exception) => {
        if (prefetched) return prefetched;
        throw exception;
      },
    );
    const jobsPromise = request("/jobs")
      .then((data) => {
        jobs = data.items || [];
        return jobs;
      })
      .catch((exception) => {
        jobsError = exception;
        return jobs;
      });
    const invoice = await invoicePromise;
    await jobsPromise;
    fillInvoice(invoice, { jobsError });
    /*
     * Say it now, not after the invoice is written.
     *
     * The company details are checked when the invoice is finalised, and until
     * then nothing mentioned them. Someone could fill in a whole invoice and
     * only then be told that settings on two different tabs were missing.
     */
    if (String(invoice?.status || "") === "draft" && !invoice?.is_credit_note) {
      renderCompanyGapNotice();
    }
  } catch (exception) {
    $("#invoice-loading").textContent = exception.message;
  }
}

function detailPayload(form) {
  const raw = Object.fromEntries(new FormData(form));
  return {
    contact: readContactFields(form),
    status: raw.status,
    source: raw.source,
    // Sent on every save, so the field must be filled from the record when the
    // card opens - otherwise saving an unrelated change would clear the date.
    received_at: raw.received_at || "",
    responsible_user_ids: selectedResponsibleUserIds(form.elements.responsible_user_ids),
    subject: raw.subject,
    description: raw.description,
    estimated_value: raw.estimated_value,
    estimated_value_note: raw.estimated_value_note,
  };
}

// True when this (still open) enquiry's contact already exists as an
// established customer in the register — i.e. the contact became a customer
// through a *different* enquiry, not through this one becoming Won. Used to
// flag likely-duplicate enquiries (typically ones a returning customer
// submitted again through the website form) so staff can spot them instead
// of quietly working two disconnected records for the same customer.
function leadFlagsExistingCustomer(lead) {
  const contactStatus = lead?.contact?.status || "prospect";
  const status = normalizeStatus(lead?.status) || "new";
  return contactStatus === "customer" && status !== "won" && status !== "lost";
}

function updateResponsibleRequirement(form, warningEl) {
  const hasResponsible = selectedResponsibleUserIds(form.elements.responsible_user_ids).length > 0;
  if (warningEl) warningEl.hidden = hasResponsible;
  form.querySelectorAll('button[type="submit"]').forEach((button) => {
    button.disabled = !hasResponsible;
  });
  return hasResponsible;
}

async function saveLead(form, shouldClose) {
  const raw = Object.fromEntries(new FormData(form));
  const error = $("#detail-error");
  error.hidden = true;
  $("#detail-save-status").textContent = "Saving…";
  try {
    const lead = await request(`/leads/${raw.public_id}`, {
      method: "PATCH",
      body: JSON.stringify(detailPayload(form)),
    });
    fillDetail(lead);
    $("#detail-save-status").textContent = "Saved";
    await Promise.all([loadLeads(), loadCustomers()]);
    if (shouldClose) $("#detail-dialog").close();
  } catch (exception) {
    $("#detail-save-status").textContent = "";
    error.textContent = exception.message;
    error.hidden = false;
  }
}

async function refreshOpenCustomerCard() {
  const dialog = $("#customer-dialog");
  const customerId = activeCustomer?.customer?.public_id;
  if (!dialog?.open || !customerId) return;
  try {
    fillCustomer(await request(`/customers/${customerId}`));
  } catch {
    // The invoice operation already succeeded; a background refresh must not mask it.
  }
}

async function refreshOpenJobCard() {
  const dialog = $("#job-dialog");
  const jobId = activeJob?.public_id;
  if (!dialog?.open || !jobId) return;
  try {
    activeJob = await request(`/jobs/${jobId}`);
    renderJobInvoices(Array.isArray(activeJob?.invoices) ? activeJob.invoices : []);
    renderJobTimeline(activeJob?.timeline || []);
  } catch {
    // The invoice operation already succeeded; a background refresh must not mask it.
  }
}

function invoiceCustomerReference(form = $("#invoice-form"), invoice = activeInvoice) {
  const formName = String(form?.elements?.customer_name?.value || "").trim();
  const snapshotName = String(invoice?.customer?.name || "").trim();
  return formName || snapshotName;
}

function syncInvoiceCustomerReference(form = $("#invoice-form")) {
  if (form?.elements?.e_invoice_att_person) {
    form.elements.e_invoice_att_person.value = invoiceCustomerReference(form);
  }
}

// Shows or hides the due date and the payment terms that derive it, and keeps
// the `required` attribute in step. Used for credit notes, which have neither.
function setInvoiceDueDateFields(form, shown) {
  ["due_date", "payment_terms"].forEach((name) => {
    const input = form.elements[name];
    if (!input) return;
    const label = input.closest("label");
    if (label) label.hidden = !shown;
    if (name === "due_date") input.required = shown;
    if (!shown) input.value = "";
  });
}

function invoiceDraftPayload(form) {
  const raw = Object.fromEntries(new FormData(form));
  const isCreditNote = Boolean(activeInvoice?.is_credit_note);
  return {
    customer: {
      ...readContactFields(form),
      name: raw.customer_name,
      email: raw.customer_email,
    },
    invoice_date: raw.invoice_date,
    payment_terms: isCreditNote ? "cash" : raw.payment_terms,
    due_date: isCreditNote ? "" : raw.due_date,
    note: raw.note,
    job_id: raw.job_id,
    e_invoice: {
      enabled: Boolean(form.elements.e_invoice_enabled?.checked),
      ean: String(raw.e_invoice_ean || "").replace(/\D+/g, ""),
      att_person: invoiceCustomerReference(form),
      order_reference: raw.e_invoice_order_reference || "",
    },
    lines: collectInvoiceLines(),
  };
}

async function saveInvoice(form, shouldClose) {
  if (!activeInvoice || activeInvoice.status !== "draft") return activeInvoice;
  const raw = Object.fromEntries(new FormData(form));
  const error = $("#invoice-error");
  const buttons = Array.from(form.querySelectorAll('button[type="submit"]'));
  error.hidden = true;
  buttons.forEach((button) => (button.disabled = true));
  $("#invoice-save-status").textContent = "Saving…";
  try {
    const invoice = await request(`/invoices/${raw.public_id}`, {
      method: "PATCH",
      body: JSON.stringify(invoiceDraftPayload(form)),
    });
    fillInvoice(invoice);
    activeInvoiceWasCreatedInSession = false;
    $("#invoice-save-status").textContent = "Saved";
    await Promise.all([
      loadInvoices(),
      loadCustomers(),
      refreshOpenCustomerCard(),
      refreshOpenJobCard(),
    ]);
    if (shouldClose) {
      $("#invoice-dialog").close();
      setView("invoices");
    }
    return invoice;
  } catch (exception) {
    $("#invoice-save-status").textContent = "";
    error.textContent = exception.message;
    error.hidden = false;
    return null;
  } finally {
    buttons.forEach((button) => (button.disabled = false));
  }
}

/** The fee percentage as the interface writes numbers, for the hint line. */
function formatNumberForHelp(value) {
  return new Intl.NumberFormat(uiDateLocale, { maximumFractionDigits: 2 }).format(Number(value) || 0);
}

/**
 * What was actually paid, and what it cost, when a payment is entered by hand.
 *
 * Marking an invoice paid used to record method "unknown" with no fee. The
 * report groups turnover by payment method, so every hand-entered payment piled
 * up under "not specified", and the fee - real money, on a MobilePay payment
 * around one per cent - was never counted at all, which made the net figure too
 * high and the fee coverage too low.
 *
 * Payments the MobilePay plugin captured come with their real fee from Vipps
 * and never reach this dialog. The ones that do are the payments no integration
 * can see: a bank transfer, cash, or money sent straight to the MobilePay
 * number. For those the agreement's rate is the best answer available, so it is
 * offered and can be corrected.
 *
 * Resolves to the payment payload, or null when the person backs out.
 */
function askInvoicePaymentDetails(totalMinor, outstandingMinor = null) {
  const dialog = $("#invoice-paid-dialog");
  const method = $("#invoice-paid-method");
  const fee = $("#invoice-paid-fee");
  const help = $("#invoice-paid-fee-help");
  const error = $("#invoice-paid-error");
  const confirmButton = $("#confirm-invoice-paid");
  const cancelButton = $("#cancel-invoice-paid");
  const closeButton = $("#close-invoice-paid");
  /*
   * A half-applied update - new script, old template - must not strand the
   * invoice. Without every part of the dialog the old behaviour is the right
   * fallback: record the payment without a method rather than throw inside the
   * click handler, where nothing catches it and the status silently never moves.
   */
  if (!dialog || !method || !fee || !help || !error || !confirmButton || !cancelButton || !closeButton) {
    return Promise.resolve({ method: "unknown" });
  }

  const owed = Math.max(0, Number(outstandingMinor ?? totalMinor) || 0);
  const gross = owed;
  const amount = $("#invoice-paid-amount");
  const amountHelp = $("#invoice-paid-amount-help");
  const shownMoney = (minor) => {
    const text = (minor / 100).toFixed(2);
    return isDanishLocale ? text.replace(".", ",") : text;
  };
  if (amount) amount.value = shownMoney(owed);
  if (amountHelp) {
    amountHelp.textContent = owed < (Number(totalMinor) || 0)
      ? localeText(`Still owed: ${formatMoney(owed)} of ${formatMoney(Number(totalMinor) || 0)}. Enter less for a part payment.`, `Mangler: ${formatMoney(owed)} af ${formatMoney(Number(totalMinor) || 0)}. Skriv et mindre beløb ved delbetaling.`)
      : localeText("Enter less than the full amount for a part payment.", "Skriv et mindre beløb ved delbetaling.");
  }
  const percent = Math.max(0, Math.min(100, Number(companySettings?.manual_mobilepay_fee_percent ?? 0.99) || 0));

  // Only MobilePay has a rate we know. Everything else starts blank rather than
  // with a guess, because a wrong fee is worse than a missing one.
  const suggest = () => {
    if (method.value === "mobilepay" && percent > 0) {
      /*
       * Minor units throughout: a percentage of an amount in oere is still
       * oere, and rounding once at the end avoids the half-oere tie that
       * rounding twice produces.
       *
       * Written in the same notation the field is read back in. A Danish
       * install parses "." as a thousands separator, so offering "148.50" and
       * reading it back would record 14.850,00 kr - a hundred times the fee.
       */
      const minorFee = Math.round((gross * percent) / 100);
      const shown = (minorFee / 100).toFixed(2);
      fee.value = isDanishLocale ? shown.replace(".", ",") : shown;
      help.textContent = `${localeText("Suggested", "Foreslået")}: ${formatNumberForHelp(percent)} % ${localeText("of", "af")} ${formatMoney(gross)}`;
    } else {
      fee.value = "";
      help.textContent = localeText("Leave empty if there was no fee.", "Lad feltet stå tomt, hvis der ikke var et gebyr.");
    }
  };

  method.value = "bank_transfer";
  error.hidden = true;
  suggest();

  return new Promise((resolve) => {
    const finish = (value) => {
      method.removeEventListener("change", suggest);
      confirmButton.removeEventListener("click", onConfirm);
      cancelButton.removeEventListener("click", onCancel);
      closeButton.removeEventListener("click", onCancel);
      dialog.removeEventListener("cancel", onCancel);
      dialog.close();
      resolve(value);
    };
    const onConfirm = () => {
      const payload = { method: method.value };
      if (amount && owed > 0) {
        const rawAmount = String(amount.value).trim();
        const paidMinor = /\d/.test(rawAmount) ? parseMoneyToMinor(rawAmount) : NaN;
        if (!Number.isFinite(paidMinor) || paidMinor < 1) {
          error.textContent = localeText("Enter the amount that was paid.", "Skriv det beløb, der blev betalt.");
          error.hidden = false;
          return;
        }
        if (paidMinor > owed) {
          error.textContent = localeText(`The amount is more than what is owed (${formatMoney(owed)}).`, `Beløbet er større end det, der mangler (${formatMoney(owed)}).`);
          error.hidden = false;
          return;
        }
        payload.amount_minor = paidMinor;
      }
      /*
       * Parsed the same way as every other amount in the app, through
       * parseMoneyToMinor. A type="number" input hands back an empty string for
       * anything the browser will not parse, so a Danish "148,50" would have
       * arrived here as "" and been recorded as no fee at all - silently, with
       * the number still sitting in the field.
       */
      const raw = String(fee.value).trim();
      if (raw !== "") {
        // normalizeLocalizedNumber strips everything that is not a digit, so
        // "abc" would otherwise reach Number("") and be recorded as a fee of
        // zero rather than refused.
        const minor = /\d/.test(raw) ? parseMoneyToMinor(raw) : NaN;
        if (!Number.isFinite(minor) || minor < 0) {
          error.textContent = localeText("The fee is not a valid amount.", "Gebyret er ikke et gyldigt beløb.");
          error.hidden = false;
          return;
        }
        if (minor > gross) {
          error.textContent = localeText("The fee cannot exceed the invoice total.", "Gebyret kan ikke overstige fakturabeløbet.");
          error.hidden = false;
          return;
        }
        payload.fee_minor = minor;
      }
      finish(payload);
    };
    const onCancel = (event) => {
      if (event) event.preventDefault();
      finish(null);
    };
    method.addEventListener("change", suggest);
    confirmButton.addEventListener("click", onConfirm);
    cancelButton.addEventListener("click", onCancel);
    closeButton.addEventListener("click", onCancel);
    dialog.addEventListener("cancel", onCancel);
    dialog.showModal();
  });
}

/**
 * A part payment: recorded against the invoice, which stays open for the
 * rest. Separate from the status change - the invoice does not move to paid.
 */
async function registerPartInvoicePayment(invoiceId, details) {
  const status = $("#invoice-save-status");
  const error = $("#invoice-error");
  if (error) error.hidden = true;
  if (status) status.textContent = localeText("Recording the part payment…", "Registrerer delbetalingen…");
  try {
    const invoice = await request(`/invoices/${invoiceId}/payments`, {
      method: "POST",
      body: JSON.stringify({ amount_minor: details.amount_minor, method: details.method, fee_minor: details.fee_minor }),
      timeoutMs: 9000,
    });
    fillInvoice(invoice);
    if (status) {
      status.textContent = invoice?.status === "paid"
        ? localeText("Status updated", "Status opdateret")
        : localeText(`Part payment recorded — ${formatMoney(invoice?.outstanding_minor || 0)} still owed`, `Delbetaling registreret — ${formatMoney(invoice?.outstanding_minor || 0)} mangler`);
    }
    await Promise.allSettled([loadInvoices(), loadCustomers(), refreshOpenCustomerCard(), refreshOpenJobCard()]);
    if (details.method === "bank_transfer" && typeof offerDineroBooking === "function") await offerDineroBooking(invoiceId);
  } catch (e) {
    if (status) status.textContent = "";
    if (error) {
      error.textContent = e.message;
      error.hidden = false;
    }
  }
}

async function advanceInvoiceLifecycle() {
  if (invoiceTransitionInProgress || !activeInvoice?.public_id || !activeInvoice.next_status) return;
  const invoiceId = activeInvoice.public_id;
  const targetStatus = activeInvoice.next_status;
  const confirmations = {
    finalized: localeText(
      "Finalise the invoice? It will receive an invoice number and can no longer be edited.",
      localeText("Finalise the invoice? It will get an invoice number and can no longer be edited.", "Færdiggør fakturaen? Den får et fakturanummer og kan ikke længere redigeres."),
    ),
    sent: localeText("Mark the invoice as sent?", "Markér fakturaen som sendt?"),
    paid: localeText("Mark the invoice as paid?", "Markér fakturaen som betalt?"),
  };
  let paymentDetails = null;
  if (targetStatus === "paid") {
    // The payment dialog is the confirmation for this step; a second prompt on
    // top of it would only be one more thing to click through.
    paymentDetails = await askInvoicePaymentDetails(activeInvoice?.total_minor || 0, activeInvoice?.outstanding_minor ?? activeInvoice?.total_minor ?? 0);
    if (paymentDetails === null) return;
    const owedNow = Number(activeInvoice?.outstanding_minor ?? activeInvoice?.total_minor ?? 0);
    if (paymentDetails.amount_minor && paymentDetails.amount_minor < owedNow) {
      await registerPartInvoicePayment(invoiceId, paymentDetails);
      return;
    }
    delete paymentDetails.amount_minor;
  } else if (
    !(await confirmDialog({
      title: localeText("Confirm", "Bekræft"),
      message: confirmations[targetStatus] || localeText("Update invoice status?", "Opdatér fakturastatus?"),
      confirmLabel:
        targetStatus === "finalized"
          ? localeText("Finalise invoice", "Færdiggør faktura")
          : localeText("Continue", "Fortsæt"),
    }))
  ) {
    return;
  }

  const error = $("#invoice-error");
  const nextButton = $("#invoice-next-status");
  invoiceTransitionInProgress = true;
  error.hidden = true;
  nextButton.disabled = true;
  document.querySelectorAll("#invoice-dialog button").forEach((button) => (button.disabled = true));
  $("#invoice-save-status").textContent = localeText("Updating status…", "Opdaterer status…");
  try {
    const body = { status: targetStatus };
    if (targetStatus === "finalized") body.draft = invoiceDraftPayload($("#invoice-form"));
    if (targetStatus === "paid" && paymentDetails) body.payment = paymentDetails;
    const invoice = await request(`/invoices/${invoiceId}/transition`, {
      method: "POST",
      body: JSON.stringify(body),
      timeoutMs: 9000,
    });
    if (String(invoice?.status || "") !== targetStatus) {
      throw new Error(localeText("The invoice status was not confirmed by the server.", "Serveren bekræftede ikke fakturastatussen."));
    }
    activeInvoiceWasCreatedInSession = false;
    fillInvoice(invoice);
    $("#invoice-save-status").textContent =
      targetStatus === "finalized"
        ? localeText("Invoice finalised", "Fakturaen er færdiggjort")
        : localeText("Status updated", "Status opdateret");
    if (targetStatus === "finalized") $("#invoice-dialog").close();
    await Promise.allSettled([
      loadInvoices(),
      loadLeads(),
      loadCustomers(),
      refreshOpenCustomerCard(),
      refreshOpenJobCard(),
    ]);
  } catch (exception) {
    $("#invoice-save-status").textContent = "";
    try {
      const latest = await request(`/invoices/${invoiceId}`, { feedback: false, timeoutMs: 4000 });
      if (String(latest?.status || "") === targetStatus) {
        activeInvoiceWasCreatedInSession = false;
        fillInvoice(latest);
        if (targetStatus === "finalized") $("#invoice-dialog").close();
        await Promise.allSettled([loadInvoices(), loadLeads(), loadCustomers()]);
        showToast(localeText("The invoice was finalised successfully.", "Fakturaen blev færdiggjort."), "success");
        return;
      }
    } catch {
      // Preserve the original transition error when reconciliation is unavailable.
    }
    /*
     * The server names the settings that are missing. A sentence is not
     * enough when the fields sit on two different tabs of a screen the
     * reader has not opened yet, so the same answer is given with a way to
     * get there.
     */
    if (
      String(exception?.message || "").startsWith("Company settings are incomplete.")
      && renderCompanyGapNotice()
    ) {
      error.scrollIntoView({ block: "nearest", behavior: "smooth" });
    } else {
      error.textContent = exception.message;
      error.hidden = false;
      error.scrollIntoView({ block: "nearest", behavior: "smooth" });
    }
  } finally {
    invoiceTransitionInProgress = false;
    configureInvoiceActions(activeInvoice || {});
    document.querySelectorAll("#invoice-dialog button").forEach((button) => {
      button.disabled = false;
    });
  }
}

/**
 * Save a corrected delivery address on an invoice that is already out.
 *
 * Only the address: the server refuses anything else on a finalised invoice,
 * and the change is written to the invoice's history so it can be seen who
 * redirected it and from what.
 */
async function persistRecipientEmail() {
  if (!activeInvoice?.public_id) return activeInvoice;
  if (!["finalized", "sent", "paid"].includes(String(activeInvoice.status || ""))) return activeInvoice;

  const form = $("#invoice-form");
  const next = String(form.elements.customer_email?.value || "").trim();
  const current = String(activeInvoice.customer?.email || "").trim();
  if (next === current) return activeInvoice;

  const error = $("#invoice-error");
  try {
    const updated = await request(
      `/invoices/${encodeURIComponent(activeInvoice.public_id)}/recipient-email`,
      { method: "PATCH", body: JSON.stringify({ customer_email: next }), feedback: false },
    );
    fillInvoice(updated);
    if (error) error.hidden = true;
    return updated;
  } catch (exception) {
    // Put the saved address back, so the field never shows something the
    // invoice does not carry.
    if (form.elements.customer_email) form.elements.customer_email.value = current;
    if (error) {
      error.textContent = exception.message;
      error.hidden = false;
    }
    return activeInvoice;
  }
}

async function persistLinkedJob() {
  if (!activeInvoice?.public_id) return activeInvoice;
  if (!["finalized", "sent", "paid"].includes(String(activeInvoice.status || ""))) return activeInvoice;

  const form = $("#invoice-form");
  const next = String(form.elements.job_id?.value || "");
  const current = String(
    activeInvoice.job_id || activeInvoice.origin?.job_public_id || "",
  );
  if (next === current) return activeInvoice;

  const error = $("#invoice-error");
  try {
    const updated = await request(
      `/invoices/${encodeURIComponent(activeInvoice.public_id)}/job`,
      { method: "PATCH", body: JSON.stringify({ job_id: next }), feedback: false },
    );
    fillInvoice(updated);
    if (error) error.hidden = true;
    // The job's economy, and the completed list's invoice count, are read
    // from the invoices linked to the job, so both lists behind the dialog
    // are now out of date.
    loadJobs().catch(() => {});
    loadCompleted().catch(() => {});
    return updated;
  } catch (exception) {
    // Put the saved job back, so the field never shows a link the invoice
    // does not carry.
    if (form.elements.job_id) form.elements.job_id.value = current;
    if (error) {
      error.textContent = exception.message;
      error.hidden = false;
    }
    return activeInvoice;
  }
}

async function persistElectronicDeliveryMetadataForDocument() {
  if (
    !activeInvoice?.public_id ||
    activeInvoice.is_credit_note ||
    !["finalized", "sent"].includes(String(activeInvoice.status || ""))
  ) return activeInvoice;

  const form = $("#invoice-form");
  const enabled = Boolean(form.elements.e_invoice_enabled?.checked);
  const ean = String(form.elements.e_invoice_ean?.value || "").replace(/\D+/g, "");
  const orderReference = String(form.elements.e_invoice_order_reference?.value || "").trim();
  if (enabled && !/^\d{13}$/.test(ean)) {
    throw new Error(localeText("EAN/GLN must contain exactly 13 digits.", "EAN/GLN skal bestå af præcis 13 cifre."));
  }

  const current = activeInvoice.e_invoice || {};
  const unchanged =
    Boolean(current.enabled) === enabled &&
    String(current.ean || "").replace(/\D+/g, "") === ean &&
    String(current.order_reference || "").trim() === orderReference &&
    String(current.att_person || (enabled ? invoiceCustomerReference(form) : "")) === (enabled ? invoiceCustomerReference(form) : "");
  if (unchanged) return activeInvoice;

  const updated = await request(`/invoices/${encodeURIComponent(activeInvoice.public_id)}/electronic-delivery`, {
    method: "PATCH",
    body: JSON.stringify({
      e_invoice: {
        enabled,
        ean,
        att_person: invoiceCustomerReference(form),
        order_reference: orderReference,
      },
    }),
    feedback: false,
  });
  fillInvoice(updated);
  return updated;
}

function invoiceDocumentUrl(mode) {
  if (!activeInvoice?.public_id) return "";
  return `${DOCUMENT_BASE}/${encodeURIComponent(activeInvoice.public_id)}/${mode}/`;
}

async function previewActiveInvoice() {
  if (!activeInvoice?.public_id) return;
  const popup = window.open("about:blank", "_blank");
  if (!popup) {
    $("#invoice-error").textContent =
      "The browser blocked the PDF window. Allow pop-ups and try again.";
    $("#invoice-error").hidden = false;
    return;
  }
  try {
    if (activeInvoice.status === "draft") {
      const saved = await saveInvoice($("#invoice-form"), false);
      if (!saved) {
        popup.close();
        return;
      }
    } else {
      await persistElectronicDeliveryMetadataForDocument();
    }
    popup.location.href = invoiceDocumentUrl("preview");
  } catch (exception) {
    popup.close();
    $("#invoice-error").textContent = exception.message;
    $("#invoice-error").hidden = false;
  }
}

async function downloadActiveInvoice() {
  const error = $("#invoice-error");
  if (error) error.hidden = true;
  try {
    if (activeInvoice?.status === "draft") {
      const saved = await saveInvoice($("#invoice-form"), false);
      if (!saved) return;
    } else {
      await persistElectronicDeliveryMetadataForDocument();
    }
    const url = invoiceDocumentUrl("download");
    if (!url) return;
    const link = document.createElement("a");
    link.href = url;
    link.download = "";
    document.body.appendChild(link);
    link.click();
    link.remove();
  } catch (exception) {
    if (error) {
      error.textContent = exception.message;
      error.hidden = false;
      error.scrollIntoView({ block: "nearest", behavior: "smooth" });
    }
  }
}

async function createCreditNoteFromActiveInvoice() {
  if (!activeInvoice?.public_id || activeInvoice.is_credit_note) return;
  const ok = window.confirm(localeText(
    `Create a credit note for ${activeInvoice.invoice_number || "this invoice"}? You can adjust the lines before finalising.`,
    `Opret kreditnota til ${activeInvoice.invoice_number || "denne faktura"}? Du kan rette linjerne før færdiggørelse.`
  ));
  if (!ok) return;
  const button = $("#create-credit-note");
  button.disabled = true;
  try {
    const creditNote = await request(`/invoices/${activeInvoice.public_id}/credit-note`, { method: "POST" });
    await openInvoice(creditNote.public_id, creditNote, { newDraft: true });
  } finally {
    button.disabled = false;
  }
}

async function reopenActiveInvoice() {
  if (!activeInvoice?.public_id || !activeInvoice.can_reopen) return;
  const number = activeInvoice.invoice_number || localeText("this invoice", "denne faktura");
  const ok = window.confirm(
    localeText(
      `Reopen ${number} for correction? The invoice number is kept. This is only allowed because the invoice has not been sent or transferred to accounting.`,
      `Genåbn ${number} for rettelse? Fakturanummeret beholdes. Det er kun muligt, fordi fakturaen ikke er sendt eller overført til regnskab.`,
    ),
  );
  if (!ok) return;

  const button = $("#invoice-reopen");
  const error = $("#invoice-error");
  error.hidden = true;
  if (button) button.disabled = true;
  $("#invoice-save-status").textContent = localeText("Reopening invoice…", "Genåbner faktura…");
  try {
    const invoice = await request(`/invoices/${encodeURIComponent(activeInvoice.public_id)}/reopen`, {
      method: "POST",
      body: "{}",
    });
    activeInvoiceWasCreatedInSession = false;
    fillInvoice(invoice);
    $("#invoice-save-status").textContent = localeText(
      "Invoice reopened - correct it and finalise again.",
      "Fakturaen er genåbnet - ret den og færdiggør den igen.",
    );
    showToast(
      localeText(
        "The invoice was reopened without changing its invoice number.",
        "Fakturaen blev genåbnet uden at ændre fakturanummeret.",
      ),
      "success",
    );
    await Promise.allSettled([loadInvoices(), loadCustomers(), refreshOpenCustomerCard(), refreshOpenJobCard()]);
  } catch (exception) {
    $("#invoice-save-status").textContent = "";
    error.textContent = exception.message;
    error.hidden = false;
    error.scrollIntoView({ block: "nearest", behavior: "smooth" });
  } finally {
    if (button) button.disabled = false;
    if (activeInvoice) configureInvoiceActions(activeInvoice);
  }
}

async function duplicateActiveInvoice() {
  if (!activeInvoice?.public_id) return;
  const button = $("#duplicate-invoice");
  const error = $("#invoice-error");
  error.hidden = true;
  button.disabled = true;
  button.textContent = "Copying…";
  try {
    const invoice = await request(
      `/invoices/${activeInvoice.public_id}/duplicate`,
      { method: "POST", body: "{}" },
    );
    await Promise.all([loadInvoices(), loadCustomers()]);
    activeInvoiceWasCreatedInSession = true;
    fillInvoice(invoice);
    $("#invoice-save-status").textContent = localeText("New draft created", "Ny kladde oprettet");
  } catch (exception) {
    error.textContent = exception.message;
    error.hidden = false;
  } finally {
    button.disabled = false;
    button.textContent = "Copy to new draft";
  }
}

/*
 * Finalised invoices are kept on purpose, and the ordinary delete route refuses
 * them. Setting the system up produces test invoices that must not follow the
 * company into production, though, and there is no way back to draft - so an
 * administrator may remove one that never left the building. The server decides:
 * it refuses anything transferred to accounting or emailed to a customer. This
 * only decides whether to offer it.
 */
function isPurgeableTestInvoice() {
  return Boolean(
    currentUser?.is_admin &&
      activeInvoice?.public_id &&
      activeInvoice.status !== "draft",
  );
}

/*
 * The server refuses an invoice emailed to an address it does not recognise,
 * and names it - your own private address looks exactly like a customer's from
 * the inside. Only the administrator can tell them apart, so it asks once and
 * sends the answer back with the second attempt, where it is kept in the record
 * of the removal.
 */
async function sendPurgeRequest(id) {
  let acknowledged = [];
  for (let attempt = 0; attempt < 2; attempt++) {
    let unknownRecipients = null;
    try {
      return await request(`/purge/invoices/${id}`, {
        method: "DELETE",
        body: JSON.stringify({ acknowledged_recipients: acknowledged }),
        // The first attempt is expected to fail on an unknown recipient, so it
        // must not raise a toast the user then has to make sense of.
        feedback: attempt > 0,
        successMessage: localeText(
          "The test invoice was removed.",
          "Testfakturaen blev fjernet.",
        ),
        onErrorData: (errorData) => {
          if (errorData?.code === "nimble_ltc_purge_recipients") {
            unknownRecipients = errorData?.data?.recipients || [];
          }
        },
      });
    } catch (exception) {
      if (!unknownRecipients || unknownRecipients.length === 0) throw exception;
      const list = unknownRecipients.join(", ");
      const accepted = window.confirm(
        localeText(
          `This invoice was emailed to ${list}.\n\nThat is not one of the company's own addresses, so it may have gone to a customer. If it is your own address, and no customer ever received this invoice, confirm to remove it anyway. The address is kept in the record of the removal.`,
          `Denne faktura er sendt på mail til ${list}.\n\nDet er ikke en af firmaets egne adresser, så den kan være gået til en kunde. Er det din egen adresse, og har ingen kunde modtaget fakturaen, så bekræft for at fjerne den alligevel. Adressen gemmes i registreringen af sletningen.`,
        ),
      );
      if (!accepted) return null;
      acknowledged = unknownRecipients;
    }
  }
  return null;
}

async function purgeTestInvoice(reload = []) {
  const id = activeInvoice?.public_id;
  const number = String(activeInvoice?.invoice_number || "").trim();
  if (!id) return false;

  const errorElement = $("#invoice-error");
  if (errorElement) errorElement.hidden = true;

  if (number === "") {
    // The number is what confirms the deletion, so without one there is no way
    // to confirm it - say so rather than doing nothing when the user types.
    if (errorElement) {
      errorElement.textContent = localeText(
        "This invoice has no number, so it cannot be removed here.",
        "Denne faktura har intet nummer og kan derfor ikke fjernes her.",
      );
      errorElement.hidden = false;
    }
    return false;
  }

  // Typing the number, rather than clicking OK: this deletes a finalised
  // document, and it must not be possible to do by reflex.
  const typed = window.prompt(
    localeText(
      `Delete invoice ${number} permanently?\n\nThis is only meant for test data from before you went live. The plugin can see that it was never transferred to accounting and never emailed from here - it cannot see whether you printed it or sent the PDF yourself. If the customer has it, keep it.\n\nType ${number} to confirm.`,
      `Slet faktura ${number} permanent?\n\nDet er kun tænkt til testdata fra før idriftsættelse. Systemet kan se, at den aldrig er overført til regnskab og aldrig sendt herfra - det kan ikke se, om du selv har printet den eller sendt PDF'en. Har kunden den, så behold den.\n\nSkriv ${number} for at bekræfte.`,
    ),
    "",
  );
  if (typed === null || typed.trim() !== number) return false;
  try {
    // null means the user answered no to the recipient question.
    if ((await sendPurgeRequest(id)) === null) return false;
    $("#invoice-dialog")?.close();
    await Promise.all(reload.map((loader) => loader()));
    await Promise.all([loadDashboard(), loadNotifications()]);
    return true;
  } catch (exception) {
    if (errorElement) {
      errorElement.textContent = exception.message;
      errorElement.hidden = false;
    }
    return false;
  }
}

async function deleteRecord({ entity, id, label, dialog, error, reload = [], skipConfirm = false }) {
  if (
    !id ||
    (!skipConfirm &&
    !window.confirm(
      `Are you sure you want to delete ${label}? This action cannot be undone.`,
    ))
  )
    return false;
  const errorElement = $(error);
  if (errorElement) errorElement.hidden = true;
  try {
    await request(`/delete/${entity}/${id}`, { method: "DELETE", body: "{}" });
    $(dialog)?.close();
    await Promise.all(reload.map((loader) => loader()));
    await Promise.all([loadDashboard(), loadNotifications()]);
    return true;
  } catch (exception) {
    if (errorElement) {
      errorElement.textContent = exception.message;
      errorElement.hidden = false;
    } else {
      window.alert(exception.message);
    }
    return false;
  }
}

async function toggleLeadArchived() {
  const id = activeLead?.public_id;
  if (!id) return false;
  const isArchived = Boolean(activeLead.archived);
  if (
    !isArchived &&
    !window.confirm(
      localeText(
        "Archive this enquiry? It is hidden from the main enquiries list until you unarchive it - nothing is deleted.",
        "Arkivér denne henvendelse? Den skjules fra hovedlisten over henvendelser, indtil du afarkiverer den igen - intet slettes.",
      ),
    )
  )
    return false;
  const errorElement = $("#detail-error");
  if (errorElement) errorElement.hidden = true;
  try {
    await request(`/leads/${id}`, {
      method: "PATCH",
      body: JSON.stringify({ archived: !isArchived }),
      successMessage: isArchived
        ? localeText("The enquiry has been unarchived.", "Henvendelsen er afarkiveret.")
        : localeText("The enquiry has been archived.", "Henvendelsen er arkiveret."),
    });
    $("#detail-dialog")?.close();
    await Promise.all([loadLeads(), loadCustomers()]);
    await Promise.all([loadDashboard(), loadNotifications()]);
    return true;
  } catch (exception) {
    if (errorElement) {
      errorElement.textContent = exception.message;
      errorElement.hidden = false;
    } else {
      window.alert(exception.message);
    }
    return false;
  }
}

/**
 * Permanent deletion of an enquiry. Archiving is the safe default offered
 * next to it; this is the deliberate choice, so the confirmation spells out
 * exactly what disappears - and warns separately when the enquiry belongs to
 * a customer, where it is that customer's history being removed.
 */
/*
 * Hvad en sletning koster, sagt i tal.
 *
 * Advarslen sagde, at tilknyttede opgaver "mister deres forbindelse til
 * henvendelsen", og det lyder harmløst. Det, der faktisk skete, var at en
 * opgave til 20.400 kr. forsvandt ud af vundet værdi uden at sige noget:
 * henvendelsen var væk, og så var der ingen sag at lægge beløbet på. Det blev
 * først opdaget, fordi nogen undrede sig over et kort.
 *
 * Valget er det samme som før. Prisen skal bare stå på skærmen, mens det
 * træffes.
 */
function deleteLeadCost(leadId) {
  const egne = (liste) =>
    (Array.isArray(liste) ? liste : []).filter((row) => row?.lead_id === leadId);
  const opgaver = egne(typeof jobs === "undefined" ? [] : jobs);
  const tilbud = egne(typeof quotes === "undefined" ? [] : quotes).length;
  const fakturaer = egne(typeof invoices === "undefined" ? [] : invoices).length;
  const vaerdi = opgaver.reduce(
    (sum, job) =>
      sum + Number(job?.economy_ex_vat_minor || job?.budget_minor || 0),
    0,
  );

  const saetninger = [];
  if (opgaver.length > 0) {
    const en = opgaver.length === 1;
    saetninger.push(
      localeText(
        `${opgaver.length} ${en ? "job" : "jobs"} worth ${formatMoney(vaerdi)} ${en ? "loses its" : "lose their"} enquiry and ${en ? "stops" : "stop"} counting towards won value.`,
        `${opgaver.length} ${en ? "opgave" : "opgaver"} til ${formatMoney(vaerdi)} mister ${en ? "sin" : "deres"} henvendelse og tæller ikke længere med i vundet værdi.`,
      ),
    );
  }
  /* Tilbud og fakturaer mister også forbindelsen, men de hænger i forvejen
     på kunden og forsvinder ikke ud af noget - derfor kun antallet, ikke et
     beløb, der ser ud til at gå tabt. Og i deres egen sætning: to "og" i
     træk er en sætning, ingen læser færdig. */
  const andre = [];
  if (tilbud > 0) {
    andre.push(
      localeText(
        `${tilbud} ${tilbud === 1 ? "quote" : "quotes"}`,
        `${tilbud} tilbud`,
      ),
    );
  }
  if (fakturaer > 0) {
    andre.push(
      localeText(
        `${fakturaer} ${fakturaer === 1 ? "invoice" : "invoices"}`,
        `${fakturaer} ${fakturaer === 1 ? "faktura" : "fakturaer"}`,
      ),
    );
  }
  if (andre.length > 0) {
    const ét = tilbud + fakturaer === 1;
    saetninger.push(
      localeText(
        `${andre.join(" and ")} ${ét ? "also loses its" : "also lose their"} link.`,
        `${andre.join(" og ")} mister ${ét ? "også sin" : "også deres"} forbindelse.`,
      ),
    );
  }
  if (saetninger.length === 0) return "";

  return (
    localeText(" What it costs here: ", " Det koster her: ") +
    saetninger.join(" ")
  );
}

async function deleteActiveLead() {
  const id = activeLead?.public_id;
  if (!id) return false;
  const isWon = String(activeLead?.status || "") === "won";
  const customerName = String(activeLead?.contact?.name || "").trim();
  /*
   * Hent listerne, før prisen regnes.
   *
   * De indlæses først, når deres egen side åbnes, og en henvendelse kan
   * slettes uden at nogen har været forbi Opgaver. Første udgave af det her
   * regnede derfor på en tom liste og sagde ingenting - præcis i det
   * tilfælde, sætningen findes for. Målt i drift, ikke gættet.
   *
   * Svigter hentningen, falder advarslen tilbage til sin almindelige tekst.
   * En sletning må ikke blive umulig, fordi et opslag ikke svarede.
   */
  try {
    await Promise.all(
      [
        typeof loadJobs === "function" ? loadJobs() : null,
        typeof loadQuotes === "function" ? loadQuotes() : null,
        typeof loadInvoices === "function" ? loadInvoices() : null,
      ].filter(Boolean),
    );
  } catch (_error) {
    /* Advarslen siger stadig det, den altid har sagt. */
  }
  const pris = deleteLeadCost(id);
  if (
    !window.confirm(
      localeText(
        "Delete this enquiry permanently? Its notes, actions and activity history are deleted with it and cannot be restored. Linked quotes, jobs and invoices are kept, but lose their link to the enquiry. Archive it instead if you only want it out of the list." + pris,
        "Slet denne henvendelse permanent? Noter, handlinger og aktivitetshistorik slettes med den og kan ikke gendannes. Tilknyttede tilbud, opgaver og fakturaer bevares, men mister deres forbindelse til henvendelsen. Arkivér den i stedet, hvis du blot vil have den væk fra listen." + pris,
      ),
    )
  )
    return false;
  if (
    isWon &&
    !window.confirm(
      localeText(
        `This enquiry became the customer ${customerName || "(unnamed)"}. Deleting it leaves that customer without this enquiry and without its history. The customer itself is kept. Delete anyway?`,
        `Denne henvendelse blev til kunden ${customerName || "(uden navn)"}. Sletter du den, står kunden tilbage uden denne henvendelse og uden dens historik. Selve kunden bevares. Slet alligevel?`,
      ),
    )
  )
    return false;
  return deleteRecord({
    entity: "leads",
    id,
    label: localeText("this enquiry", "denne henvendelse"),
    dialog: "#detail-dialog",
    error: "#detail-error",
    reload: [loadLeads, loadCustomers, loadQuotes, loadJobs, loadInvoices],
    skipConfirm: true,
  });
}

document
  .querySelectorAll(".nav-item[data-view]")
  .forEach((button) =>
    button.addEventListener("click", () => setView(button.dataset.view)),
  );
document
  .querySelectorAll("[data-jump-view]")
  .forEach((button) =>
    button.addEventListener("click", () => setView(button.dataset.jumpView)),
  );
$("#open-sidebar").addEventListener("click", openSidebar);
$("#close-sidebar").addEventListener("click", closeSidebar);
$("#sidebar-backdrop").addEventListener("click", closeSidebar);
document.addEventListener("pointerdown", (event) => {
  const sidebar = $("#app-sidebar");
  const openButton = $("#open-sidebar");
  if (
    sidebar.classList.contains("is-open") &&
    !sidebar.contains(event.target) &&
    !openButton.contains(event.target)
  ) {
    closeSidebar();
  }

  const notificationPanel = $("#notification-panel");
  const notificationTools = document.querySelector(".notification-tools");
  if (
    notificationPanel &&
    !notificationPanel.hidden &&
    notificationTools &&
    !notificationTools.contains(event.target)
  ) {
    notificationPanel.hidden = true;
    $("#notification-button").setAttribute("aria-expanded", "false");
  }
});
document.addEventListener("keydown", (event) => {
  if (event.key === "Escape" && $("#app-sidebar").classList.contains("is-open"))
    closeSidebar();
});

$("#toggle-kpi-order").addEventListener("click", toggleKpiOrderMode);
$("#lead-search").addEventListener("input", renderLeads);
$("#lead-status-filter").addEventListener("change", loadLeads);
$("#lead-source-filter").addEventListener("change", renderLeads);
$("#customer-search").addEventListener("input", renderCustomers);
$("#customer-engagement-filter").addEventListener("change", renderCustomers);

$("#lead-rows").addEventListener("click", (event) => {
  const row = event.target.closest(".lead-row");
  if (row) openLead(row.dataset.id);
});
$("#lead-rows").addEventListener("keydown", (event) => {
  if (!["Enter", " "].includes(event.key)) return;
  const row = event.target.closest(".lead-row");
  if (row) {
    event.preventDefault();
    openLead(row.dataset.id);
  }
});

$("#customer-rows").addEventListener("click", (event) => {
  if (event.target.closest("[data-status-select]")) return;
  const row = event.target.closest(".customer-row");
  if (row) openCustomer(row.dataset.id);
});
$("#customer-rows").addEventListener("keydown", (event) => {
  if (!["Enter", " "].includes(event.key)) return;
  if (event.target.closest("[data-status-select]")) return;
  const row = event.target.closest(".customer-row");
  if (row) {
    event.preventDefault();
    openCustomer(row.dataset.id);
  }
});
$("#customer-rows").addEventListener("click", (event) => {
  const select = event.target.closest("[data-status-select]");
  if (select) event.stopPropagation();
});
$("#customer-rows").addEventListener("change", (event) => {
  const select = event.target.closest("[data-status-select]");
  if (!select) return;
  updateCustomerEngagementStatus(select.dataset.id, select.value).catch(() => {});
});
$$(".customer-table th[data-sort]").forEach((th) => {
  th.classList.add("sortable-th");
  th.tabIndex = 0;
  th.setAttribute("role", "button");
  const applySort = () => {
    const key = th.dataset.sort;
    if (customerSort.by === key) {
      customerSort.dir = customerSort.dir === "asc" ? "desc" : "asc";
    } else {
      customerSort = { by: key, dir: key === "name" || key === "address" || key === "status" ? "asc" : "desc" };
    }
    renderCustomers();
  };
  th.addEventListener("click", applySort);
  th.addEventListener("keydown", (event) => {
    if (event.key === "Enter" || event.key === " ") {
      event.preventDefault();
      applySort();
    }
  });
});

$("#invoice-rows").addEventListener("click", (event) => {
  const row = event.target.closest(".invoice-row");
  if (row) openInvoice(row.dataset.id);
});
$("#invoice-rows").addEventListener("keydown", (event) => {
  if (!["Enter", " "].includes(event.key)) return;
  const row = event.target.closest(".invoice-row");
  if (row) {
    event.preventDefault();
    openInvoice(row.dataset.id);
  }
});

$("#recent-lead-rows").addEventListener("click", (event) => {
  const row = event.target.closest(".lead-row");
  if (row) openLead(row.dataset.id);
});
$("#recent-lead-rows").addEventListener("keydown", (event) => {
  if (!["Enter", " "].includes(event.key)) return;
  const row = event.target.closest(".lead-row");
  if (row) {
    event.preventDefault();
    openLead(row.dataset.id);
  }
});
$("#due-invoice-rows").addEventListener("click", (event) => {
  const row = event.target.closest(".invoice-row");
  if (row) openInvoice(row.dataset.id);
});
$("#due-invoice-rows").addEventListener("keydown", (event) => {
  if (!["Enter", " "].includes(event.key)) return;
  const row = event.target.closest(".invoice-row");
  if (row) {
    event.preventDefault();
    openInvoice(row.dataset.id);
  }
});

$("#login-form").addEventListener("submit", async (event) => {
  event.preventDefault();
  const loginForm = event.currentTarget;
  const form = new FormData(loginForm);
  const error = $("#login-error");
  error.hidden = true;
  const payload = Object.fromEntries(form);
  if (!String(payload.otp || "").trim()) delete payload.otp;
  // An unchecked box is simply absent from FormData; a checked one is "1".
  payload.remember_device = Boolean(payload.remember_device);
  try {
    const data = await request("/auth/login", {
      method: "POST",
      body: JSON.stringify(payload),
      errorMessage: "",
      onErrorData: (errorData) => {
        // Nimble Security two-factor: reveal the code field and keep the password.
        if (errorData?.data?.requires_otp) {
          const field = $("#login-otp-field");
          field.hidden = false;
          field.querySelector("input")?.focus();
          const remember = $("#login-remember-device-field");
          if (remember) remember.hidden = false;
        }
      },
    });
    $("#login-otp-field").hidden = true;
    const rememberField = $("#login-remember-device-field");
    if (rememberField) rememberField.hidden = true;
    if (loginForm?.elements?.otp) loginForm.elements.otp.value = "";
    setCsrfToken(data.csrf);
    if (config.locked) {
      /*
       * This page was served stripped - no company settings, no VAT rates, no
       * payment details - because there was no session when it was requested.
       * Those values are read once when the page loads, so they cannot be
       * filled in afterwards. Now that there is a session, ask for the page
       * again and get the real one.
       */
      location.reload();
      return;
    }
    if (!ensureCurrentAddonUi(data)) return;
    currentUser = data.user;
    await Promise.allSettled([
      loadLeads(),
      loadInvoices(),
      loadCustomers(),
      loadQuotes(),
      loadJobs(),
      loadSettings(),
      loadNotifications(),
    ]);
    showDashboard(data.user);
    setView(storedView());
    void loadOnboarding(true);
  } catch (exception) {
    error.textContent = exception.message;
    error.hidden = false;
  }
});

$("#logout").addEventListener("click", async () => {
  try {
    await request("/auth/logout", { method: "POST", body: "{}" });
  } catch {}
  setCsrfToken("");
  showLogin();
});

const createDialog = $("#lead-dialog");
function createLeadActionRow(action = {}) {
  const type = action.type || "followup";
  return `<div class="create-lead-action-row"><label>${escapeHtml(localeText("Type", "Type"))}<select data-create-action="type">${actionTypeOptions(type)}</select></label><label>${escapeHtml(localeText("Date and time", "Dato og tidspunkt"))}<input data-create-action="scheduled_at" type="datetime-local" required value="${escapeHtml(action.scheduled_at || defaultActionDateTimeLocal())}"></label><label class="create-action-note">${escapeHtml(localeText("Note", "Note"))}<textarea data-create-action="note" rows="2">${escapeHtml(action.note || "")}</textarea></label><button type="button" class="icon remove-create-lead-action" aria-label="${escapeHtml(localeText("Remove action", "Fjern handling"))}">×</button></div>`;
}
function resetCreateLeadActions() {
  $("#create-lead-action-rows").innerHTML = "";
}
// ---------------------------------------------------------------------------
// Duplicate customer warning
//
// The server matches on email or phone, not on the name it shows. A warning
// that only names the other customer leaves the operator guessing, and the
// browser's confirm() only has room for two answers - so "create anyway" used
// to be the only way forward even when the match was plainly wrong.
// ---------------------------------------------------------------------------
/*
 * Advarslen gaelder nu to slags kendte kontakter, og de skal ikke have den
 * samme saetning.
 *
 * En etableret kunde er én ting. En prospect med en henvendelse i gang er en
 * anden - og faar man at vide, at vedkommende "allerede er kunde", passer det
 * ikke, og saa er det den slags besked man klikker forbi uden at laese. Netop
 * dét var hullet: to ens henvendelser paa den samme prospect gik igennem
 * uden at nogen blev spurgt.
 */
function duplicateIsOpenEnquiry(data) {
  return String(data?.match_kind || "customer") === "open_enquiry";
}

function duplicateMatchSentence(data) {
  const name = String(data?.customer_name || "").trim();
  const field = String(data?.matched_field || "");
  const value = String(data?.matched_value || "").trim();
  const aaben = duplicateIsOpenEnquiry(data);
  const who =
    name ||
    (aaben
      ? localeText("An existing contact", "En eksisterende kontakt")
      : localeText("An existing customer", "En eksisterende kunde"));
  const detalje =
    field === "phone" && value
      ? localeText(`the phone number ${value}`, `telefonnummeret ${value}`)
      : field === "email" && value
        ? localeText(`the email address ${value}`, `e-mailadressen ${value}`)
        : localeText(
            "this email address or phone number",
            "denne e-mailadresse eller dette telefonnummer",
          );
  return aaben
    ? localeText(
        `${who} already has an enquiry under way with ${detalje}.`,
        `${who} har allerede en henvendelse i gang med ${detalje}.`,
      )
    : localeText(`${who} is already a customer with ${detalje}.`, `${who} er allerede kunde med ${detalje}.`);
}

/** @returns {Promise<"separate"|"existing"|"cancel">} */
function askDuplicateCustomer(data) {
  const dialog = $("#duplicate-customer-dialog");
  const message = $("#duplicate-customer-message");
  if (!dialog || !message) {
    return Promise.resolve(window.confirm(duplicateMatchSentence(data)) ? "separate" : "cancel");
  }
  message.textContent = duplicateMatchSentence(data);
  /*
   * Overskrift og knapper siger "kunde". Er fundet en prospect, er det
   * forkert, og en forkert besked bliver ikke laest. Teksten saettes derfor
   * her frem for i skabelonen - oversaettelseslaget rører ikke ved en
   * streng, det ikke har en noegle til.
   */
  const aabenSag = duplicateIsOpenEnquiry(data);
  const overskrift = dialog.querySelector(".dialog-header h2");
  if (overskrift) {
    overskrift.textContent = aabenSag
      ? localeText("This contact may already exist", "Kontakten findes måske allerede")
      : localeText("This customer may already exist", "Kunden findes måske allerede");
  }
  const separat = $("#duplicate-create-separate");
  if (separat) {
    separat.textContent = aabenSag
      ? localeText("Create a separate contact", "Opret en separat kontakt")
      : localeText("Create a separate customer", "Opret en separat kunde");
  }
  /*
   * Maerkatet og forklaringen siger ogsaa "kunde". Lader man to af dem staa,
   * har man rettet overskriften og efterladt resten - og en besked, der
   * halvt passer, er stadig en besked man klikker forbi.
   */
  const maerkat = dialog.querySelector(".dialog-header .eyebrow");
  if (maerkat) {
    maerkat.textContent = aabenSag ? localeText("Contact", "Kontakt") : localeText("Customer", "Kunde");
  }
  const forklaring = dialog.querySelector(".dialog-body .muted");
  if (forklaring) {
    forklaring.textContent = aabenSag
      ? localeText(
          "Check that detail before you continue. If it does not belong to the person you are entering, the match is wrong and a separate contact is the right answer.",
          "Tjek den oplysning, før du går videre. Hører den ikke til den person, du er ved at oprette, er fundet forkert, og en separat kontakt er det rigtige valg.",
        )
      : localeText(
          "Check that detail before you continue. If it does not belong to the person you are entering, the match is wrong and a separate customer is the right answer.",
          "Tjek den oplysning, før du går videre. Hører den ikke til den person, du er ved at oprette, er fundet forkert, og en separat kunde er det rigtige valg.",
        );
  }
  const openExisting = $("#duplicate-open-existing");
  if (openExisting) openExisting.hidden = !data?.customer_public_id;
  if (openExisting) {
    openExisting.textContent = aabenSag
      ? localeText("Open the existing contact", "Åbn den eksisterende kontakt")
      : localeText("Open the existing customer", "Åbn den eksisterende kunde");
  }

  return new Promise((resolve) => {
    let settled = false;
    const handlers = new Map();
    const buttons = [
      [$("#duplicate-create-separate"), "separate"],
      [$("#duplicate-open-existing"), "existing"],
      [$("#duplicate-cancel"), "cancel"],
      [$("#close-duplicate-customer"), "cancel"],
    ];
    /*
     * Escape means cancel. Listening for "cancel" rather than "close" matters:
     * close() queues its event, so a close from the previous time the dialog
     * was used arrives after the next showModal() and would shut it again
     * immediately. "cancel" only fires for Escape, and preventing it leaves
     * the closing to finish().
     */
    const onCancel = (event) => {
      event.preventDefault();
      finish("cancel");
    };
    function finish(choice) {
      if (settled) return;
      settled = true;
      buttons.forEach(([button, value]) => button?.removeEventListener("click", handlers.get(value)));
      dialog.removeEventListener("cancel", onCancel);
      if (dialog.open) dialog.close();
      resolve(choice);
    }
    buttons.forEach(([button, value]) => {
      if (!button) return;
      if (!handlers.has(value)) handlers.set(value, () => finish(value));
      button.addEventListener("click", handlers.get(value));
    });
    dialog.addEventListener("cancel", onCancel);
    dialog.showModal();
  });
}

/*
 * Skal der laves en henvendelse paa den kunde, der lige blev oprettet?
 *
 * En kunde oprettet direkte har ingen henvendelse, og saa er der intet at
 * haenge en pris, en opgave eller en faktura paa - kunden staar uden for
 * henvendelsestallene, og det kan ingen se paa selve oprettelsen. Derfor
 * spoerges der med det samme, mens man staar ved kunden.
 *
 * Ikke et krav. Flytter man et bestaaende kundekartotek ind, er svaret nej
 * hver gang, og et krav ville spaerre for det. Listen maerker i stedet de
 * kunder, der ingen henvendelse har, saa fravalget er til at se bagefter.
 */
function askCustomerEnquiry() {
  const dialog = $("#customer-enquiry-dialog");
  if (!dialog) {
    return Promise.resolve(
      window.confirm(
        localeText(
          "Create an enquiry for this customer?",
          "Skal der oprettes en henvendelse på kunden?",
        ),
      ),
    );
  }

  return new Promise((resolve) => {
    let settled = false;
    const handlers = new Map();
    const buttons = [
      [$("#customer-enquiry-create"), true],
      [$("#customer-enquiry-skip"), false],
      [$("#close-customer-enquiry"), false],
    ];
    // Samme grund som i askDuplicateCustomer: "cancel" fyrer kun ved Escape.
    const onCancel = (event) => {
      event.preventDefault();
      finish(false);
    };
    function finish(choice) {
      if (settled) return;
      settled = true;
      buttons.forEach(([button, value]) => button?.removeEventListener("click", handlers.get(value)));
      dialog.removeEventListener("cancel", onCancel);
      if (dialog.open) dialog.close();
      resolve(choice);
    }
    buttons.forEach(([button, value]) => {
      if (!button) return;
      if (!handlers.has(value)) handlers.set(value, () => finish(value));
      button.addEventListener("click", handlers.get(value));
    });
    dialog.addEventListener("cancel", onCancel);
    dialog.showModal();
  });
}

async function openCreateLead(prefillContact = null) {
  await ensureAssignableUsers();
  resetCreateLeadActions();
  $("#create-lead-action-rows").insertAdjacentHTML(
    "beforeend",
    createLeadActionRow(),
  );
  const form = $("#lead-form");
  const preferred =
    Number(currentUser?.id || 0) ||
    Number(companySettings?.default_responsible_user_id || 0);
  form.reset();
  fillContactFields(form, prefillContact || {});
  if (!prefillContact) applyDefaultCountry(form);
  refreshBillingSameAsWork(form);
  // Started from a customer record: the contact is deliberately an existing
  // customer, so skip the duplicate warning that manual entry otherwise gets.
  createLeadForCustomer = prefillContact ? String(prefillContact.public_id || "") : "";
  fillResponsibleUserSelect(form.elements.responsible_user_ids, [], preferred);
  createDialog.showModal();
}
function collectCreateLeadActions() {
  return [...document.querySelectorAll(".create-lead-action-row")].map(
    (row) => ({
      action_type: row.querySelector('[data-create-action="type"]').value,
      scheduled_at:
        row.querySelector('[data-create-action="scheduled_at"]').value || null,
      note: row.querySelector('[data-create-action="note"]').value.trim(),
    }),
  );
}
$("#global-search-trigger").addEventListener("click", openGlobalSearch);
$("#close-global-search").addEventListener("click", () => $("#global-search-dialog").close());
$("#global-search-input").addEventListener("input", (event) =>
  renderGlobalSearchResults(event.currentTarget.value),
);
$("#global-search-results").addEventListener("click", (event) => {
  const button = event.target.closest("[data-search-type]");
  if (!button) return;
  void openGlobalSearchResult(button.dataset.searchType, button.dataset.searchId);
});

// Wrapped: as a bare listener the click Event arrives as prefillContact,
// which is truthy, so the default country was never applied.
$("#new-lead").addEventListener("click", () => void openCreateLead());
document
  .querySelectorAll(".quick-new-lead")
  .forEach((button) => button.addEventListener("click", () => void openCreateLead()));
$("#add-create-lead-action").addEventListener("click", () =>
  $("#create-lead-action-rows").insertAdjacentHTML(
    "beforeend",
    createLeadActionRow(),
  ),
);
$("#create-lead-action-rows").addEventListener("click", (event) => {
  const button = event.target.closest(".remove-create-lead-action");
  if (button) button.closest(".create-lead-action-row").remove();
});
$("#close-dialog").addEventListener("click", () => createDialog.close());
$("#cancel-dialog").addEventListener("click", () => createDialog.close());

$("#lead-form").addEventListener("submit", async (event) => {
  event.preventDefault();
  const formElement = event.currentTarget;
  const raw = Object.fromEntries(new FormData(formElement));
  const actions = collectCreateLeadActions();
  const error = $("#lead-error");
  error.hidden = true;

  const responsibleIds = selectedResponsibleUserIds(
    formElement.elements.responsible_user_ids,
  );
  if (!responsibleIds.length) {
    error.textContent = localeText(
      "Choose at least one responsible user.",
      "Vælg mindst én ansvarlig.",
    );
    error.hidden = false;
    return;
  }

  const payload = {
    contact: readContactFields(formElement),
    contact_public_id: createLeadForCustomer,
    source: raw.source,
    // Empty unless someone said the enquiry arrived earlier; the server reads
    // an empty value as "not stated" and the row falls back to its own clock.
    received_at: raw.received_at || "",
    responsible_user_ids: responsibleIds,
    subject: raw.subject,
    description: raw.description,
    actions,
  };

  let lastErrorData = null;
  const submitLead = (confirmExisting) =>
    request("/leads", {
      method: "POST",
      body: JSON.stringify({ ...payload, confirm_existing_customer: confirmExisting }),
      onErrorData: (data) => {
        lastErrorData = data;
      },
    });
  const submitLeadFor = (contactPublicId) =>
    request("/leads", {
      method: "POST",
      body: JSON.stringify({ ...payload, contact_public_id: contactPublicId }),
      onErrorData: (data) => {
        lastErrorData = data;
      },
    });

  try {
    try {
      await submitLead(Boolean(createLeadForCustomer));
    } catch (exception) {
      if (lastErrorData?.code === "nimble_ltc_duplicate_customer") {
        const match = lastErrorData?.data;
        const choice = await askDuplicateCustomer(match);
        if (choice === "cancel") return;
        if (choice === "existing") {
          // Deliberately the same person: bind the enquiry to that customer
          // instead of creating a second record for them.
          await submitLeadFor(String(match?.customer_public_id || ""));
        } else {
          await submitLead(true);
        }
      } else {
        throw exception;
      }
    }
    formElement.reset();
    resetCreateLeadActions();
    createDialog.close();
    await Promise.all([loadLeads(), loadCustomers()]);
  } catch (exception) {
    error.textContent = exception.message;
    error.hidden = false;
  }
});

$("#close-detail").addEventListener("click", () => $("#detail-dialog").close());

$("#detail-form").addEventListener("submit", async (event) => {
  event.preventDefault();
  await saveLead(event.currentTarget, event.submitter?.dataset.close === "1");
});

$("#detail-form").elements.responsible_user_ids.addEventListener("change", (event) => {
  updateResponsibleRequirement(event.currentTarget.form, $("#lead-missing-responsible-warning"));
});

$("#new-invoice").addEventListener("click", openNewInvoiceDialog);
$("#close-new-invoice").addEventListener("click", () =>
  $("#new-invoice-dialog").close(),
);
$("#cancel-new-invoice").addEventListener("click", () =>
  $("#new-invoice-dialog").close(),
);
$("#new-invoice-form").elements.customer_id.addEventListener(
  "change",
  refreshNewInvoiceRelations,
);
$("#new-invoice-form").elements.job_id.addEventListener("change", (event) => {
  const job = jobs.find((item) => item.public_id === event.currentTarget.value);
  const form = $("#new-invoice-form");
  if (!job) return;
  if (job.lead_id && [...form.elements.lead_id.options].some((option) => option.value === job.lead_id))
    form.elements.lead_id.value = job.lead_id;
  if (job.quote_id && [...form.elements.quote_id.options].some((option) => option.value === job.quote_id))
    form.elements.quote_id.value = job.quote_id;
});
$("#new-invoice-form").addEventListener("submit", async (event) => {
  event.preventDefault();
  const form = event.currentTarget;
  const error = $("#new-invoice-error");
  const submit = event.submitter || form.querySelector('button[type="submit"]');
  error.hidden = true;
  if (!form.elements.customer_id.value) {
    error.textContent = "Select a customer first.";
    error.hidden = false;
    return;
  }
  submit.disabled = true;
  submit.textContent = "Creating…";
  try {
    const invoice = await request("/invoices", {
      method: "POST",
      body: JSON.stringify({
        customer_id: form.elements.customer_id.value,
        lead_id: form.elements.lead_id.value,
        quote_id: form.elements.quote_id.value,
        job_id: form.elements.job_id.value,
      }),
    });
    $("#new-invoice-dialog").close();
    await Promise.all([loadInvoices(), loadCustomers(), loadJobs()]);
    await openInvoice(invoice.public_id, invoice, { newDraft: true });
  } catch (exception) {
    error.textContent = exception.message;
    error.hidden = false;
  } finally {
    submit.disabled = false;
    submit.textContent = "Create invoice draft";
  }
});

$("#customer-invoice-list").addEventListener("click", async (event) => {
  const item = event.target.closest(".customer-invoice-item");
  if (!item) return;
  $("#detail-dialog").close();
  await openInvoice(item.dataset.invoiceId);
});

$("#close-customer").addEventListener("click", () =>
  $("#customer-dialog").close(),
);
$("#customer-detail-form").addEventListener("submit", async (event) => {
  event.preventDefault();
  await saveCustomer(
    event.currentTarget,
    event.submitter?.dataset.close === "1",
  );
});
$("#customer-lead-rows").addEventListener("click", async (event) => {
  const row = event.target.closest(".customer-related-row");
  if (!row) return;
  $("#customer-dialog").close();
  await openLead(row.dataset.leadId);
});
$("#customer-lead-rows").addEventListener("keydown", async (event) => {
  if (!["Enter", " "].includes(event.key)) return;
  const row = event.target.closest(".customer-related-row");
  if (!row) return;
  event.preventDefault();
  $("#customer-dialog").close();
  await openLead(row.dataset.leadId);
});
$("#customer-detail-invoices").addEventListener("click", async (event) => {
  const item = event.target.closest(".customer-invoice-item");
  if (!item) return;
  $("#customer-dialog").close();
  await openInvoice(item.dataset.invoiceId);
});

$("#customer-actions-list").addEventListener("click", async (event) => {
  const button = event.target.closest("[data-action-op]");
  if (!button) return;
  const row = button.closest(".lead-action-item");
  const actionId = row?.dataset.actionId;
  const leadId = row?.dataset.leadId;
  if (!row || !actionId || !leadId) return;
  const op = button.dataset.actionOp;
  const error = row.querySelector(".lead-action-row-error");
  if (op === "delete" && !window.confirm(localeText("Delete this action?", "Slet denne handling?"))) return;
  if (error) error.hidden = true;
  button.disabled = true;
  try {
    if (op === "delete") {
      await request(`/leads/${leadId}/actions/${actionId}`, {
        method: "DELETE",
        body: "{}",
      });
    } else {
      const payload = {};
      if (op === "complete") payload.completed = true;
      if (op === "reopen") payload.completed = false;
      if (op === "save") {
        payload.action_type = row.querySelector('[data-action-field="action_type"]').value;
        payload.scheduled_at = row.querySelector('[data-action-field="scheduled_at"]').value;
        payload.note = row.querySelector('[data-action-field="note"]').value.trim();
        if (!payload.scheduled_at) throw new Error(localeText("Date and time are required.", "Dato og tidspunkt er påkrævet."));
      }
      await request(`/leads/${leadId}/actions/${actionId}`, {
        method: "PATCH",
        body: JSON.stringify(payload),
      });
    }
    await Promise.all([refreshOpenCustomerCard(), loadLeads()]);
  } catch (exception) {
    if (error) {
      error.textContent = exception.message;
      error.hidden = false;
    }
  } finally {
    if (button.isConnected) button.disabled = false;
  }
});

/*
 * Ny handling fra kundekortet.
 *
 * Handlingen hoerer til en henvendelse - det er der, den bliver til status og
 * til naeste skridt - men den skal kunne skrives ind dér, hvor man staar, naar
 * telefonen har ringet. Har kunden kun én henvendelse, er der intet at vaelge
 * imellem, og saa vises vaelgeren ikke.
 */
function customerActionLeads() {
  return [...(activeCustomer?.leads || [])].sort((a, b) =>
    String(b.created_at || "").localeCompare(String(a.created_at || "")),
  );
}

function resetCustomerActionEditor() {
  const editor = $("#customer-action-editor");
  if (!editor) return;
  $("#customer-action-error").hidden = true;
  $("#customer-action-note").value = "";
  editor.hidden = true;
}

function fillCustomerActionLeads() {
  const leads = customerActionLeads();
  const select = $("#customer-action-lead");
  const field = $("#customer-action-lead-field");
  if (!select || !field) return leads;
  select.innerHTML = leads
    .map(
      (lead) =>
        `<option value="${escapeHtml(lead.public_id)}">${escapeHtml(
          lead.subject || labelForStatus(lead.status),
        )}${lead.archived ? ` (${escapeHtml(localeText("Archived", "Arkiveret"))})` : ""}</option>`,
    )
    .join("");
  const aaben = leads.find((lead) => !lead.archived);
  if (aaben) select.value = aaben.public_id;
  // Én henvendelse er ikke et valg.
  field.hidden = leads.length < 2;
  return leads;
}

function syncCustomerAddActionButton() {
  const button = $("#customer-add-action");
  if (!button) return;
  const leads = customerActionLeads();
  button.hidden = leads.length === 0;
}

$("#customer-add-action").addEventListener("click", () => {
  const editor = $("#customer-action-editor");
  if (!editor) return;
  const leads = fillCustomerActionLeads();
  if (leads.length === 0) return;
  $("#customer-action-type").value = "phone";
  $("#customer-action-done").checked = true;
  $("#customer-action-date").value = nowDateTimeLocal();
  $("#customer-action-note").value = "";
  $("#customer-action-error").hidden = true;
  editor.hidden = false;
  $("#customer-action-type").focus();
});

$("#customer-action-cancel").addEventListener("click", resetCustomerActionEditor);

$("#customer-action-done").addEventListener("change", () => {
  syncActionDateToMode($("#customer-action-date"), $("#customer-action-done"));
});

$("#customer-action-create").addEventListener("click", async () => {
  const button = $("#customer-action-create");
  const error = $("#customer-action-error");
  const leadId = $("#customer-action-lead").value;
  const scheduledAt = $("#customer-action-date").value;
  error.hidden = true;
  if (!leadId) {
    error.textContent = localeText(
      "The action belongs to an enquiry, and this customer has none.",
      "Handlingen hører til en henvendelse, og kunden har ingen.",
    );
    error.hidden = false;
    return;
  }
  if (!scheduledAt) {
    error.textContent = localeText("Date and time are required.", "Dato og tidspunkt er påkrævet.");
    error.hidden = false;
    return;
  }
  button.disabled = true;
  try {
    await request(`/leads/${leadId}/actions`, {
      method: "POST",
      body: JSON.stringify({
        action_type: $("#customer-action-type").value,
        scheduled_at: scheduledAt,
        completed: $("#customer-action-done").checked,
        note: $("#customer-action-note").value.trim(),
      }),
    });
    resetCustomerActionEditor();
    await Promise.all([refreshOpenCustomerCard(), loadLeads()]);
  } catch (exception) {
    error.textContent = exception.message;
    error.hidden = false;
  } finally {
    button.disabled = false;
  }
});

/*
 * Intern note paa kunden.
 *
 * Henvendelsen har haft feltet hele tiden; naar den er vundet, er den bare
 * ikke stedet man staar laengere. Svaret fra serveren er hele kortet, saa
 * noten staar i historikken med det samme - uden en ekstra hentning.
 *
 * Ingen <form> om feltet: panelet ligger inde i #customer-detail-form, og en
 * form inde i en form findes ikke efter browserens parser har set den. Den
 * indre tag smides vaek, og en submit-haandtering ville aldrig blive kaldt.
 */
$("#customer-note-add").addEventListener("click", async () => {
  const publicId = activeCustomer?.customer?.public_id;
  if (!publicId) return;
  const felt = $("#customer-note");
  const error = $("#customer-note-error");
  const knap = $("#customer-note-add");
  error.hidden = true;
  const note = String(felt.value || "").trim();
  if (!note) {
    felt.focus();
    return;
  }
  knap.disabled = true;
  try {
    const kort = await request(`/customers/${publicId}/events`, {
      method: "POST",
      body: JSON.stringify({ note }),
    });
    felt.value = "";
    fillCustomer(kort);
  } catch (exception) {
    error.textContent = exception.message;
    error.hidden = false;
  } finally {
    knap.disabled = false;
  }
});

$("#customer-new-invoice").addEventListener("click", async (event) => {
  const publicId = activeCustomer?.customer?.public_id;
  if (!publicId) return;
  const button = event.currentTarget;
  const error = $("#customer-detail-error");
  error.hidden = true;
  button.disabled = true;
  button.textContent = "Creating…";
  try {
    const invoice = await request(`/contacts/${publicId}/invoices`, {
      method: "POST",
      body: "{}",
    });
    $("#customer-dialog").close();
    await openInvoice(invoice.public_id, invoice, { newDraft: true });
    await Promise.all([loadInvoices(), loadCustomers(), loadJobs()]);
  } catch (exception) {
    error.textContent = exception.message;
    error.hidden = false;
  } finally {
    button.disabled = false;
    button.textContent = "New invoice draft";
  }
});
$("#customer-new-job").addEventListener("click", async () => {
  const publicId = activeCustomer?.customer?.public_id;
  if (!publicId) return;
  $("#customer-dialog").close();
  await openJob(null, publicId);
});
// Creating a customer without an enquiry first. Most customers arrive by
// winning an enquiry, but one carried over from elsewhere should not need a
// fictional enquiry to exist.
const customerCreateDialog = $("#customer-create-dialog");

function openCustomerCreate() {
  const form = $("#customer-create-form");
  form.reset();
  fillContactFields(form, {});
  applyDefaultCountry(form);
  refreshBillingSameAsWork(form);
  $("#customer-create-error").hidden = true;
  customerCreateDialog.showModal();
}

$("#new-customer")?.addEventListener("click", openCustomerCreate);
$("#close-customer-create")?.addEventListener("click", () => customerCreateDialog.close());
$("#cancel-customer-create")?.addEventListener("click", () => customerCreateDialog.close());

$("#customer-create-form")?.addEventListener("submit", async (event) => {
  event.preventDefault();
  const form = event.currentTarget;
  const error = $("#customer-create-error");
  const submitButton = form.querySelector('button[type="submit"]');
  if (submitButton?.disabled) return;
  if (submitButton) submitButton.disabled = true;
  error.hidden = true;
  let lastCustomerCreateError = null;

  const save = async (confirmExisting) =>
    request("/customers", {
      method: "POST",
      body: JSON.stringify({
        ...readContactFields(form),
        confirm_existing_customer: confirmExisting,
      }),
      feedback: false,
      onErrorData: (data) => {
        lastCustomerCreateError = data;
      },
    });

  try {
    let response;
    try {
      response = await save(false);
    } catch (exception) {
      const existing = lastCustomerCreateError?.data;
      if (lastCustomerCreateError?.code !== "nimble_ltc_duplicate_customer") throw exception;
      const choice = await askDuplicateCustomer(existing);
      if (choice === "cancel") return;
      if (choice === "existing") {
        customerCreateDialog.close();
        if (existing?.customer_public_id) await openCustomer(existing.customer_public_id);
        return;
      }
      response = await save(true);
    }

    customerCreateDialog.close();
    await loadCustomers();
    renderCustomers();
    const created = response?.customer?.public_id;
    if (!created) return;
    /*
     * Spoerg om henvendelsen, foer kundekortet aabner. Svarer man ja, er
     * kunden allerede udfyldt i henvendelsen; svarer man nej, aabner kortet
     * som foer, og listen baerer maerket.
     */
    if (await askCustomerEnquiry()) {
      await openCreateLead(response.customer);
      return;
    }
    await openCustomer(created);
  } catch (exception) {
    error.textContent = exception.message;
    error.hidden = false;
  } finally {
    if (submitButton) submitButton.disabled = false;
  }
});

// Start an enquiry from the customer record, with the customer filled in.
$("#customer-new-lead")?.addEventListener("click", async () => {
  const customer = activeCustomer?.customer;
  if (!customer?.public_id) return;
  $("#customer-dialog").close();
  await openCreateLead(customer);
});

$("#customer-new-quote").addEventListener("click", async () => {
  const publicId = activeCustomer?.customer?.public_id;
  if (!publicId) return;
  $("#customer-dialog").close();
  await openQuote(null, publicId);
});

$("#note-form").addEventListener("submit", async (event) => {
  event.preventDefault();
  if (!activeLead?.public_id) return;
  const form = event.currentTarget;
  const raw = Object.fromEntries(new FormData(form));
  const error = $("#note-error");
  error.hidden = true;
  try {
    const lead = await request(`/leads/${activeLead.public_id}/events`, {
      method: "POST",
      body: JSON.stringify({ note: raw.note }),
    });
    form.reset();
    fillDetail(lead);
  } catch (exception) {
    error.textContent = exception.message;
    error.hidden = false;
  }
});

/*
 * Nu - ikke om en time. En handling, der allerede er sket, registreres paa
 * det tidspunkt, den skete; defaultActionDateTimeLocal() er til det, der skal
 * ske senere.
 */
function nowDateTimeLocal() {
  const date = new Date();
  date.setSeconds(0, 0);
  const local = new Date(date.getTime() - date.getTimezoneOffset() * 60000);
  return local.toISOString().slice(0, 16);
}

/* Datofeltet foelger afkrydsningen, saa man ikke skal rette den i haanden. */
function syncActionDateToMode(dateField, doneBox) {
  if (!dateField || !doneBox) return;
  dateField.value = doneBox.checked ? nowDateTimeLocal() : defaultActionDateTimeLocal();
}

function resetLeadActionEditor() {
  const editor = $("#lead-action-editor");
  if (!editor) return;
  $("#lead-action-type").value = "followup";
  $("#lead-action-done").checked = false;
  $("#lead-action-date").value = defaultActionDateTimeLocal();
  $("#lead-action-note").value = "";
  $("#lead-action-error").hidden = true;
  editor.hidden = true;
}

$("#lead-add-action").addEventListener("click", () => {
  const editor = $("#lead-action-editor");
  $("#lead-action-type").value = "followup";
  $("#lead-action-done").checked = false;
  $("#lead-action-date").value = defaultActionDateTimeLocal();
  $("#lead-action-note").value = "";
  $("#lead-action-error").hidden = true;
  editor.hidden = false;
  $("#lead-action-type").focus();
});

$("#lead-action-done").addEventListener("change", () => {
  syncActionDateToMode($("#lead-action-date"), $("#lead-action-done"));
});

$("#lead-action-cancel").addEventListener("click", resetLeadActionEditor);

$("#lead-action-create").addEventListener("click", async () => {
  if (!activeLead?.public_id) return;
  const button = $("#lead-action-create");
  const error = $("#lead-action-error");
  const scheduledAt = $("#lead-action-date").value;
  error.hidden = true;
  if (!scheduledAt) {
    error.textContent = localeText("Date and time are required.", "Dato og tidspunkt er påkrævet.");
    error.hidden = false;
    return;
  }
  button.disabled = true;
  try {
    const lead = await request(`/leads/${activeLead.public_id}/actions`, {
      method: "POST",
      body: JSON.stringify({
        action_type: $("#lead-action-type").value,
        scheduled_at: scheduledAt,
        completed: $("#lead-action-done").checked,
        note: $("#lead-action-note").value.trim(),
      }),
    });
    fillDetail(lead);
    resetLeadActionEditor();
    await loadLeads();
  } catch (exception) {
    error.textContent = exception.message;
    error.hidden = false;
  } finally {
    button.disabled = false;
  }
});

$("#lead-actions-list").addEventListener("click", async (event) => {
  const button = event.target.closest("[data-action-op]");
  if (!button || !activeLead?.public_id) return;
  const row = button.closest(".lead-action-item");
  const actionId = row?.dataset.actionId;
  if (!row || !actionId) return;
  const op = button.dataset.actionOp;
  const error = row.querySelector(".lead-action-row-error");
  if (op === "delete" && !window.confirm(localeText("Delete this action?", "Slet denne handling?"))) return;
  if (error) error.hidden = true;
  button.disabled = true;
  try {
    let lead;
    if (op === "delete") {
      lead = await request(`/leads/${activeLead.public_id}/actions/${actionId}`, {
        method: "DELETE",
        body: "{}",
      });
    } else {
      const payload = {};
      if (op === "complete") payload.completed = true;
      if (op === "reopen") payload.completed = false;
      if (op === "save") {
        payload.action_type = row.querySelector('[data-action-field="action_type"]').value;
        payload.scheduled_at = row.querySelector('[data-action-field="scheduled_at"]').value;
        payload.note = row.querySelector('[data-action-field="note"]').value.trim();
        if (!payload.scheduled_at) throw new Error(localeText("Date and time are required.", "Dato og tidspunkt er påkrævet."));
      }
      lead = await request(`/leads/${activeLead.public_id}/actions/${actionId}`, {
        method: "PATCH",
        body: JSON.stringify(payload),
      });
    }
    fillDetail(lead);
    await loadLeads();
  } catch (exception) {
    if (error) {
      error.textContent = exception.message;
      error.hidden = false;
    }
  } finally {
    if (button.isConnected) button.disabled = false;
  }
});

async function closeInvoiceDialog() {
  if (invoiceCloseInProgress) return;
  const dialog = $("#invoice-dialog");
  if (!dialog.open) return;
  const willDeleteNewDraft = Boolean(
    activeInvoiceWasCreatedInSession && activeInvoice?.is_pristine,
  );
  if (
    willDeleteNewDraft &&
    !window.confirm(
      localeText(
        "Are you sure you want to delete this invoice?",
        "Er du sikker på, at du vil slette denne faktura?",
      ),
    )
  ) {
    return;
  }
  invoiceCloseInProgress = true;
  try {
    if (willDeleteNewDraft) {
      $("#invoice-save-status").textContent = "Removing empty draft…";
      await request(`/invoices/${activeInvoice.public_id}`, {
        method: "DELETE",
        body: "{}",
      });
      await Promise.all([loadInvoices(), loadCustomers()]);
    }
    activeInvoiceWasCreatedInSession = false;
    activeInvoice = null;
    dialog.close();
  } catch (exception) {
    $("#invoice-error").textContent = exception.message;
    $("#invoice-error").hidden = false;
    $("#invoice-save-status").textContent = "";
  } finally {
    invoiceCloseInProgress = false;
  }
}

$("#close-invoice").addEventListener("click", closeInvoiceDialog);
$("#invoice-dialog").addEventListener("cancel", (event) => {
  event.preventDefault();
  closeInvoiceDialog();
});
$("#add-invoice-line").addEventListener("click", () => {
  $("#invoice-lines").insertAdjacentHTML("beforeend", invoiceLineTemplate());
  recalculateInvoiceTotals();
});
$("#add-invoice-text-line").addEventListener("click", () => {
  $("#invoice-lines").insertAdjacentHTML("beforeend", invoiceLineTemplate({ type: "text" }));
  recalculateInvoiceTotals();
});
$("#invoice-form").addEventListener("input", (event) => {
  if (event.target?.name === "customer_name") syncInvoiceCustomerReference(event.currentTarget);
  if (!event.target.closest("#invoice-lines")) renderInvoicePreview();
});
/**
 * Payment terms drive the due date (the server does the same on save): pick a
 * term and the date follows; type a date by hand and the term becomes Custom.
 */
function applyInvoicePaymentTerms() {
  const form = $("#invoice-form");
  const terms = form?.elements.payment_terms;
  const invoiceDate = form?.elements.invoice_date;
  const dueDate = form?.elements.due_date;
  if (!terms || !invoiceDate || !dueDate || terms.value === "custom") return;
  const base = String(invoiceDate.value || "").slice(0, 10);
  if (!/^\d{4}-\d{2}-\d{2}$/.test(base)) return;
  const date = new Date(`${base}T00:00:00`);
  if (Number.isNaN(date.getTime())) return;
  date.setDate(date.getDate() + (terms.value === "cash" ? 0 : Number(terms.value) || 0));
  dueDate.value = `${date.getFullYear()}-${String(date.getMonth() + 1).padStart(2, "0")}-${String(date.getDate()).padStart(2, "0")}`;
}

const invoiceTermsField = $("#invoice-form")?.elements.payment_terms;
if (invoiceTermsField) {
  invoiceTermsField.addEventListener("change", () => {
    applyInvoicePaymentTerms();
    renderInvoicePreview();
  });
  $("#invoice-form").elements.invoice_date?.addEventListener("change", () => {
    applyInvoicePaymentTerms();
    renderInvoicePreview();
  });
  $("#invoice-form").elements.due_date?.addEventListener("input", () => {
    if (invoiceTermsField.value !== "custom") invoiceTermsField.value = "custom";
  });
}

const invoicePreviewToggle = $("#toggle-invoice-preview");
if (invoicePreviewToggle) {
  invoicePreviewToggle.addEventListener("click", () => {
    invoicePreviewCollapsed = !invoicePreviewCollapsed;
    $("#invoice-preview-frame").hidden = invoicePreviewCollapsed;
    invoicePreviewToggle.setAttribute(
      "aria-expanded",
      invoicePreviewCollapsed ? "false" : "true",
    );
    invoicePreviewToggle.textContent = invoicePreviewCollapsed
      ? localeText("Show preview", "Vis forhåndsvisning")
      : localeText("Hide preview", "Skjul forhåndsvisning");
    renderInvoicePreview();
  });
}
$("#invoice-lines").addEventListener("input", recalculateInvoiceTotals);
$("#invoice-lines").addEventListener("change", recalculateInvoiceTotals);
$("#invoice-lines").addEventListener("click", (event) => {
  const button = event.target.closest(".remove-line");
  if (!button) return;
  const rows = document.querySelectorAll(".invoice-line");
  if (rows.length <= 1) {
    $("#invoice-error").textContent =
      "The invoice must have at least one line.";
    $("#invoice-error").hidden = false;
    return;
  }
  button.closest(".invoice-line").remove();
  $("#invoice-error").hidden = true;
  recalculateInvoiceTotals();
});
$("#invoice-next-status").addEventListener("click", advanceInvoiceLifecycle);
$("#invoice-reopen")?.addEventListener("click", reopenActiveInvoice);
$("#create-credit-note").addEventListener("click", createCreditNoteFromActiveInvoice);
$("#duplicate-invoice").addEventListener("click", duplicateActiveInvoice);
$("#delete-invoice").addEventListener("click", () => {
  if (isPurgeableTestInvoice()) {
    void purgeTestInvoice([loadInvoices, loadLeads, loadCustomers]);
    return;
  }
  void deleteRecord({
    entity: "invoices",
    id: activeInvoice?.public_id,
    label: localeText("the invoice", "fakturaen"),
    dialog: "#invoice-dialog",
    error: "#invoice-error",
    reload: [loadInvoices, loadLeads, loadCustomers],
  });
});
$("#invoice-preview").addEventListener("click", previewActiveInvoice);
$("#invoice-download").addEventListener("click", downloadActiveInvoice);
$("#invoice-form").addEventListener("submit", async (event) => {
  event.preventDefault();
  await saveInvoice(
    event.currentTarget,
    event.submitter?.dataset.close === "1",
  );
});

$("#settings-form").addEventListener("input", (event) => {
  // The terms text never reaches the invoice preview, and repainting it on
  // every keystroke of a 20,000-character field is pure waste.
  if (event.target?.name === "terms_text") return;
  renderSettingsPreview();
});
$("#settings-form").addEventListener("submit", async (event) => {
  event.preventDefault();
  await saveSettings(event.currentTarget);
});

const personalLocaleButton = $("#save-personal-locale");
if (personalLocaleButton) {
  personalLocaleButton.addEventListener("click", async () => {
    const select = $("#personal-locale");
    const status = $("#personal-locale-status");
    if (!select) return;
    const choice = select.value;
    const currentChoice = config?.uiLocaleChoice || "auto";
    if (choice === currentChoice) {
      if (status) status.textContent = tr("No changes to save.");
      return;
    }
    personalLocaleButton.disabled = true;
    if (status) status.textContent = tr("Saving…");
    try {
      await request("/me/locale", {
        method: "POST",
        body: JSON.stringify({ locale: choice }),
        feedback: false,
      });
      if (status) status.textContent = tr("Saved. Reloading…");
      // The interface is translated from the served markup, so reload to apply
      // the new language cleanly across every view.
      window.location.reload();
    } catch (exception) {
      personalLocaleButton.disabled = false;
      if (status) status.textContent = exception.message || tr("The language could not be saved.");
    }
  });
}
$("#reset-kpi-order").addEventListener("click", async () => {
  const status = $("#kpi-reset-status");
  status.textContent = "Resetting…";
  try {
    const data = await request("/dashboard/kpi-order", {
      method: "DELETE",
      body: "{}",
    });
    dashboardData.kpi_order = data.order || [];
    renderHomeDashboard();
    status.textContent = "The default order has been restored";
  } catch (exception) {
    status.textContent = exception.message;
  }
});
$("#archive-lead").addEventListener("click", () => toggleLeadArchived());
const deleteLeadButton = $("#delete-lead");
if (deleteLeadButton) {
  deleteLeadButton.addEventListener("click", () => deleteActiveLead());
}
$("#delete-customer").addEventListener("click", () =>
  deleteRecord({
    entity: "customers",
    id: activeCustomer?.customer?.public_id,
    label: localeText("the customer", "kunden"),
    dialog: "#customer-dialog",
    error: "#customer-detail-error",
    reload: [loadCustomers, loadLeads],
  }),
);
$("#undo-customer-conversion")?.addEventListener("click", async (event) => {
  const button = event.currentTarget;
  const customerId = String(activeCustomer?.customer?.public_id || "");
  const error = $("#customer-detail-error");
  if (!customerId) return;
  if (!window.confirm(localeText(
    "Undo the customer conversion? The customer will disappear from Customers and the enquiry will return to the enquiry overview.",
    "Fortryd kundeoprettelsen? Kunden forsvinder fra Kunder, og henvendelsen kommer tilbage på henvendelsesoversigten.",
  ))) return;
  error.hidden = true;
  button.disabled = true;
  try {
    await request(`/customers/${customerId}/undo-conversion`, {
      method: "POST",
      body: "{}",
      successMessage: localeText("Customer conversion reverted.", "Kundeoprettelsen er fortrudt."),
    });
    activeCustomer = null;
    if ($("#customer-dialog")?.open) $("#customer-dialog").close();
    await Promise.all([loadCustomers(), loadLeads(), loadNotifications()]);
    setView("leads");
  } catch (exception) {
    error.textContent = exception.message;
    error.hidden = false;
  } finally {
    button.disabled = false;
  }
});
$("#new-quote").addEventListener("click", () => openQuote());
$("#quote-search").addEventListener("input", renderQuotes);
$("#quote-status-filter").addEventListener("change", renderQuotes);
$("#close-quote").addEventListener("click", () => $("#quote-dialog").close());
$("#quote-form").addEventListener("submit", async (event) => {
  event.preventDefault();
  await saveQuote(event.submitter?.dataset.close === "1");
});
$("#delete-quote").addEventListener("click", () =>
  deleteRecord({
    entity: "quotes",
    id: activeQuote?.public_id,
    label: "tilbuddet",
    dialog: "#quote-dialog",
    error: "#quote-error",
    reload: [loadQuotes, loadJobs, loadInvoices],
  }),
);
$("#add-quote-line").addEventListener("click", () => {
  $("#quote-lines").insertAdjacentHTML("beforeend", quoteLineTemplate());
  recalcQuote();
});
$("#quote-lines").addEventListener("input", recalcQuote);
$("#quote-lines").addEventListener("click", (event) => {
  const b = event.target.closest(".remove-quote-line");
  if (b && $("#quote-lines").children.length > 1) {
    b.closest(".quote-line").remove();
    recalcQuote();
  }
});

// --- Price picker (quote dialog "Add from price list") ---
$("#add-quote-line-from-catalog").addEventListener("click", () => {
  openPricePicker().catch((e) => {
    $("#quote-error").textContent = e.message;
    $("#quote-error").hidden = false;
  });
});
$("#close-price-picker").addEventListener("click", () => $("#price-picker-dialog").close());
$("#price-picker-search").addEventListener("input", (event) => renderPricePicker(event.target.value));
$("#price-picker-results").addEventListener("click", (event) => {
  const button = event.target.closest("[data-price-item]");
  if (!button) return;
  const item = priceCatalog.find((row) => row.public_id === button.dataset.priceItem);
  if (!item) return;
  addQuoteLineFromCatalogItem(item);
  $("#price-picker-dialog").close();
});

// --- Quote dialog: letter template dialog (Historik/Tilbud, phases, includes) ---
$("#open-quote-template").addEventListener("click", () => $("#quote-template-dialog").showModal());
$("#close-quote-template").addEventListener("click", () => $("#quote-template-dialog").close());
$("#add-quote-phase").addEventListener("click", () => {
  $("#quote-phases").insertAdjacentHTML("beforeend", phaseRowTemplate());
});
$("#add-quote-include").addEventListener("click", () => {
  $("#quote-includes").insertAdjacentHTML("beforeend", includeRowTemplate());
});
$("#quote-phases").addEventListener("click", (event) => {
  const button = event.target.closest("[data-remove-row]");
  if (button) button.closest("[data-phase-row]").remove();
});
$("#quote-includes").addEventListener("click", (event) => {
  const button = event.target.closest("[data-remove-row]");
  if (button) button.closest("[data-include-row]").remove();
});

// --- Settings: Price list admin card ---
$("#add-price-catalog-item").addEventListener("click", async () => {
  const status = $("#price-catalog-status");
  try {
    const data = await request("/price-catalog", {
      method: "POST",
      body: JSON.stringify({ name: localeText("New price", "Ny pris"), category: "", unit: "stk.", unit_price_minor: 0 }),
      feedback: false,
    });
    priceCatalog.push(data.item);
    renderPriceCatalogAdmin(priceCatalog);
  } catch (e) {
    if (status) status.textContent = e.message;
  }
});
$("#price-catalog-rows").addEventListener("change", async (event) => {
  const field = event.target.closest("[data-field]");
  const row = event.target.closest("[data-price-row]");
  if (!field || !row) return;
  const id = row.dataset.priceRow;
  const key = field.dataset.field;
  const status = $("#price-catalog-status");
  const payload = key === "unit_price" ? { unit_price_minor: parseMoneyToMinor(field.value) || 0 } : { [key]: field.value };
  try {
    await request(`/price-catalog/${id}`, { method: "PATCH", body: JSON.stringify(payload), feedback: false });
    const cached = priceCatalog.find((item) => item.public_id === id);
    if (cached) Object.assign(cached, payload);
    if (status) status.textContent = localeText("Saved.", "Gemt.");
  } catch (e) {
    if (status) status.textContent = e.message;
  }
});
$("#price-catalog-rows").addEventListener("click", async (event) => {
  const button = event.target.closest("[data-remove]");
  if (!button) return;
  if (!window.confirm(localeText("Delete this price?", "Slet denne pris?"))) return;
  const id = button.dataset.remove;
  const status = $("#price-catalog-status");
  try {
    await request(`/price-catalog/${id}`, { method: "DELETE", feedback: false });
    priceCatalog = priceCatalog.filter((item) => item.public_id !== id);
    renderPriceCatalogAdmin(priceCatalog);
  } catch (e) {
    if (status) status.textContent = e.message;
  }
});
$("#open-price-catalog").addEventListener("click", () => $("#price-catalog-dialog").showModal());
$("#close-price-catalog").addEventListener("click", () => $("#price-catalog-dialog").close());
$("#import-price-catalog").addEventListener("click", () => {
  const picker = document.createElement("input");
  picker.type = "file";
  picker.accept = ".csv,.txt,.json,.xml,.xlsx";
  picker.hidden = true;
  picker.setAttribute("aria-hidden", "true");
  document.body.appendChild(picker);
  picker.addEventListener("change", async () => {
    const file = picker.files?.[0];
    picker.remove();
    if (!file) return;
    if (
      !window.confirm(
        localeText(
          "Importing will replace the entire price list with the contents of this file. Continue?",
          "Import erstatter hele den nuværende prisliste med indholdet af denne fil. Fortsæt?",
        ),
      )
    )
      return;
    const status = $("#price-catalog-status");
    if (status) {
      status.className = "muted small";
      status.textContent = localeText("Importing…", "Importerer…");
    }
    try {
      const data = new FormData();
      data.append("file", file);
      const result = await request("/price-catalog/import", {
        method: "POST",
        body: data,
        feedback: false,
      });
      priceCatalog = result.items || [];
      renderPriceCatalogAdmin(priceCatalog);
      const count = result.imported ?? priceCatalog.length;
      if (status) {
        status.className = "muted small";
        status.textContent = localeText(`Imported ${count} prices.`, `Importerede ${count} priser.`);
      }
      showToast(
        localeText("The price list has been imported.", "Prislisten er importeret."),
        "success",
      );
    } catch (e) {
      if (status) {
        status.className = "error small";
        status.textContent = e.message;
      }
      showToast(e.message, "error");
    }
  });
  picker.click();
});
$("#clear-price-catalog").addEventListener("click", async () => {
  if (
    !window.confirm(
      localeText(
        "Delete the entire price list? This cannot be undone.",
        "Slet hele prislisten? Dette kan ikke fortrydes.",
      ),
    )
  )
    return;
  const status = $("#price-catalog-status");
  try {
    await request("/price-catalog/clear", { method: "POST", feedback: false });
    priceCatalog = [];
    renderPriceCatalogAdmin(priceCatalog);
    if (status) {
      status.className = "muted small";
      status.textContent = localeText("The price list has been cleared.", "Prislisten er tømt.");
    }
  } catch (e) {
    if (status) {
      status.className = "error small";
      status.textContent = e.message;
    }
  }
});

// --- Settings: Quote letter template card ---
$("#open-quote-template-defaults").addEventListener("click", () =>
  $("#quote-template-defaults-dialog").showModal(),
);
$("#close-quote-template-defaults").addEventListener("click", () =>
  $("#quote-template-defaults-dialog").close(),
);
$("#add-template-phase").addEventListener("click", () => {
  $("#template-phases").insertAdjacentHTML("beforeend", phaseRowTemplate());
});
$("#add-template-include").addEventListener("click", () => {
  $("#template-includes").insertAdjacentHTML("beforeend", includeRowTemplate());
});
$("#template-phases").addEventListener("click", (event) => {
  const button = event.target.closest("[data-remove-row]");
  if (button) button.closest("[data-phase-row]").remove();
});
$("#template-includes").addEventListener("click", (event) => {
  const button = event.target.closest("[data-remove-row]");
  if (button) button.closest("[data-include-row]").remove();
});
$("#save-quote-template").addEventListener("click", async () => {
  const status = $("#quote-template-status");
  if (status) status.textContent = localeText("Saving…", "Gemmer…");
  try {
    const payload = {
      history_intro: $("#template-history-intro").value,
      offer_intro: $("#template-offer-intro").value,
      default_phases: readPhaseRepeater("#template-phases"),
      default_includes: readIncludeRepeater("#template-includes"),
    };
    quoteTemplateDefaults = (await request("/quote-template", { method: "PATCH", body: JSON.stringify(payload), feedback: false })).template;
    if (status) status.textContent = localeText("Saved.", "Gemt.");
  } catch (e) {
    if (status) status.textContent = e.message;
  }
});
$("#quote-preview").addEventListener("click", async () => {
  // A brand-new quote has no public_id yet, so there is nothing to render a
  // PDF for - save it first (same "save the draft, then preview" pattern
  // already used for invoices) and only continue if that save succeeded.
  if (!activeQuote) {
    const form = $("#quote-form");
    if (!form.reportValidity()) return;
    await saveQuote(false);
    if (!activeQuote) return;
  }
  $("#quote-preview-frame").src = `${DOCUMENT_BASE.replace("/invoices", "/quotes")}/${activeQuote.public_id}/preview`;
  $("#quote-preview-dialog").showModal();
});
$("#close-quote-preview").addEventListener("click", () => $("#quote-preview-dialog").close());
$("#quote-preview-dialog").addEventListener("close", () => {
  $("#quote-preview-frame").src = "about:blank";
});
async function performSendQuote() {
  try {
    activeQuote = await request(
      `/quotes/${activeQuote.public_id}/transition`,
      { method: "POST", body: JSON.stringify({ status: "sent" }) },
    );
    await Promise.all([loadQuotes(), loadLeads(), loadCustomers()]);
    fillQuote(await request(`/quotes/${activeQuote.public_id}`));
  } catch (e) {
    $("#quote-error").textContent = e.message;
    $("#quote-error").hidden = false;
  }
}
$("#confirm-send-quote").addEventListener("click", async () => {
  $("#confirm-send-quote-dialog").close();
  await performSendQuote();
});
$("#cancel-send-quote").addEventListener("click", () => $("#confirm-send-quote-dialog").close());
$("#close-confirm-send-quote").addEventListener("click", () => $("#confirm-send-quote-dialog").close());
$("#quote-lifecycle-actions").addEventListener("click", async (event) => {
  const action = event.target.dataset.quoteAction;
  if (!action || !activeQuote) return;
  try {
    if (action === "send") {
      $("#confirm-send-quote-dialog").showModal();
      return;
    }
    if (["duplicate", "revision"].includes(action)) {
      activeQuote = await request(
        `/quotes/${activeQuote.public_id}/${action}`,
        { method: "POST", body: "{}" },
      );
      await loadQuotes();
      fillQuote(activeQuote);
      return;
    }
    if (action === "cancelled") {
      /*
       * Der spoerges, fordi den ikke kan fortrydes: et annulleret tilbud
       * kan ikke saettes tilbage til sendt. Fortrudt annullering loeses med
       * "Kopiér til kladde", som laver et nyt tilbud med det hele i.
       */
      const navn = activeQuote.quote_number || activeQuote.title || "";
      const spoergsmaal = localeText(
        `Cancel quote ${navn}? It stays as history, but counts nowhere - not as won, lost or expired. This cannot be undone.`,
        `Annullér tilbud ${navn}? Det bliver stående som historik, men tæller ingen steder - hverken som vundet, tabt eller udløbet. Det kan ikke fortrydes.`,
      );
      if (!window.confirm(spoergsmaal)) return;
    }
    activeQuote = await request(`/quotes/${activeQuote.public_id}/transition`, {
      method: "POST",
      body: JSON.stringify({ status: action }),
    });
    await Promise.all([loadQuotes(), loadLeads(), loadCustomers()]);
    fillQuote(await request(`/quotes/${activeQuote.public_id}`));
  } catch (e) {
    $("#quote-error").textContent = e.message;
    $("#quote-error").hidden = false;
  }
});
$("#quote-jobs-section")?.addEventListener("click", async (event) => {
  const create = event.target.closest("#quote-create-job");
  const jobButton = event.target.closest("[data-quote-job-id]");
  if (!activeQuote || (!create && !jobButton)) return;
  const quote = activeQuote;
  $("#quote-dialog").close();
  if (jobButton) {
    await openJob({ public_id: jobButton.dataset.quoteJobId });
    return;
  }
  await openJob({
    title: quote.title || "",
    customer_id: quote.customer_id || "",
    lead_id: quote.lead_id || "",
    quote_id: quote.public_id,
    status: "planned",
    priority: "normal",
    work_address: quote.work_address || "",
    description: quote.introduction || "",
  });
});

async function uploadTemporaryQuoteDocument(file, localId) {
  const status = $("#quote-document-status");
  try {
    status.textContent = "Uploading document…";
    status.className = "muted small";
    status.hidden = false;
    const data = new FormData();
    data.append("file", file);
    const body = await request("/quotes/documents/temporary", {
      method: "POST",
      body: data,
      feedback: false,
    });
    if (!body?.token)
      throw new Error(
        tr("The upload completed, but the document response was invalid."),
      );
    const item = pendingQuoteDocuments.find(
      (document) => document.local_id === localId,
    );
    if (item) Object.assign(item, body, { status: "ready" });
    status.textContent =
      "Document uploaded and ready to attach when the quote is saved.";
    showToast("The document has been uploaded.", "success");
  } catch (error) {
    const item = pendingQuoteDocuments.find(
      (document) => document.local_id === localId,
    );
    if (item) Object.assign(item, { status: "error", error: error.message });
    status.textContent = error.message;
    status.className = "error small";
    status.hidden = false;
    showToast(error.message, "error");
  }
  renderQuoteDocuments(
    activeQuote?.documents || [],
    activeQuote?.status !== "draft",
  );
}
$("#quote-document-select").addEventListener("click", () => {
  const picker = document.createElement("input");
  picker.type = "file";
  picker.multiple = true;
  picker.hidden = true;
  picker.setAttribute("aria-hidden", "true");
  document.body.appendChild(picker);
  let handled = false;
  const handleSelection = () => {
    if (handled) return;
    const files = Array.from(picker.files || []);
    if (!files.length) {
      picker.remove();
      return;
    }
    handled = true;
    const status = $("#quote-document-status");
    status.textContent = "Documents selected. Upload starting…";
    status.className = "muted small";
    status.hidden = false;
    for (const file of files) {
      const localId = `${Date.now()}-${Math.random().toString(16).slice(2)}`;
      const item = {
        local_id: localId,
        filename: file.name,
        size_bytes: file.size,
        status: "uploading",
      };
      pendingQuoteDocuments.push(item);
      item.promise = uploadTemporaryQuoteDocument(file, localId);
    }
    renderQuoteDocuments(
      activeQuote?.documents || [],
      activeQuote?.status !== "draft",
    );
    picker.remove();
  };
  picker.addEventListener("input", handleSelection);
  picker.addEventListener("change", handleSelection);
  picker.click();
});
$("#quote-documents").addEventListener("change", async (event) => {
  if (!event.target.dataset.docInclude) return;
  await request(
    `/quotes/${activeQuote.public_id}/documents/${event.target.dataset.docInclude}`,
    {
      method: "PATCH",
      body: JSON.stringify({ include_on_send: event.target.checked }),
    },
  );
});
$("#quote-documents").addEventListener("click", async (event) => {
  const id = event.target.dataset.docDelete;
  if (!id) return;
  await request(`/quotes/${activeQuote.public_id}/documents/${id}`, {
    method: "DELETE",
    body: "{}",
  });
  activeQuote = await request(`/quotes/${activeQuote.public_id}`);
  renderQuoteDocuments(activeQuote.documents, false);
});
$("#quote-documents").addEventListener("click", async (event) => {
  const localId = event.target.dataset.tempDocDelete;
  if (!localId) return;
  const item = pendingQuoteDocuments.find(
    (document) => document.local_id === localId,
  );
  if (item?.token)
    await request(`/quotes/documents/temporary/${item.token}`, {
      method: "DELETE",
      body: "{}",
    });
  pendingQuoteDocuments = pendingQuoteDocuments.filter(
    (document) => document.local_id !== localId,
  );
  renderQuoteDocuments(
    activeQuote?.documents || [],
    activeQuote?.status !== "draft",
  );
});
$("#new-job").addEventListener("click", () => openJob(null));
$("#job-search").addEventListener("input", renderJobs);
$("#job-status-filter").addEventListener("change", renderJobs);
$("#job-user-filter").addEventListener("change", renderJobs);
$("#invoice-status-filter")?.addEventListener("change", renderInvoices);
$("#job-rows").addEventListener("click", (e) => {
  const row = e.target.closest("[data-job]");
  if (row) openJob(jobs.find((j) => j.public_id === row.dataset.job));
});
/*
 * Saves the job, and asks first when the customer already has an open one.
 *
 * Identity comes from the record in the form, never from a data-attribute:
 * closing the dialog resets those, and a form that has lost its id would
 * otherwise quietly create a second job instead of saving the one on screen.
 * That is how a twin is born - one row completed and invoiced, its double left
 * planned, and the same work counted twice in the figures.
 *
 * The server refuses an unconfirmed second open job and hands back the ones
 * that already exist, so the question can name them.
 */
async function saveJobRecord(path, method, payload) {
  let duplicate = null;
  try {
    return await request(path, {
      method,
      body: JSON.stringify(payload),
      onErrorData: (data) => {
        if (data?.code === "job_duplicate_unconfirmed") duplicate = data?.data || data;
      },
    });
  } catch (error) {
    if (!duplicate) throw error;
  }
  const list = (duplicate.open_jobs || [])
    .map((j) => "\u2022 " + [j.job_number, j.title].filter(Boolean).join("  "))
    .join("\n");
  const accepted = window.confirm(
    localeText(
      `This customer already has an open job:\n\n${list}\n\nCreate another one anyway?`,
      `Kunden har allerede en åben opgave:\n\n${list}\n\nSkal der oprettes en til alligevel?`,
    ),
  );
  if (!accepted) {
    throw new Error(localeText("No job was created.", "Der blev ikke oprettet nogen opgave."));
  }
  return request(path, {
    method,
    body: JSON.stringify({ ...payload, confirm_duplicate: true }),
  });
}

const closeJobDialog = () => {
  jobDialogSequence += 1;
  activeJob = null;
  const form = $("#job-form");
  form.dataset.mode = "create";
  form.dataset.jobId = "";
  form.dataset.jobUpdatedAt = "";
  form.elements.public_id.value = "";
  $("#job-dialog").close();
};
$("#close-job").addEventListener("click", closeJobDialog);
$("#cancel-job").addEventListener("click", closeJobDialog);
$("#job-dialog").addEventListener("cancel", (event) => {
  event.preventDefault();
  closeJobDialog();
});
$("#job-form").addEventListener("submit", async (e) => {
  e.preventDefault();
  const f = e.currentTarget,
    close = e.submitter?.dataset.close === "1",
    error = $("#job-error");
  error.hidden = true;
  if (!confirmJobLinks(f)) return;
  try {
    // The record decides create or update. data-mode is only a cross-check.
    const id = String(f.elements.public_id.value || "");
    const isEdit = id !== "";
    const wasCreatedNow = !isEdit;
    if (isEdit && f.dataset.jobId && String(f.dataset.jobId) !== id) {
      throw new Error(localeText("The job form is no longer linked to the record that was opened. Reload the job before saving.", "Opgaveformularen er ikke længere knyttet til den post, der blev åbnet. Genindlæs opgaven før du gemmer."));
    }
    activeJob = await saveJobRecord(isEdit ? `/jobs/${id}` : "/jobs", isEdit ? "PATCH" : "POST", jobPayload(f));
    await Promise.all([loadJobs(), loadNotifications()]);
    if (close) {
      closeJobDialog();
      if (wasCreatedNow) setView("jobs");
    } else {
      openJob(activeJob);
      $("#job-save-status").textContent = localeText("Saved", "Gemt");
    }
  } catch (x) {
    error.textContent = x.message;
    error.hidden = false;
  }
});
$("#job-invoice-list").addEventListener("click", async (event) => {
  const item = event.target.closest(".job-invoice-item");
  if (!item) return;
  closeJobDialog();
  await openInvoice(item.dataset.invoiceId);
});
$("#job-create-invoice").addEventListener("click", async (event) => {
  const form = $("#job-form");
  const button = event.currentTarget;
  const error = $("#job-error");
  error.hidden = true;
  if (!form.reportValidity()) return;
  if (!confirmJobLinks(form)) return;
  button.disabled = true;
  button.textContent = "Saving…";
  try {
    const currentId = String(form.elements.public_id.value || "");
    const isEdit = currentId !== "";
    if (isEdit && form.dataset.jobId && String(form.dataset.jobId) !== currentId) {
      throw new Error(localeText("The job form is no longer linked to the record that was opened. Reload the job before saving.", "Opgaveformularen er ikke længere knyttet til den post, der blev åbnet. Genindlæs opgaven før du gemmer."));
    }
    activeJob = await saveJobRecord(isEdit ? `/jobs/${currentId}` : "/jobs", isEdit ? "PATCH" : "POST", jobPayload(form));
    form.dataset.mode = "edit";
    form.dataset.jobId = String(activeJob.public_id || "");
    form.dataset.jobUpdatedAt = String(activeJob.updated_at || "");
    form.elements.public_id.value = activeJob.public_id;
    button.textContent = "Creating…";
    const invoice = await request(`/jobs/${activeJob.public_id}/invoices`, {
      method: "POST",
      body: "{}",
    });
    await Promise.all([loadInvoices(), loadJobs(), loadCustomers()]);
    closeJobDialog();
    await openInvoice(invoice.public_id, invoice, { newDraft: true });
  } catch (exception) {
    error.textContent = exception.message;
    error.hidden = false;
  } finally {
    button.disabled = false;
    button.textContent = "Create invoice";
  }
});
$("#delete-job").addEventListener("click", () =>
  deleteRecord({
    entity: "jobs",
    id: activeJob?.public_id,
    label: localeText("the job", "opgaven"),
    dialog: "#job-dialog",
    error: "#job-error",
    reload: [loadJobs, loadInvoices],
  }),
);
$("#add-job-note").addEventListener("click", async () => {
  const note = $("#job-note").value.trim();
  if (!activeJob || !note) return;
  activeJob = await request(`/jobs/${activeJob.public_id}/notes`, {
    method: "POST",
    body: JSON.stringify({ note }),
  });
  $("#job-note").value = "";
  renderJobTimeline(activeJob.timeline || []);
});

/*
 * Tilfoej tilsyn paa en opgave, der ikke er gemt endnu.
 *
 * Et tilsyn hoerer til en opgave, der findes: API-stien er
 * /jobs/{id}/visits. Paa en ny opgave var activeJob tom, og
 * openJobVisitDialog() returnerede paa stedet - uden en fejl, uden en
 * besked. Knappen saa doed ud, og det var den i praksis ogsaa.
 *
 * Faktura-knappen i den samme dialog loeste det for laenge siden ved at
 * gemme opgaven foerst. Her gaar vi den samme vej, saa de to knapper ved
 * siden af hinanden opfoerer sig ens.
 */
$("#job-add-visit").addEventListener("click", async (event) => {
  if (activeJob) {
    openJobVisitDialog(null);
    return;
  }
  const form = $("#job-form");
  const button = event.currentTarget;
  const error = $("#job-error");
  error.hidden = true;
  if (!form.reportValidity()) return;
  if (!confirmJobLinks(form)) return;
  const label = button.textContent;
  button.disabled = true;
  button.textContent = localeText("Saving…", "Gemmer…");
  try {
    activeJob = await saveJobRecord("/jobs", "POST", jobPayload(form));
    form.dataset.mode = "edit";
    form.dataset.jobId = String(activeJob.public_id || "");
    form.dataset.jobUpdatedAt = String(activeJob.updated_at || "");
    form.elements.public_id.value = activeJob.public_id;
    $("#job-dialog-title").textContent = `${activeJob.job_number} · ${activeJob.title}`;
    await loadJobs();
    openJobVisitDialog(null);
  } catch (exception) {
    error.textContent = exception.message;
    error.hidden = false;
  } finally {
    button.disabled = false;
    button.textContent = label;
  }
});
$("#job-visit-list").addEventListener("click", (event) => {
  const button = event.target.closest("[data-visit-id]");
  if (!button) return;
  openJobVisitDialog(activeJobVisits.find((visit) => visit.public_id === button.dataset.visitId) || null);
});
$("#cancel-job-visit").addEventListener("click", () => $("#job-visit-dialog").close());
$("#close-job-visit").addEventListener("click", () => $("#job-visit-dialog").close());
$("#job-visit-form").addEventListener("submit", (event) => {
  event.preventDefault();
  if (!activeJob) return;
  const f = $("#job-visit-form");
  const base = `/jobs/${activeJob.public_id}/visits`;
  submitJobVisit(activeVisitId ? "PATCH" : "POST", activeVisitId ? `${base}/${activeVisitId}` : base, {
    title: f.elements.title.value,
    status: f.elements.status.value,
    duration_minutes: f.elements.duration_minutes.value,
    scheduled_at: f.elements.scheduled_at.value,
    performed_at: f.elements.performed_at.value,
    performed_by: f.elements.performed_by.value,
    findings: f.elements.findings.value,
  });
});
$("#delete-job-visit").addEventListener("click", () => {
  if (!activeJob || !activeVisitId) return;
  if (!window.confirm(localeText("Delete this visit?", "Skal tilsynet slettes?"))) return;
  submitJobVisit("DELETE", `/jobs/${activeJob.public_id}/visits/${activeVisitId}`);
});

["#completed-search", "#completed-from", "#completed-to"].forEach((selector) =>
  $(selector).addEventListener("input", renderCompleted),
);
["#completed-type", "#completed-status"].forEach((selector) =>
  $(selector)?.addEventListener("change", renderCompleted),
);
$("#completed-rows").addEventListener("click", (event) => {
  const row = event.target.closest("[data-completed-id]");
  if (row)
    openCompletedItem(row.dataset.completedType, row.dataset.completedId);
});
$("#completed-rows").addEventListener("keydown", (event) => {
  if (!["Enter", " "].includes(event.key)) return;
  const row = event.target.closest("[data-completed-id]");
  if (row) {
    event.preventDefault();
    openCompletedItem(row.dataset.completedType, row.dataset.completedId);
  }
});

$("#audit-refresh").addEventListener("click", () => loadAudit(1));
[
  "#audit-user",
  "#audit-entity",
  "#audit-action",
  "#audit-result",
  "#audit-from",
  "#audit-to",
].forEach((selector) =>
  $(selector).addEventListener("change", () => loadAudit(1)),
);
$("#audit-prev").addEventListener("click", () => loadAudit(auditPage - 1));
$("#audit-next").addEventListener("click", () => loadAudit(auditPage + 1));

$("#refresh-report").addEventListener("click", loadReports);
$("#export-report").addEventListener("click", exportReport);

$("#notification-button").addEventListener("click", () => {
  const panel = $("#notification-panel"),
    open = panel.hidden;
  panel.hidden = !open;
  $("#notification-button").setAttribute("aria-expanded", String(open));
  if (open) loadNotifications();
});
$("#notification-read-all").addEventListener("click", async () => {
  const data = await request("/notifications/read-all", {
    method: "POST",
    body: "{}",
  });
  notifications = data.items || [];
  renderNotifications(Number(data.unread || 0));
});
$("#notification-clear-all").addEventListener("click", async () => {
  const data = await request("/notifications/dismiss-all", {
    method: "POST",
    body: "{}",
    successMessage: tr("Notifications cleared."),
  });
  notifications = data.items || [];
  renderNotifications(Number(data.unread || 0));
});
$("#notification-list").addEventListener("click", async (event) => {
  const dismiss = event.target.closest(".notification-dismiss");
  if (dismiss) {
    event.stopPropagation();
    const data = await request("/notifications/dismiss", {
      method: "POST",
      body: JSON.stringify({ keys: [dismiss.dataset.key] }),
      feedback: false,
    });
    notifications = data.items || [];
    renderNotifications(Number(data.unread || 0));
    return;
  }
  const item = event.target.closest(".notification-item");
  if (!item) return;
  const data = await request("/notifications/read", {
    method: "POST",
    body: JSON.stringify({ keys: [item.dataset.key] }),
  });
  notifications = data.items || [];
  renderNotifications(Number(data.unread || 0));
  $("#notification-panel").hidden = true;
  const view = String(item.dataset.view || "");
  /*
   * calendar and receipts are Pro screens, and the notifications for them
   * are produced whether or not Pro is active. setView() returns without a
   * word when the section does not exist, which leaves a click that does
   * nothing at all and no way to tell why.
   */
  if (!document.getElementById(`${view}-view`)) {
    showToast(
      localeText("That section is not part of this edition.", "Den sektion findes ikke i denne udgave."),
      "error",
    );
    return;
  }
  setView(view);
  await openNotificationTarget(view, String(item.dataset.entity || ""));
});

const easySetupDialog = $("#easy-setup-dialog");
$("#run-easy-setup")?.addEventListener("click", async () => {
  if (!onboardingData) await loadOnboarding(false);
  await startEasySetup();
});
$("#easy-setup-skip")?.addEventListener("click", skipEasySetup);
$("#easy-setup-back")?.addEventListener("click", () => {
  onboardingStep = Math.max(1, onboardingStep - 1);
  renderEasySetup();
});
$("#easy-setup-next")?.addEventListener("click", advanceEasySetup);
easySetupDialog?.addEventListener("cancel", (event) => {
  event.preventDefault();
  void skipEasySetup();
});

bootstrap();

const notificationPollTimer = window.setInterval(() => {
  if (currentUser) void loadNotifications();
}, 90000);

document.addEventListener("visibilitychange", () => {
  if (!document.hidden && currentUser) void loadNotifications(true);
});

window.addEventListener("beforeunload", () => {
  window.clearInterval(notificationPollTimer);
});

// A long description is unreadable in a six-row box. The button beside the
// label opens the same value in a full-height window; saving writes it back and
// fires an input event, so anything listening (previews, unsaved-state) reacts
// exactly as if it had been typed in place.
let expandedTextTarget = null;

function openTextExpander(button) {
  const form = button.closest("form");
  const field = form?.elements?.namedItem?.(button.dataset.expandFor || "");
  if (!field) return;
  const dialog = $("#text-expand-dialog");
  const editor = $("#text-expand-value");
  const title = $("#text-expand-title");
  if (!dialog || !editor) return;
  expandedTextTarget = field;
  editor.value = String(field.value ?? "");
  editor.readOnly = Boolean(field.readOnly || field.disabled);
  $("#save-text-expand").hidden = editor.readOnly;
  const head = button.closest(".field-head");
  if (title) title.textContent = (head?.firstChild?.textContent || "").trim() || localeText("Description", "Beskrivelse");
  dialog.showModal();
  editor.focus();
}

function closeTextExpander(save) {
  const dialog = $("#text-expand-dialog");
  const editor = $("#text-expand-value");
  if (save && expandedTextTarget && editor && !editor.readOnly) {
    expandedTextTarget.value = editor.value;
    expandedTextTarget.dispatchEvent(new Event("input", { bubbles: true }));
    expandedTextTarget.dispatchEvent(new Event("change", { bubbles: true }));
  }
  expandedTextTarget = null;
  if (editor) editor.value = "";
  dialog?.close();
}

document.addEventListener("click", (event) => {
  const button = event.target.closest?.(".expand-text");
  if (!button) return;
  event.preventDefault();
  openTextExpander(button);
});

$("#save-text-expand")?.addEventListener("click", () => closeTextExpander(true));
$("#cancel-text-expand")?.addEventListener("click", () => closeTextExpander(false));
$("#close-text-expand")?.addEventListener("click", () => closeTextExpander(false));
// Escape closes a <dialog> on its own; drop the reference so a later save
// cannot write into a field the user has moved on from.
$("#text-expand-dialog")?.addEventListener("close", () => {
  expandedTextTarget = null;
});

// "Create quote" in the enquiry header: opens a new quote with this customer
// and this enquiry already selected, so the link is never left to chance.
$("#detail-new-quote")?.addEventListener("click", async () => {
  const lead = activeLead;
  const customerId = lead?.contact?.public_id || "";
  // The header stays visible while the next enquiry loads, so refuse to act on
  // a stale activeLead rather than quoting the previous customer.
  if (!lead?.public_id || !customerId || $("#detail-content")?.hidden) return;
  $("#detail-dialog").close();
  await openQuote(null, customerId, lead.public_id);
});

// Documents the user uploads themselves — most often a quote they wrote in
// Word. Stored outside the web root and served only through an authenticated
// route, so the list links to that route rather than to a public file URL.
const DOCUMENT_DOWNLOAD_BASE = DOCUMENT_BASE.replace(/\/invoices$/, "/documents");
const documentsByScope = { lead: [], customer: [] };
const documentRequestIds = { lead: 0, customer: 0 };

function documentScopeId(scope) {
  return scope === "lead"
    ? String(activeLead?.public_id || "")
    : String(activeCustomer?.customer?.public_id || "");
}

function formatFileSize(bytes) {
  const size = Number(bytes || 0);
  if (size < 1024) return `${size} B`;
  if (size < 1024 * 1024) return `${Math.round(size / 1024)} KB`;
  return `${(size / (1024 * 1024)).toFixed(1)} MB`;
}

function renderDocuments(scope) {
  const list = document.querySelector(`[data-document-list="${scope}"]`);
  const section = document.querySelector(`[data-documents="${scope}"]`);
  if (!list || !section) return;
  const items = documentsByScope[scope] || [];
  const empty = section.querySelector(".document-empty");
  if (empty) empty.hidden = items.length > 0;
  list.innerHTML = items
    .map(
      (item) =>
        `<div class="document-item"><a class="document-name" href="${escapeHtml(DOCUMENT_DOWNLOAD_BASE)}/${escapeHtml(item.public_id)}" target="_blank" rel="noopener">${escapeHtml(item.filename)}</a>` +
        `<span class="muted small">${escapeHtml(formatFileSize(item.size_bytes))} · ${escapeHtml(formatDateTime(item.created_at))}</span>` +
        `<button type="button" class="icon document-remove" data-document-id="${escapeHtml(item.public_id)}" data-document-scope="${escapeHtml(scope)}" aria-label="${escapeHtml(localeText("Delete document", "Slet dokument"))}">×</button></div>`,
    )
    .join("");
}

async function loadDocuments(scope) {
  const id = documentScopeId(scope);
  if (!id) {
    documentsByScope[scope] = [];
    renderDocuments(scope);
    return;
  }
  // Opening a second record before the first list arrives must not leave the
  // wrong documents on screen — and deletable.
  const request_id = (documentRequestIds[scope] = (documentRequestIds[scope] || 0) + 1);
  const key = scope === "lead" ? "lead_id" : "customer_id";
  let items = [];
  try {
    const data = await request(`/documents?${key}=${encodeURIComponent(id)}`, { feedback: false });
    items = Array.isArray(data.items) ? data.items : [];
  } catch (error) {
    items = [];
  }
  if (request_id !== documentRequestIds[scope] || documentScopeId(scope) !== id) return;
  documentsByScope[scope] = items;
  renderDocuments(scope);
}

async function uploadDocument(scope, file) {
  const id = documentScopeId(scope);
  if (!id || !file) return;
  const body = new FormData();
  body.append("file", file);
  body.append(scope === "lead" ? "lead_id" : "customer_id", id);
  body.append("kind", "quote");
  await request("/documents", {
    method: "POST",
    body,
    successMessage: localeText("The document was uploaded.", "Dokumentet blev uploadet."),
  });
  await loadDocuments(scope);
}

document.addEventListener("click", (event) => {
  const uploadButton = event.target.closest?.(".document-upload-button");
  if (uploadButton) {
    event.preventDefault();
    uploadButton.closest(".document-upload")?.querySelector(".document-file")?.click();
    return;
  }
  const removeButton = event.target.closest?.(".document-remove");
  if (!removeButton) return;
  event.preventDefault();
  const scope = removeButton.dataset.documentScope;
  if (!window.confirm(localeText("Delete this document?", "Slet dette dokument?"))) return;
  void (async () => {
    try {
      await request(`/documents/${removeButton.dataset.documentId}`, { method: "DELETE" });
      await loadDocuments(scope);
    } catch (error) {
      /* request() already surfaced the failure. */
    }
  })();
});

document.addEventListener("change", (event) => {
  const input = event.target.closest?.(".document-file");
  if (!input) return;
  const file = input.files?.[0];
  // Clear first: picking the same file twice must still fire a change event.
  input.value = "";
  if (!file) return;
  void uploadDocument(input.dataset.documentsScope, file).catch(() => {
    /* request() already showed the failure. */
  });
});

document.addEventListener("click", (event) => {
  const section = event.target.closest?.("[data-settings-target]");
  if (section) { event.preventDefault(); activateSettingsPanel(section.dataset.settingsTarget || "general"); return; }
  if (event.target.closest?.("#download-invoice-archive")) { event.preventDefault(); downloadInvoiceArchive($("#invoice-archive-year")?.value); return; }
  if (event.target.closest?.("#settings-download-archive")) { event.preventDefault(); downloadInvoiceArchive($("#archive-year")?.value); return; }
});

neutraliseAddressFormSubmission();

/*
 * Telefonfeltet tager kun cifre.
 *
 * Nummeret blev skrevet ind, som det blev laest op: "11 22 33 44", "+45 60
 * 21 31 65", "1122-3344". Tre af de 43 kunder staar saadan i dag, og de kan
 * ikke findes paa deres bare cifre af noget, der sammenligner tekst - heller
 * ikke af et andet system, der faar nummeret med ud.
 *
 * Det er renset her i feltet og ikke foerst ved gem, saa man kan se, hvad der
 * bliver gemt, mens man skriver. Markoeren bliver, hvor den var: ellers
 * hopper den til enden, hver gang man retter et ciffer midt i nummeret.
 */
function haandhaevTelefonCifre() {
  document.querySelectorAll('input[name="phone"]').forEach((felt) => {
    if (felt.dataset.kunCifre === "1") return;
    felt.dataset.kunCifre = "1";
    felt.setAttribute("inputmode", "tel");
    /* Et foranstillet + er ikke tegnsaetning: serveren laeser det for at se,
       om nummeret er udenlandsk, foer det sendes til SMS-porten. */
    const saml = (tekst) =>
      (tekst.startsWith("+") ? "+" : "") + tekst.replace(/[^0-9]/g, "");
    felt.addEventListener("input", () => {
      const rent = saml(felt.value);
      if (rent === felt.value) return;
      const foer = felt.selectionStart === null ? felt.value.length : felt.selectionStart;
      const bagud = foer - saml(felt.value.slice(0, foer)).length;
      felt.value = rent;
      const pos = Math.max(0, foer - bagud);
      try {
        felt.setSelectionRange(pos, pos);
      } catch (fejl) {
        /* Ikke alle felttyper kan flytte markoeren. Teksten er renset, og det
           er det vigtige. */
      }
    });
  });
}
haandhaevTelefonCifre();
initTermsDocument();
clearAddressFieldsOnClose();
initThemeToggle();

/* ------------------------------------------------------------------ *
 * Roles and access
 *
 * The server decides what a consultant may reach; this only stops the
 * interface from offering journeys that end in a 403. Anything hidden here is
 * also refused there, and nothing here is load-bearing for security.
 * ------------------------------------------------------------------ */

const ACCESS_CONSULTANT_VIEWS = [
  /*
   * Hovedsiden og rapporten kom til 27-11-2026. Begge ruter afviste
   * tidligere en tildelt bruger helt; nu svarer de med hendes egne tal, og
   * saa skal menupunktet vaere der. En aaben rute uden en vej hen til sig er
   * ikke en funktion.
   */
  "home",
  "reports",
  "leads",
  "quotes",
  "customers",
  "jobs",
  "completed",
  "calendar",
  "settings",
];

function ltcRoleOf(user) {
  return String((user && (user.ltc_role || user.role)) || "");
}

function applyAccessRole(user) {
  const role = ltcRoleOf(user);
  const isConsultant = role === "consultant";
  const isAdmin = Boolean(user && (user.is_ltc_admin || role === "admin"));

  document.querySelectorAll(".nav-item[data-view]").forEach((button) => {
    if (isConsultant && !ACCESS_CONSULTANT_VIEWS.includes(button.dataset.view || "")) {
      button.hidden = true;
    }
  });

  document.querySelectorAll("[data-settings-target]").forEach((tab) => {
    const target = tab.dataset.settingsTarget || "";
    if (isConsultant) tab.hidden = target !== "profile";
    else if (target === "access") tab.hidden = !isAdmin;
  });

  document.querySelectorAll('[data-settings-panel="access"]').forEach((panel) => {
    panel.hidden = !isAdmin || isConsultant;
  });

  const roleCaption = document.getElementById("current-user-role");
  if (roleCaption && isConsultant) {
    roleCaption.textContent = localeText("Consultant", "Konsulent");
  }

  if (isConsultant) {
    const active = document.querySelector(".nav-item.is-active[data-view]");
    if (!active || active.hidden) {
      const landing =
        document.querySelector('.nav-item[data-view="jobs"]:not([hidden])') ||
        document.querySelector(".nav-item[data-view]:not([hidden])");
      if (landing) landing.click();
    }
  }

  if (isAdmin) initAccessPanel();
}

let accessPanelLoaded = false;

function accessLabelFor(item) {
  if (!item || typeof item !== "object") return "";
  const candidates = [
    item.display_name,
    item.name,
    item.company_name,
    item.contact_name,
    item.customer_name,
    item.title,
    item.subject,
    item.job_number,
    item.reference,
  ];
  const found = candidates.find((value) => typeof value === "string" && value.trim() !== "");
  return found ? String(found).trim() : "";
}

function accessRoleChoices() {
  return [
    ["user", localeText("User", "Bruger")],
    ["consultant", localeText("Consultant", "Konsulent")],
    ["admin", localeText("Admin", "Administrator")],
  ];
}

function accessFillRoles(select, selected) {
  select.innerHTML = "";
  accessRoleChoices().forEach(([value, label]) => {
    const option = document.createElement("option");
    option.value = value;
    option.textContent = label;
    if (selected === value) option.selected = true;
    select.appendChild(option);
  });
}

function accessFillOptions(select, items, fallbackPrefix) {
  select.innerHTML = "";
  items.forEach((item) => {
    const publicId = String(item.public_id || "");
    if (!publicId) return;
    const option = document.createElement("option");
    option.value = publicId;
    option.textContent = accessLabelFor(item) || `${fallbackPrefix} ${publicId.slice(0, 8)}`;
    select.appendChild(option);
  });
}

async function initAccessPanel() {
  const root = document.getElementById("access-users");
  if (!root || accessPanelLoaded) return;
  accessPanelLoaded = true;

  const status = document.getElementById("access-status");
  const say = (text) => {
    if (status) status.textContent = text;
  };

  let users = [];
  let customers = [];
  let jobs = [];

  /*
   * Inviting from here is the same act as creating a user on the WordPress
   * users screen, and the server runs both through one service. No password is
   * chosen here: the new user gets WordPress' own "set your password" mail, so
   * an administrator never handles somebody else's password.
   */
  const invite = document.createElement("form");
  invite.className = "access-invite";
  invite.autocomplete = "off";

  const inviteName = document.createElement("input");
  inviteName.type = "text";
  inviteName.autocomplete = "off";
  inviteName.placeholder = localeText("Name", "Navn");
  inviteName.setAttribute("aria-label", localeText("Name", "Navn"));

  const inviteEmail = document.createElement("input");
  inviteEmail.type = "email";
  inviteEmail.required = true;
  inviteEmail.autocomplete = "off";
  inviteEmail.placeholder = localeText("Email address", "E-mailadresse");
  inviteEmail.setAttribute("aria-label", localeText("Email address", "E-mailadresse"));

  const inviteRole = document.createElement("select");
  accessFillRoles(inviteRole, "consultant");
  inviteRole.setAttribute("aria-label", localeText("Lead to Cash role", "Lead to Cash-rolle"));

  const inviteButton = document.createElement("button");
  inviteButton.type = "submit";
  inviteButton.className = "secondary compact";
  inviteButton.textContent = localeText("Invite", "Inviter");

  let inviting = false;
  invite.addEventListener("submit", async (event) => {
    event.preventDefault();
    // The button being disabled does not stop Enter in the email field.
    if (inviting) return;
    const email = inviteEmail.value.trim();
    if (!email) {
      say(localeText("Enter an email address.", "Indtast en e-mailadresse."));
      return;
    }

    inviting = true;
    inviteButton.disabled = true;
    try {
      await request("/access/users", {
        method: "POST",
        body: JSON.stringify({
          email,
          display_name: inviteName.value.trim(),
          role: inviteRole.value,
        }),
        feedback: false,
      });
      inviteName.value = "";
      inviteEmail.value = "";
      // Back to the narrowest role, so a one-off Admin invitation does not
      // become the default for the next one.
      accessFillRoles(inviteRole, "consultant");
      say(
        localeText(
          "Invitation sent. The new user receives an email to choose a password.",
          "Invitationen er sendt. Brugeren modtager en e-mail for at vælge adgangskode.",
        ),
      );
      await load();
    } catch (error) {
      // The server says why - a taken address, an invalid role, a login that
      // could not be derived. Replacing all of it with one guess is how a
      // broken route hides behind a plausible-sounding message.
      const reason = (error && (error.message || error.code)) || "";
      say(
        reason
          ? reason
          : localeText("The invitation could not be sent.", "Invitationen kunne ikke sendes."),
      );
    } finally {
      inviting = false;
      inviteButton.disabled = false;
    }
  });

  invite.append(inviteName, inviteEmail, inviteRole, inviteButton);
  // A failed first load lets this run again; never leave two forms behind.
  root.parentNode.querySelectorAll(".access-invite").forEach((old) => old.remove());
  root.parentNode.insertBefore(invite, root);

  async function load() {
    const [access, customerList, jobList] = await Promise.all([
      request("/access/users", { feedback: false }),
      request("/customers", { feedback: false }).catch(() => null),
      request("/jobs", { feedback: false }).catch(() => null),
    ]);
    users = (access && access.users) || [];
    customers = (customerList && (customerList.items || customerList.customers || customerList)) || [];
    jobs = (jobList && (jobList.items || jobList.jobs || jobList)) || [];
    if (!Array.isArray(customers)) customers = [];
    if (!Array.isArray(jobs)) jobs = [];
    render();
  }

  function render() {
    root.innerHTML = "";
    if (users.length === 0) {
      // A paragraph, not a bare text node: the card grid gives an element the
      // full row, and a stray text node would sit in the first column.
      const none = document.createElement("p");
      none.className = "muted small";
      none.textContent = localeText("No Lead to Cash users yet.", "Ingen Lead to Cash-brugere endnu.");
      root.appendChild(none);
      return;
    }

    users.forEach((user) => {
      const row = document.createElement("div");
      row.className = "access-user";

      const head = document.createElement("div");
      head.className = "access-user-head";
      const who = document.createElement("div");
      who.innerHTML = `<strong></strong><br><span class="muted small"></span>`;
      who.querySelector("strong").textContent = user.display_name || "";
      who.querySelector("span").textContent = user.email || "";
      head.appendChild(who);

      const roleSelect = document.createElement("select");
      accessFillRoles(roleSelect, user.role);
      roleSelect.addEventListener("change", async () => {
        try {
          await request(`/access/users/${user.id}`, {
            method: "PATCH",
            body: JSON.stringify({ role: roleSelect.value }),
            feedback: false,
          });
          say(localeText("Role saved.", "Rolle gemt."));
          await load();
        } catch (error) {
          roleSelect.value = user.role;
          say(
            localeText(
              "The role could not be changed. An installation must keep one administrator.",
              "Rollen kunne ikke ændres. En installation skal have mindst én administrator.",
            ),
          );
        }
      });
      head.appendChild(roleSelect);
      row.appendChild(head);

      if (user.role === "consultant") {
        const grants = document.createElement("ul");
        grants.className = "access-grants";
        (user.grants || []).forEach((grant) => {
          const item = document.createElement("li");
          const source = grant.type === "job" ? jobs : grant.type === "lead" ? [] : customers;
          const match = source.find((candidate) => String(candidate.public_id || "") === grant.public_id);
          const typeLabel =
            grant.type === "job"
              ? localeText("Job", "Opgave")
              : grant.type === "lead"
                ? localeText("Enquiry", "Henvendelse")
                : localeText("Customer", "Kunde");
          const label = document.createElement("span");
          label.textContent = `${typeLabel}: ${accessLabelFor(match) || grant.public_id.slice(0, 8)}`;
          item.appendChild(label);

          if (grant.completed) {
            const done = document.createElement("span");
            done.className = "access-grant-completed";
            done.textContent = localeText("completed", "afsluttet");
            item.appendChild(done);
          }

          const remove = document.createElement("button");
          remove.type = "button";
          remove.className = "text-button";
          remove.textContent = localeText("Remove", "Fjern");
          remove.addEventListener("click", async () => {
            await request("/access/grants", {
              method: "DELETE",
              body: JSON.stringify({ user_id: user.id, type: grant.type, public_id: grant.public_id }),
              feedback: false,
            });
            say(localeText("Access removed.", "Adgang fjernet."));
            await load();
          });
          item.appendChild(remove);
          grants.appendChild(item);
        });

        if ((user.grants || []).length === 0) {
          const none = document.createElement("li");
          none.className = "muted small";
          none.textContent = localeText("Nothing assigned — this user sees nothing.", "Intet tildelt — denne bruger ser ingenting.");
          grants.appendChild(none);
        }
        row.appendChild(grants);

        const adder = document.createElement("div");
        adder.className = "access-add";
        const typeSelect = document.createElement("select");
        [
          ["contact", localeText("Customer", "Kunde")],
          ["job", localeText("Job", "Opgave")],
        ].forEach(([value, label]) => {
          const option = document.createElement("option");
          option.value = value;
          option.textContent = label;
          typeSelect.appendChild(option);
        });
        const itemSelect = document.createElement("select");
        const refresh = () => {
          accessFillOptions(
            itemSelect,
            typeSelect.value === "job" ? jobs : customers,
            typeSelect.value === "job" ? localeText("Job", "Opgave") : localeText("Customer", "Kunde"),
          );
        };
        typeSelect.addEventListener("change", refresh);
        refresh();

        const add = document.createElement("button");
        add.type = "button";
        add.className = "secondary compact";
        add.textContent = localeText("Assign", "Tildel");
        add.addEventListener("click", async () => {
          if (!itemSelect.value) return;
          await request("/access/grants", {
            method: "POST",
            body: JSON.stringify({ user_id: user.id, type: typeSelect.value, public_id: itemSelect.value }),
            feedback: false,
          });
          say(localeText("Access granted.", "Adgang tildelt."));
          await load();
        });

        adder.append(typeSelect, itemSelect, add);
        row.appendChild(adder);
      }

      root.appendChild(row);
    });
  }

  try {
    await load();
  } catch (error) {
    accessPanelLoaded = false;
    root.textContent = localeText("The user list could not be loaded.", "Brugerlisten kunne ikke hentes.");
  }
}

/* ------------------------------------------------------------------ *
 * Backup & restore: plan, destinations, history.
 * Shared verbatim between Lead to Cash and Lead to Cash Pro.
 * ------------------------------------------------------------------ */
/*
 * Which destinations exist is the server's to say, not this file's.
 *
 * Taking a backup and keeping it here is Lead to Cash's own. Sending it to
 * Dropbox, Google Drive, OneDrive, an SFTP server or a webhook is what Pro
 * adds, and the code that speaks to those services lives there. Without Pro
 * the list arrives empty, the choices are hidden, and a backup stays on the
 * server - which is where it started.
 *
 * The markup keeps all of them so this file stays identical in both plugins.
 */
let backupDestinations = {};
let backupConnections = {};
let backupSettingsState = {};

function backupProviderIds() {
  return Object.keys(backupDestinations || {});
}

function backupProviderLabel(id) {
  if (id === 'local') return localeText('Server only', 'Kun server');
  return (backupDestinations && backupDestinations[id]) || id;
}

/** Hides every destination the server did not offer. */
function applyBackupDestinations() {
  const offered = backupDestinations || {};
  const any = backupProviderIds().length > 0;

  const select = document.querySelector('#backup-provider');
  if (select) {
    select.querySelectorAll('option').forEach((option) => {
      if (option.value !== 'local') option.hidden = !offered[option.value];
    });
    if (select.value !== 'local' && !offered[select.value]) select.value = 'local';
  }

  document.querySelectorAll('[data-backup-provider]').forEach((button) => {
    button.hidden = !offered[button.dataset.backupProvider];
  });
  document.querySelectorAll('[data-backup-folder]').forEach((field) => {
    if (!offered[field.dataset.backupFolder]) field.hidden = true;
  });

  // The whole "Where backups can go" card is pointless with nowhere to go.
  const grid = document.querySelector('.backup-destinations');
  const card = grid ? grid.closest('section') : null;
  if (card) card.classList.toggle('is-unavailable', !any);
}
function renderBackupList(items) {
  const root = $("#backup-list"); if (!root) return;
  if (!items?.length) { root.innerHTML = `<p class="muted">${escapeHtml(localeText('No backups yet.', 'Ingen backups endnu.'))}</p>`; return; }
  root.innerHTML = items.map((item) => `<div class="backup-row"><div><strong>${escapeHtml(item.filename)}</strong><span class="muted small">${escapeHtml(formatDateTime(item.created_at))} · ${escapeHtml(formatFileSize(item.size))}</span></div><button type="button" class="secondary backup-restore danger" data-backup-file="${escapeHtml(item.filename)}">${escapeHtml(localeText('Restore', 'Gendan'))}</button></div>`).join("");
}
function renderBackupFolderFields() {
  const provider = $("#backup-provider")?.value || 'local';
  $$('[data-backup-folder]').forEach((el) => { el.hidden = el.dataset.backupFolder !== provider; });
  const note = $("#backup-destination-note");
  if (note) {
    const ready = provider === 'local' || Boolean(backupConnections[`${provider}_configured`]);
    note.textContent = provider === 'local'
      ? localeText('Backups stay on this server. Download them or choose a destination to keep a copy elsewhere.', 'Backups bliver på denne server. Vælg en destination for at have en kopi et andet sted.')
      : ready
        ? (backupConnections[`${provider}_verified_at`] ? localeText('Connection tested.', 'Forbindelsen er testet.') : localeText('Set up, but not tested yet. Use Test connection below.', 'Sat op, men ikke testet endnu. Brug Test forbindelse nedenfor.'))
        : localeText('This destination is not set up yet. Set it up under Destinations below.', 'Destinationen er ikke sat op endnu. Sæt den op under Destinationer nedenfor.');
    note.classList.toggle('error', !ready);
  }
}
function renderBackupProviderButtons() {
  backupProviderIds().forEach((id) => {
    const button = document.querySelector(`[data-backup-provider="${id}"]`);
    if (!button) return;
    const configured = Boolean(backupConnections[`${id}_configured`]);
    const verified = Boolean(backupConnections[`${id}_verified_at`]);
    button.classList.toggle('is-active', configured && verified);
    const status = button.querySelector('[data-backup-provider-status]');
    if (status) status.textContent = configured ? (verified ? localeText('Tested', 'Testet') : localeText('Not tested', 'Ikke testet')) : localeText('Set up', 'Opsæt');
  });
  renderBackupFolderFields();
}
async function loadBackup() {
  const [data, conn] = await Promise.all([
    request('/backup', { feedback: false }),
    request('/backup/connections', { feedback: false }).catch(() => ({ connections: {} })),
  ]);
  backupConnections = conn.connections || {};
  backupDestinations = data.destinations || {};
  applyBackupDestinations();
  const s = data.settings || {};
  backupSettingsState = s;
  if ($("#backup-enabled")) $("#backup-enabled").checked = Boolean(s.enabled);
  if ($("#backup-provider")) $("#backup-provider").value = backupDestinations[s.provider] ? (s.provider || 'local') : 'local';
  if ($("#backup-interval")) $("#backup-interval").value = s.interval || 'daily';
  if ($("#backup-time")) $("#backup-time").value = s.time || '03:00';
  if ($("#backup-retention")) $("#backup-retention").value = s.retention || 30;
  if ($("#backup-dropbox-path")) $("#backup-dropbox-path").value = s.dropbox_path || '/Backup';
  if ($("#backup-onedrive-path")) $("#backup-onedrive-path").value = s.onedrive_path || 'Backup';
  if ($("#backup-sftp-path")) $("#backup-sftp-path").value = s.sftp_path || '/backup';
  const indicator = $("#backup-active-indicator"); if (indicator) indicator.hidden = !s.enabled;
  const status = $("#backup-status");
  if (status) status.textContent = s.last_backup ? `${localeText('Last', 'Seneste')}: ${s.last_backup} · ${s.last_status === 'ok' ? localeText('OK', 'OK') : s.last_status}` : '';
  renderBackupProviderButtons();
  renderBackupList(data.backups || []);
}
async function saveBackupSettings() {
  await request('/backup', { method: 'PATCH', body: JSON.stringify({
    enabled: $("#backup-enabled")?.checked,
    provider: $("#backup-provider")?.value,
    interval: $("#backup-interval")?.value,
    time: $("#backup-time")?.value,
    retention: Number($("#backup-retention")?.value || 30),
    dropbox_path: $("#backup-dropbox-path")?.value || '/Backup',
    onedrive_path: $("#backup-onedrive-path")?.value || 'Backup',
    sftp_path: $("#backup-sftp-path")?.value || '/backup',
  }) });
  const status = $("#backup-status"); if (status) status.textContent = localeText('Backup plan saved.', 'Backupplan gemt.');
  await loadBackup();
}
async function runBackup() {
  const button = $("#backup-run"); if (button) button.disabled = true;
  const status = $("#backup-status"); if (status) status.textContent = localeText('Taking a backup…', 'Tager backup…');
  try {
    const data = await request('/backup/run', { method: 'POST', body: '{}', timeoutMs: 300000 });
    const remote = data.backup?.remote_path;
    showToast(remote ? `${localeText('Backup sent to', 'Backup sendt til')} ${remote}` : localeText('Backup saved on the server.', 'Backup gemt på serveren.'));
  } finally {
    if (button) button.disabled = false;
    await loadBackup().catch(() => null);
  }
}
async function restoreBackup(filename) {
  if (!window.confirm(localeText(`Restore ${filename}? A safety backup of the current state is taken first.`, `Gendan ${filename}? Der oprettes først en sikkerhedsbackup af den nuværende tilstand.`))) return;
  await request('/backup/restore', { method: 'POST', body: JSON.stringify({ filename }), timeoutMs: 300000 });
  window.location.reload();
}
async function importBackupFile(file) {
  if (!file) return;
  const status = $("#backup-import-status");
  if (status) status.textContent = localeText('Loading and checking the backup…', 'Indlæser og kontrollerer backup…');
  const form = new FormData(); form.append('backup_file', file, file.name);
  try {
    const data = await request('/backup/import', { method: 'POST', body: form, timeoutMs: 300000, successMessage: localeText('The backup file has been loaded.', 'Backupfilen er indlæst.') });
    renderBackupList(data.backups || []);
    const b = data.backup || {};
    if (status) status.textContent = `${localeText('Ready to restore', 'Klar til gendannelse')}${b.source_version ? ' · LTC ' + b.source_version : ''}${b.table_count ? ' · ' + b.table_count + ' ' + localeText('tables', 'tabeller') : ''}`;
  } catch (error) {
    if (status) status.textContent = error?.message || localeText('The backup file could not be loaded.', 'Backupfilen kunne ikke indlæses.');
  } finally {
    const input = $("#backup-import-file"); if (input) input.value = '';
  }
}

/* The destination dialogs. Secrets are never sent back: a saved one shows as a
 * hint (four characters and a length) and an empty field keeps it. */
function backupSecretField(id, name, label, opts = {}) {
  const c = backupConnections;
  const set = Boolean(c[`${name}_set`]);
  const hint = c[`${name}_hint`] || '';
  const placeholder = set ? `${localeText('Saved', 'Gemt')}: ${hint} — ${localeText('leave empty to keep it', 'lad feltet være tomt for at beholde den')}` : (opts.placeholder || '');
  const input = opts.textarea
    ? `<textarea id="${id}" rows="${opts.rows || 6}" spellcheck="false" autocomplete="off" placeholder="${escapeHtml(placeholder)}"></textarea>`
    : `<input id="${id}" type="password" autocomplete="new-password" spellcheck="false" placeholder="${escapeHtml(placeholder)}">`;
  return `<label>${escapeHtml(label)}${input}${opts.help ? `<small class="muted">${escapeHtml(opts.help)}</small>` : ''}</label>`;
}
function backupTextField(id, name, label, opts = {}) {
  const value = backupConnections[name] ?? opts.fallback ?? '';
  return `<label>${escapeHtml(label)}<input id="${id}" ${opts.type ? `type="${opts.type}"` : ''} value="${escapeHtml(String(value))}" autocomplete="off" spellcheck="false" ${opts.placeholder ? `placeholder="${escapeHtml(opts.placeholder)}"` : ''}>${opts.help ? `<small class="muted">${escapeHtml(opts.help)}</small>` : ''}</label>`;
}
function backupProviderBody(provider) {
  const c = backupConnections;
  if (provider === 'dropbox') return `
    <p class="muted small">${escapeHtml(localeText('Create an app at dropbox.com/developers with the files.content.write permission, authorise it with token_access_type=offline, and paste the app key, app secret and refresh token. The connection then renews itself.', 'Opret en app på dropbox.com/developers med rettigheden files.content.write, godkend den med token_access_type=offline, og indsæt app key, app secret og refresh token. Så fornyer forbindelsen sig selv.'))}</p>
    <div class="provider-grid">${backupTextField('bp-dropbox-key', 'dropbox_app_key', 'App key')}${backupSecretField('bp-dropbox-secret', 'dropbox_app_secret', 'App secret')}</div>
    ${backupSecretField('bp-dropbox-refresh', 'dropbox_refresh_token', 'Refresh token')}
    ${backupSecretField('bp-dropbox-token', 'dropbox_token', localeText('Access token (optional)', 'Adgangstoken (valgfrit)'), { help: localeText('Only without a refresh token. A Dropbox access token expires after four hours.', 'Kun uden refresh token. Et Dropbox-adgangstoken udløber efter fire timer.') })}`;
  if (provider === 'google_drive') return `
    <label>${escapeHtml(localeText('Sign in with', 'Log ind med'))}<select id="bp-google-auth"><option value="oauth" ${c.google_auth === 'oauth' ? 'selected' : ''}>${escapeHtml(localeText('OAuth – a personal Google account', 'OAuth – en almindelig Google-konto'))}</option><option value="service_account" ${c.google_auth !== 'oauth' ? 'selected' : ''}>${escapeHtml(localeText('Service account – a shared drive in Google Workspace', 'Servicekonto – et delt drev i Google Workspace'))}</option></select></label>
    ${backupTextField('bp-google-folder', 'google_folder_id', localeText('Folder ID', 'Mappe-ID'), { help: localeText('The last part of the folder\'s address in Google Drive.', 'Den sidste del af mappens adresse i Google Drive.') })}
    <div data-google-auth="oauth"><div class="provider-grid">${backupTextField('bp-google-client', 'google_client_id', 'Client ID')}${backupSecretField('bp-google-client-secret', 'google_client_secret', 'Client secret')}</div>${backupSecretField('bp-google-refresh', 'google_refresh_token', 'Refresh token', { help: localeText('From an OAuth client with the Google Drive API enabled and the drive scope.', 'Fra en OAuth-klient med Google Drive API slået til og drive-scope.') })}</div>
    <div data-google-auth="service_account">${backupSecretField('bp-google-sa', 'google_service_account', localeText('Service account key (JSON)', 'Servicekontoens nøgle (JSON)'), { textarea: true, help: localeText('The folder must be in a shared drive the service account is a member of. Google gives service accounts no storage of their own.', 'Mappen skal ligge i et delt drev, som servicekontoen er medlem af. Google giver ikke servicekonti egen lagerplads.') })}</div>`;
  if (provider === 'onedrive') return `
    <p class="muted small">${escapeHtml(localeText('An app registration in Microsoft Entra with the Files.ReadWrite.All application permission and admin consent.', 'En app-registrering i Microsoft Entra med applikationsrettigheden Files.ReadWrite.All og administratorgodkendelse.'))}</p>
    <div class="provider-grid">${backupTextField('bp-ms-tenant', 'microsoft_tenant_id', 'Tenant ID')}${backupTextField('bp-ms-client', 'microsoft_client_id', 'Client ID')}</div>
    ${backupSecretField('bp-ms-secret', 'microsoft_client_secret', 'Client secret')}
    ${backupTextField('bp-ms-user', 'microsoft_user', localeText('User (OneDrive)', 'Bruger (OneDrive)'), { placeholder: 'navn@firma.dk', help: localeText('Whose OneDrive to use. Leave empty and give a drive ID for a SharePoint library, or leave both empty for the root SharePoint site.', 'Hvis OneDrive der bruges. Lad feltet stå tomt og angiv et drive-ID til et SharePoint-bibliotek, eller lad begge stå tomme for rod-SharePoint-sitet.') })}
    ${backupTextField('bp-ms-drive', 'microsoft_drive_id', localeText('Drive ID (optional)', 'Drive-ID (valgfrit)'))}`;
  if (provider === 'sftp') return `
    <div class="provider-grid">${backupTextField('bp-sftp-host', 'sftp_host', 'Host')}${backupTextField('bp-sftp-port', 'sftp_port', 'Port', { type: 'number', fallback: '22' })}</div>
    ${backupTextField('bp-sftp-user', 'sftp_username', localeText('Username', 'Brugernavn'))}
    ${backupSecretField('bp-sftp-password', 'sftp_password', localeText('Password (or key passphrase)', 'Adgangskode (eller nøglens adgangssætning)'))}
    ${backupSecretField('bp-sftp-key', 'sftp_private_key', localeText('Private key (optional)', 'Privat nøgle (valgfri)'), { textarea: true, rows: 4, help: localeText('OpenSSH or PEM format. With a key, the password field unlocks the key.', 'OpenSSH- eller PEM-format. Med en nøgle bruges adgangskodefeltet til at låse nøglen op.') })}
    <label>${escapeHtml(localeText('Server key', 'Servernøgle'))}<input id="bp-sftp-hostkey" value="${escapeHtml(c.sftp_host_key || '')}" autocomplete="off" spellcheck="false" placeholder="${escapeHtml(localeText('Saved automatically on the first successful test', 'Gemmes automatisk ved første vellykkede test'))}"><small class="muted">${escapeHtml(localeText('Later connections must present the same key. Clear the field only if the server was replaced on purpose.', 'Senere forbindelser skal vise den samme nøgle. Ryd kun feltet, hvis serveren er skiftet med vilje.'))}</small></label>`;
  return `
    <p class="muted small">${escapeHtml(localeText('Each backup is posted as multipart/form-data to this address: the ZIP in the field "backup", with filename, created_at, sha256 and site. It must use https.', 'Hver backup sendes som multipart/form-data til denne adresse: ZIP-filen i feltet "backup", sammen med filename, created_at, sha256 og site. Adressen skal bruge https.'))}</p>
    ${backupTextField('bp-webhook-url', 'webhook_url', 'URL', { type: 'url', placeholder: 'https://' })}
    ${backupSecretField('bp-webhook-token', 'webhook_token', localeText('Bearer token (optional)', 'Bearer-token (valgfrit)'))}`;
}
function backupProviderPayload(provider) {
  const v = (id) => $(`#${id}`)?.value ?? '';
  if (provider === 'dropbox') return { dropbox_app_key: v('bp-dropbox-key'), dropbox_app_secret: v('bp-dropbox-secret'), dropbox_refresh_token: v('bp-dropbox-refresh'), dropbox_token: v('bp-dropbox-token') };
  if (provider === 'google_drive') return { google_auth: v('bp-google-auth'), google_folder_id: v('bp-google-folder'), google_client_id: v('bp-google-client'), google_client_secret: v('bp-google-client-secret'), google_refresh_token: v('bp-google-refresh'), google_service_account: v('bp-google-sa') };
  if (provider === 'onedrive') return { microsoft_tenant_id: v('bp-ms-tenant'), microsoft_client_id: v('bp-ms-client'), microsoft_client_secret: v('bp-ms-secret'), microsoft_user: v('bp-ms-user'), microsoft_drive_id: v('bp-ms-drive') };
  if (provider === 'sftp') return { sftp_host: v('bp-sftp-host'), sftp_port: v('bp-sftp-port') || '22', sftp_username: v('bp-sftp-user'), sftp_password: v('bp-sftp-password'), sftp_private_key: v('bp-sftp-key'), sftp_host_key: v('bp-sftp-hostkey') };
  return { webhook_url: v('bp-webhook-url'), webhook_token: v('bp-webhook-token') };
}
function syncGoogleAuthFields() {
  const mode = $('#bp-google-auth')?.value || 'oauth';
  $$('[data-google-auth]').forEach((el) => { el.hidden = el.dataset.googleAuth !== mode; });
}
function openBackupProviderModal(provider) {
  closeBackupProviderModal();
  const html = `<div class="archive-provider-modal backup-provider-modal" role="dialog" aria-modal="true" data-backup-modal="${escapeHtml(provider)}"><div class="archive-provider-dialog"><div class="archive-provider-head"><div><span class="settings-kicker">${escapeHtml(localeText('Backup destination', 'Backupdestination'))}</span><h2>${escapeHtml(backupProviderLabel(provider))}</h2></div><button type="button" class="archive-provider-close" data-backup-modal-close aria-label="${escapeHtml(localeText('Close', 'Luk'))}">×</button></div><div class="archive-provider-body">${backupProviderBody(provider)}</div><div class="archive-provider-footer"><span class="muted small" id="backup-provider-status" aria-live="polite"></span><div><button type="button" class="secondary" data-backup-provider-test="${escapeHtml(provider)}">${escapeHtml(localeText('Test connection', 'Test forbindelse'))}</button><button type="button" data-backup-provider-save="${escapeHtml(provider)}">${escapeHtml(localeText('Save', 'Gem'))}</button></div></div></div></div>`;
  document.body.insertAdjacentHTML('beforeend', html);
  syncGoogleAuthFields();
}
function closeBackupProviderModal() { document.querySelector('.backup-provider-modal')?.remove(); }
async function saveBackupProvider(provider, close = false) {
  const status = $('#backup-provider-status'); if (status) status.textContent = localeText('Saving…', 'Gemmer…');
  const data = await request('/backup/connections', { method: 'PATCH', body: JSON.stringify(backupProviderPayload(provider)) });
  backupConnections = data.connections || {};
  renderBackupProviderButtons();
  // Redraw from what was stored: secrets empty again, with their new hints, so
  // a second Save or Test does not send (and re-encrypt) them a second time.
  const body = document.querySelector('.backup-provider-modal .archive-provider-body');
  if (body) { body.innerHTML = backupProviderBody(provider); syncGoogleAuthFields(); }
  if (status) status.textContent = localeText('Saved.', 'Gemt.');
  if (close) closeBackupProviderModal();
}
async function testBackupProvider(provider) {
  const status = $('#backup-provider-status');
  try {
    await saveBackupProvider(provider);
    if (status) status.textContent = localeText('Testing…', 'Tester…');
    const data = await request(`/backup/test/${provider}`, { method: 'POST', body: '{}', timeoutMs: 60000, feedback: false });
    backupConnections = data.connections || backupConnections;
    renderBackupProviderButtons();
    if (status) { status.textContent = data.message || 'OK'; status.classList.remove('error'); }
    const hostKey = $('#bp-sftp-hostkey'); if (hostKey && backupConnections.sftp_host_key) hostKey.value = backupConnections.sftp_host_key;
    showToast(data.message || 'OK');
  } catch (error) {
    if (status) { status.textContent = error?.message || String(error); status.classList.add('error'); }
    await request('/backup/connections', { feedback: false }).then((d) => { backupConnections = d.connections || backupConnections; renderBackupProviderButtons(); }).catch(() => null);
  }
}
document.addEventListener('change', (event) => {
  if (event.target?.id === 'backup-import-file') { void importBackupFile(event.target.files?.[0]); return; }
  if (event.target?.id === 'backup-provider') { renderBackupFolderFields(); return; }
  if (event.target?.id === 'bp-google-auth') { syncGoogleAuthFields(); }
});
document.addEventListener('click', (event) => {
  const t = event.target;
  if (t.closest?.('#backup-save')) { event.preventDefault(); void saveBackupSettings(); return; }
  if (t.closest?.('#backup-run')) { event.preventDefault(); void runBackup(); return; }
  if (t.closest?.('#backup-import-select')) { event.preventDefault(); $("#backup-import-file")?.click(); return; }
  const restore = t.closest?.('.backup-restore'); if (restore) { event.preventDefault(); void restoreBackup(restore.dataset.backupFile); return; }
  const open = t.closest?.('[data-backup-provider]'); if (open) { event.preventDefault(); openBackupProviderModal(open.dataset.backupProvider); return; }
  if (t.closest?.('[data-backup-modal-close]') || t.classList?.contains('backup-provider-modal')) { event.preventDefault(); closeBackupProviderModal(); return; }
  const save = t.closest?.('[data-backup-provider-save]'); if (save) { event.preventDefault(); void saveBackupProvider(save.dataset.backupProviderSave, true); return; }
  const test = t.closest?.('[data-backup-provider-test]'); if (test) { event.preventDefault(); void testBackupProvider(test.dataset.backupProviderTest); }
});
document.addEventListener('keydown', (event) => { if (event.key === 'Escape' && document.querySelector('.backup-provider-modal')) closeBackupProviderModal(); });

/* A lead or quote that already belongs to another job (or a lead that already has
 * another quote) is usually a mistake, but not always - a second job or a revised
 * quote on the same enquiry is legitimate. So ask, once, and only when the link is
 * new: re-saving a record that was already linked this way does not ask again. */
function otherRecordsLinked(list, field, value, selfId) {
  if (!value) return [];
  return (list || []).filter((item) => String(item?.[field] || '') === String(value)
    && String(item?.public_id || '') !== String(selfId || '')
    && item?.status !== 'cancelled');
}
function confirmJobLinks(form) {
  const selfId = form.dataset.mode === 'edit' ? String(form.dataset.jobId || '') : '';
  const original = selfId ? (jobs.find((job) => String(job.public_id) === selfId) || {}) : {};
  const lines = [];
  const leadId = form.elements.lead_id?.value || '';
  if (leadId && leadId !== String(original.lead_id || '')) {
    const others = otherRecordsLinked(jobs, 'lead_id', leadId, selfId);
    if (others.length) lines.push(localeText(
      `The enquiry is already linked to ${others.map((j) => j.job_number || j.title).join(', ')}.`,
      `Henvendelsen er allerede tilknyttet ${others.map((j) => j.job_number || j.title).join(', ')}.`,
    ));
  }
  const quoteId = form.elements.quote_id?.value || '';
  if (quoteId && quoteId !== String(original.quote_id || '')) {
    const others = otherRecordsLinked(jobs, 'quote_id', quoteId, selfId);
    if (others.length) lines.push(localeText(
      `The quote is already linked to ${others.map((j) => j.job_number || j.title).join(', ')}.`,
      `Tilbuddet er allerede tilknyttet ${others.map((j) => j.job_number || j.title).join(', ')}.`,
    ));
  }
  if (!lines.length) return true;
  return window.confirm(`${lines.join('\n')}\n\n${selfId
    ? localeText('Save the job with this link anyway?', 'Vil du gemme opgaven med denne tilknytning alligevel?')
    : localeText('Are you sure you want to create the job?', 'Er du sikker på, at du vil oprette opgaven?')}`);
}
async function confirmQuoteLead(form) {
  const leadId = form.elements.lead_id?.value || '';
  const selfId = String(activeQuote?.public_id || '');
  if (!leadId || leadId === String(activeQuote?.lead_id || '')) return true;
  if (!quotes.length) await loadQuotes().catch(() => null);
  const others = otherRecordsLinked(quotes, 'lead_id', leadId, selfId);
  if (!others.length) return true;
  const names = others.map((q) => q.quote_number || q.title || localeText('a draft', 'en kladde')).join(', ');
  return window.confirm(`${localeText(`The enquiry is already linked to quote ${names}.`, `Henvendelsen er allerede tilknyttet tilbud ${names}.`)}\n\n${selfId
    ? localeText('Save the quote with this link anyway?', 'Vil du gemme tilbuddet med denne tilknytning alligevel?')
    : localeText('Are you sure you want to create the quote?', 'Er du sikker på, at du vil oprette tilbuddet?')}`);
}

/* ------------------------------------------------------------------ *
 * Overdue next actions: when an enquiry's meeting, call or follow-up
 * has passed, the responsible user has to say what happened before
 * carrying on - done, or moved to a new day. Nothing else closes it.
 * Shared verbatim between Lead to Cash and Lead to Cash Pro.
 * ------------------------------------------------------------------ */
let overdueCheckedAt = 0;
let overdueCheckRunning = false;
const OVERDUE_RECHECK_MS = 10 * 60 * 1000;

function overdueQuestion(action) {
  const questions = {
    meeting: localeText('Was the meeting held?', 'Blev mødet afholdt?'),
    inspection: localeText('Was the inspection carried out?', 'Blev besigtigelsen gennemført?'),
    phone: localeText('Was the call made?', 'Blev opkaldet foretaget?'),
    email: localeText('Was the e-mail sent?', 'Blev e-mailen sendt?'),
    followup: localeText('Was the follow-up done?', 'Blev opfølgningen gjort?'),
  };
  return questions[action.action_type] || localeText(`Was "${action.title}" done?`, `Blev "${action.title}" gjort?`);
}
function overdueYesLabel(action) {
  const labels = {
    meeting: localeText('Yes, held', 'Ja, afholdt'),
    inspection: localeText('Yes, done', 'Ja, gennemført'),
    phone: localeText('Yes, called', 'Ja, ringet'),
    email: localeText('Yes, sent', 'Ja, sendt'),
  };
  return labels[action.action_type] || localeText('Yes, done', 'Ja, gjort');
}
function overdueRowHtml(action) {
  const who = [action.customer_name, action.lead_subject].filter(Boolean).map(escapeHtml).join(' · ');
  const days = [1, 2, 3, 7, 14].map((d) => `<option value="${d}">${d === 1 ? localeText('1 day', '1 dag') : localeText(`${d} days`, `${d} dage`)}</option>`).join('');
  return `<li class="overdue-action" data-lead-id="${escapeHtml(action.lead_public_id)}" data-action-id="${escapeHtml(action.public_id)}">
    <div class="overdue-action-head"><strong>${escapeHtml(labelForActionType(action.action_type) || action.title)}</strong><span class="overdue-action-due">${escapeHtml(formatDateTime(action.scheduled_at))}</span></div>
    <div class="overdue-action-who">${who}</div>
    ${action.note ? `<div class="overdue-action-note muted small">${escapeHtml(action.note)}</div>` : ''}
    <p class="overdue-action-question">${escapeHtml(overdueQuestion(action))}</p>
    <div class="overdue-action-buttons">
      <button type="button" class="action-success" data-overdue-op="done">${escapeHtml(overdueYesLabel(action))}</button>
      <span class="overdue-postpone"><span class="muted small">${escapeHtml(localeText('No - postpone', 'Nej – udsæt'))}</span><select data-overdue-days aria-label="${escapeHtml(localeText('Postpone by', 'Udsæt med'))}">${days}</select><button type="button" class="secondary" data-overdue-op="postpone">${escapeHtml(localeText('Postpone', 'Udsæt'))}</button></span>
    </div>
    <p class="error small" data-overdue-error hidden></p>
  </li>`;
}
function renderOverdueDialog(items) {
  let dialog = document.querySelector('#overdue-actions-dialog');
  if (!dialog) {
    document.body.insertAdjacentHTML('beforeend', `<dialog id="overdue-actions-dialog" class="overdue-actions-dialog" aria-labelledby="overdue-actions-title"><div class="overdue-actions-body"><div class="eyebrow">${escapeHtml(localeText('Next actions', 'Næste handlinger'))}</div><h2 id="overdue-actions-title"></h2><p class="muted small">${escapeHtml(localeText('These dates have passed. Say what happened to each one before you continue.', 'Disse tidspunkter er passeret. Tag stilling til hver enkelt, før du fortsætter.'))}</p><ul class="overdue-actions-list"></ul></div></dialog>`);
    dialog = document.querySelector('#overdue-actions-dialog');
    // No way out but an answer: Escape does nothing.
    dialog.addEventListener('cancel', (event) => event.preventDefault());
    dialog.addEventListener('click', onOverdueClick);
  }
  dialog.querySelector('.overdue-actions-list').innerHTML = items.map(overdueRowHtml).join('');
  updateOverdueTitle(dialog);
  if (!dialog.open) dialog.showModal();
}
function updateOverdueTitle(dialog) {
  const count = dialog.querySelectorAll('.overdue-action').length;
  dialog.querySelector('#overdue-actions-title').textContent = count === 1
    ? localeText('1 action has passed its date', '1 handling er gået over tid')
    : localeText(`${count} actions have passed their date`, `${count} handlinger er gået over tid`);
}
async function onOverdueClick(event) {
  const button = event.target.closest('[data-overdue-op]');
  if (!button) return;
  const row = button.closest('.overdue-action');
  const dialog = row.closest('dialog');
  const error = row.querySelector('[data-overdue-error]');
  const payload = button.dataset.overdueOp === 'done'
    ? { completed: true }
    : { postpone_days: Number(row.querySelector('[data-overdue-days]')?.value || 1) };
  row.querySelectorAll('button, select').forEach((el) => { el.disabled = true; });
  error.hidden = true;
  try {
    await request(`/leads/${row.dataset.leadId}/actions/${row.dataset.actionId}`, { method: 'PATCH', body: JSON.stringify(payload), feedback: false });
    row.remove();
    if (!dialog.querySelector('.overdue-action')) {
      dialog.close();
      void Promise.allSettled([loadLeads(), loadDashboard(true), loadNavigationCounts()]);
    } else {
      updateOverdueTitle(dialog);
    }
  } catch (exception) {
    error.textContent = exception?.message || String(exception);
    error.hidden = false;
    row.querySelectorAll('button, select').forEach((el) => { el.disabled = false; });
  }
}
async function checkOverdueActions(force = false) {
  if (!currentUser || overdueCheckRunning) return;
  if (!force && Date.now() - overdueCheckedAt < OVERDUE_RECHECK_MS) return;
  if (document.querySelector('#overdue-actions-dialog')?.open) return;
  // First-run setup gets the screen to itself; the check runs when it closes.
  const setup = document.querySelector('#easy-setup-dialog');
  if (setup?.open) {
    if (!setup.dataset.overdueHooked) {
      setup.dataset.overdueHooked = '1';
      setup.addEventListener('close', () => void checkOverdueActions(true));
    }
    return;
  }
  overdueCheckRunning = true;
  try {
    const data = await request('/lead-actions/overdue', { feedback: false });
    overdueCheckedAt = Date.now();
    const items = Array.isArray(data?.items) ? data.items : [];
    if (items.length) renderOverdueDialog(items);
  } catch (_) {
    // A failed check is tried again on the next return to the app.
  } finally {
    overdueCheckRunning = false;
  }
}
document.addEventListener('visibilitychange', () => {
  if (document.visibilityState === 'visible') void checkOverdueActions();
});

// --- Email address check ----------------------------------------------------
// A misspelt address sends every mail to nobody, and nothing tells you: the
// customer simply never hears from you. Each email field is checked when it is
// left, and every form that holds one asks once more before it is submitted.
// The server looks for a misspelt common domain (gmial.com, hotmail.con,
// gmail.dk) and whether the domain can receive mail at all. It cannot see a
// missing letter before the @ - no check can - so the address is shown in the
// question, where a person can.
const emailCheckCache = new Map();

async function checkEmailAddress(value) {
  const email = String(value || "").trim();
  if (!email) return null;
  if (emailCheckCache.has(email)) return emailCheckCache.get(email);
  try {
    const result = await request(`/email-check?email=${encodeURIComponent(email)}`, { feedback: false, timeoutMs: 6000 });
    emailCheckCache.set(email, result);
    return result;
  } catch (e) {
    // Offline, or an older server: never block on it - and do not ask again
    // on every submit for the next minute.
    emailCheckCache.set(email, null);
    setTimeout(() => {
      if (emailCheckCache.get(email) === null) emailCheckCache.delete(email);
    }, 60000);
    return null;
  }
}

function emailCheckProblem(result) {
  if (!result || !["warning", "invalid"].includes(result.status)) return "";
  const issues = Array.isArray(result.issues) ? result.issues : [];
  const domain = String(result.domain || "");
  const parts = [];
  if (issues.includes("bounced")) parts.push(emailBounceText(result.bounce || {}));
  if (issues.includes("syntax")) parts.push(localeText("This is not a valid email address.", "Det er ikke en gyldig emailadresse."));
  if (issues.includes("typo")) parts.push(localeText(`Did you mean ${result.suggestion}?`, `Mente du ${result.suggestion}?`));
  else if (issues.includes("syntax") && result.suggestion) parts.push(localeText(`Did you mean ${result.suggestion}?`, `Mente du ${result.suggestion}?`));
  if (issues.includes("no_domain")) parts.push(localeText(`The domain ${domain} does not exist, so mail cannot arrive.`, `Domænet ${domain} findes ikke, så mail kan ikke komme frem.`));
  if (issues.includes("no_mail")) parts.push(localeText(`${domain} cannot receive email.`, `${domain} kan ikke modtage mail.`));
  return parts.join(" ");
}

/** "Mail to this address came back on 12-09-2026: the address does not exist." */
function emailBounceText(bounce) {
  const status = String(bounce.status || "");
  const when = bounce.at ? formatDateTime(bounce.at) : "";
  const why = /^5\.1\.[16]/.test(status)
    ? localeText("the address does not exist", "adressen findes ikke")
    : /^5\.(1\.2|4\.4)/.test(status)
      ? localeText("the domain does not exist", "domænet findes ikke")
      : /^5\.2\.2/.test(status)
        ? localeText("the mailbox is full", "indbakken er fuld")
        : /^5\.7\./.test(status)
          ? localeText("the recipient's server refused it", "modtagerens server afviste den")
          : localeText("it could not be delivered", "den kunne ikke leveres");
  return when
    ? localeText(`Mail to this address came back on ${when}: ${why}.`, `Mail til denne adresse kom retur ${when}: ${why}.`)
    : localeText(`Mail to this address came back: ${why}.`, `Mail til denne adresse kom retur: ${why}.`);
}

function emailHintFor(input, create = true) {
  let hint = input.parentElement?.querySelector(":scope > .email-check-hint");
  if (!hint && create) {
    hint = document.createElement("small");
    hint.className = "email-check-hint";
    hint.setAttribute("aria-live", "polite");
    input.insertAdjacentElement("afterend", hint);
  }
  return hint;
}

function renderEmailHint(input, result) {
  const problem = emailCheckProblem(result);
  const hint = emailHintFor(input, problem !== "");
  if (!hint) return;
  /*
   * Unchanged: leave it be. Rebuilding it would replace the "Use ..." button
   * between the mousedown that leaves the field and the click on it, and the
   * click would land on nothing.
   */
  const key = problem ? `${result.email}|${problem}` : "";
  if (hint.dataset.key === key && hint.hidden === (problem === "")) return;
  hint.dataset.key = key;
  hint.hidden = problem === "";
  hint.classList.toggle("is-bounced", Array.isArray(result?.issues) && result.issues.includes("bounced"));
  hint.innerHTML = "";
  if (!problem) return;
  hint.append(document.createTextNode(`${problem} `));
  if (result.suggestion) {
    const fix = document.createElement("button");
    fix.type = "button";
    fix.className = "link-button email-check-fix";
    fix.textContent = localeText(`Use ${result.suggestion}`, `Brug ${result.suggestion}`);
    fix.addEventListener("click", () => {
      input.value = result.suggestion;
      input.dispatchEvent(new Event("input", { bubbles: true }));
      input.dispatchEvent(new Event("change", { bubbles: true }));
      checkEmailAddress(input.value).then((next) => renderEmailHint(input, next));
    });
    hint.append(fix);
  }
}

function isCheckedEmailInput(target) {
  return target instanceof HTMLInputElement && target.type === "email" && !target.readOnly && !target.disabled;
}

document.addEventListener("focusout", (event) => {
  const input = event.target;
  if (!isCheckedEmailInput(input)) return;
  const value = input.value.trim();
  if (!value) {
    renderEmailHint(input, null);
    return;
  }
  checkEmailAddress(value).then((result) => {
    if (input.value.trim() === value) renderEmailHint(input, result);
  });
});

document.addEventListener("input", (event) => {
  const input = event.target;
  if (!isCheckedEmailInput(input)) return;
  const hint = emailHintFor(input, false);
  if (hint && !hint.contains(document.activeElement)) {
    hint.hidden = true;
    hint.dataset.key = "";
  }
  delete input.dataset.emailAccepted;
});

/*
 * Before a form with an email address is submitted. Runs in the capture phase,
 * ahead of the form's own handler; when the address looks wrong, the person is
 * asked, and the submit is replayed (with the same button, so "Save and send"
 * stays "Save and send") once they have answered.
 */
document.addEventListener(
  "submit",
  async (event) => {
    const form = event.target;
    if (!(form instanceof HTMLFormElement)) return;
    if (form.dataset.emailCheckPassed === "1") {
      delete form.dataset.emailCheckPassed;
      return;
    }
    // A second click while the address is being checked: swallow it, or the
    // form would be sent twice once the check comes back.
    if (form.dataset.emailChecking === "1") {
      event.preventDefault();
      event.stopImmediatePropagation();
      return;
    }
    const inputs = [...form.querySelectorAll('input[type="email"]')].filter(
      (input) => isCheckedEmailInput(input) && input.value.trim() && input.dataset.emailAccepted !== input.value.trim(),
    );
    if (!inputs.length) return;
    const pending = inputs.some((input) => !emailCheckCache.has(input.value.trim()));
    const known = inputs.map((input) => emailCheckCache.get(input.value.trim()));
    if (!pending && !known.some((result) => emailCheckProblem(result))) return;

    event.preventDefault();
    event.stopImmediatePropagation();
    const submitter = event.submitter && form.contains(event.submitter) ? event.submitter : null;
    form.dataset.emailChecking = "1";
    const wasDisabled = submitter ? submitter.disabled : false;
    if (submitter) submitter.disabled = true;
    let proceed = true;
    try {
      for (const input of inputs) {
        const value = input.value.trim();
        const result = await checkEmailAddress(value);
        const problem = emailCheckProblem(result);
        renderEmailHint(input, result);
        if (!problem) continue;
        const question = localeText(
          `Check the email address: ${value}\n\n${problem}\n\nContinue with this address anyway?`,
          `Tjek emailadressen: ${value}\n\n${problem}\n\nFortsæt alligevel med denne adresse?`,
        );
        if (!window.confirm(question)) {
          proceed = false;
          input.focus();
          break;
        }
        input.dataset.emailAccepted = value;
      }
    } finally {
      delete form.dataset.emailChecking;
      if (submitter) submitter.disabled = wasDisabled;
    }
    if (!proceed) return;
    /*
     * Replayed as the app itself submits these forms: a synthetic submit
     * event, which the form's own handler takes as usual. Never form.submit()
     * or requestSubmit(): those are real browser submits, and on a form
     * without an action the first would put every field in the address bar.
     */
    form.dataset.emailCheckPassed = "1";
    try {
      const replay = typeof SubmitEvent === "function"
        ? new SubmitEvent("submit", { bubbles: true, cancelable: true, submitter })
        : new Event("submit", { bubbles: true, cancelable: true });
      form.dispatchEvent(replay);
    } finally {
      delete form.dataset.emailCheckPassed;
    }
  },
  true,
);

/** For sends that have no form of their own (a payment reminder): '' when fine, otherwise what is wrong. */
async function emailProblemFor(address) {
  const value = String(address || "").trim();
  if (!value) return "";
  return emailCheckProblem(await checkEmailAddress(value));
}

// A form that is reset for a new record starts without the last one's warning.
document.addEventListener(
  "reset",
  (event) => {
    const form = event.target;
    if (!(form instanceof HTMLFormElement)) return;
    form.querySelectorAll(".email-check-hint").forEach((hint) => {
      hint.hidden = true;
      hint.dataset.key = "";
    });
    form.querySelectorAll('input[type="email"]').forEach((input) => delete input.dataset.emailAccepted);
  },
  true,
);

/*
 * A record opened for work shows its address's problems straight away - a
 * customer whose mail keeps coming back is exactly the one nobody is looking
 * at the email field for. Wraps the functions that fill the customer, invoice
 * and quote forms.
 */
function checkEmailInputsIn(root) {
  if (!root) return;
  root.querySelectorAll('input[type="email"]').forEach((input) => {
    const value = input.value.trim();
    if (!isCheckedEmailInput(input) || !value) {
      renderEmailHint(input, null);
      return;
    }
    checkEmailAddress(value).then((result) => {
      if (input.value.trim() === value) renderEmailHint(input, result);
    });
  });
}
for (const [name, selector] of [["fillCustomer", "#customer-detail-form"], ["fillInvoice", "#invoice-form"], ["fillQuote", "#quote-form"]]) {
  const original = globalThis[name] ?? (typeof window !== "undefined" ? window[name] : undefined);
  if (typeof original !== "function") continue;
  const wrapped = function (...args) {
    const out = original.apply(this, args);
    Promise.resolve(out).finally(() => setTimeout(() => checkEmailInputsIn(document.querySelector(selector)), 0));
    return out;
  };
  if (name === "fillCustomer") fillCustomer = wrapped;
  if (name === "fillInvoice") fillInvoice = wrapped;
  if (name === "fillQuote") fillQuote = wrapped;
}
