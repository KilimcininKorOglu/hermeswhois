/* Hermes WHOIS lookup page. Vanilla JavaScript, no dependencies. */

(function () {
  'use strict';

  const page = window.HERMES_INITIAL_QUERY;

  // The texts come from lang-tr.php or lang-en.php.
  const texts = page.texts;

  const LOOKUPS = {
    whois: { endpoint: '/api/v1/whois', cacheHours: 12, other: 'ssl', ...texts.whois },
    ssl: { endpoint: '/api/v1/ssl', cacheHours: 6, other: 'whois', ...texts.ssl }
  };

  const lookup = LOOKUPS[page.type];

  const elements = {
    form: document.getElementById('search-form'),
    input: document.getElementById('search-input'),
    button: document.getElementById('search-btn'),
    error: document.getElementById('search-error'),
    results: document.getElementById('results'),
    ticker: document.getElementById('ticker'),
    tickerSwitch: document.getElementById('ticker-switch'),
    languageLink: document.getElementById('language-link'),
    typeLinks: document.querySelectorAll('[data-type]')
  };

  function escapeHtml(text) {
    const node = document.createElement('div');
    node.textContent = String(text);
    return node.innerHTML;
  }

  // The host with "www." can have another certificate, so only a WHOIS lookup removes it.
  function cleanDomain(value, type) {
    const host = value.trim().toLowerCase()
      .replace(/^[a-z]+:\/\//, '')
      .split(/[/?#:]/)[0];
    return type === 'ssl' ? host : host.replace(/^www\.(?=[^.]+\.)/, '');
  }

  // Builds the same address as lookup_path() in index.php.
  function pagePath(type, domain, language = page.language) {
    const prefix = language === 'en' ? '/en' : '';
    if (domain) return `${prefix}/${type}/${encodeURIComponent(domain)}`;
    return type === 'ssl' ? `${prefix}/ssl` : prefix || '/';
  }

  // Gives the page the same address and title that the server gives to this result.
  function showAddress(domain) {
    const path = pagePath(page.type, domain);
    window.history.replaceState({}, '', path);
    document.querySelector('link[rel=canonical]').href = page.siteUrl + path;
    document.querySelectorAll('link[hreflang]').forEach((link) => {
      link.href = page.siteUrl + pagePath(page.type, domain, link.hreflang);
    });
    elements.languageLink.href = pagePath(page.type, domain, elements.languageLink.hreflang);
    document.title = `${domain} - ${page.heading} - Hermes WHOIS`;
  }

  // Keeps the typed domain when the visitor switches between WHOIS and SSL.
  function updateTypeLinks() {
    elements.typeLinks.forEach((link) => {
      const { type } = link.dataset;
      link.href = pagePath(type, cleanDomain(elements.input.value, type));
    });
  }

  // ---------- Results ----------

  function showResults(html) {
    elements.results.innerHTML = html;
    elements.results.hidden = html === '';
  }

  function formatDate(value) {
    if (page.language === 'en') return value;
    return value.replace(/^(\d{4})-(\d{2})-(\d{2})(?: (\d{2}:\d{2}):\d{2})?$/, (_, year, month, day, time) =>
      `${day}.${month}.${year}${time ? ` ${time}` : ''}`);
  }

  function tagList(items) {
    return `<ul class="tags">${items.map((item) => `<li class="tag">${escapeHtml(item)}</li>`).join('')}</ul>`;
  }

  function splitList(value, separator) {
    return value.split(separator).map((item) => item.trim()).filter(Boolean);
  }

  const FORMATTERS = {
    DNS: (value) => tagList(splitList(value, '<br>').map((item) => item.toLowerCase())),
    DomainStatus: (value) => tagList(splitList(value, '<br>')),
    DNSSEC: (value) => (/^(signed|yes)/i.test(value) ? texts.signed : texts.unsigned),
    alt_names: (value) => tagList(splitList(value, ',').map((item) => item.replace(/^DNS:/, '')))
  };

  function hasValue(main, key) {
    const value = main[key];
    if (key === 'domainCode' && value === main.domain) return false;
    return Boolean(value) && value !== '404';
  }

  function resultRow(main, key) {
    const value = String(main[key]);
    const format = FORMATTERS[key] || ((text) => escapeHtml(formatDate(text)));
    return `<div><dt>${lookup.fields[key]}</dt><dd>${format(value)}</dd></div>`;
  }

  function rawRecord(raw, isOpen) {
    if (!raw) return '';
    const text = raw.replace(/<br>/g, '').trim();
    return `<details class="raw"${isOpen ? ' open' : ''}><summary>${texts.rawRecord}</summary><pre tabindex="0">${escapeHtml(text)}</pre></details>`;
  }

  function renderRecord(data, domain) {
    const rows = Object.keys(lookup.fields).filter((key) => hasValue(data.main, key)).map((key) => resultRow(data.main, key));
    const body = rows.length
      ? `<dl class="form-table">${rows.join('')}</dl>`
      : `<p class="card-body muted">${texts.noFields}</p>`;
    const cached = data.cache === 'true'
      ? `<span class="muted">${texts.cached.replace('{hours}', lookup.cacheHours)}</span>`
      : '';

    showResults(`
      <section class="card">
        <h2 class="card-head is-blue result-title">${escapeHtml(data.main.domain || domain)}</h2>
        ${body}
        ${rawRecord(data.whois, rows.length === 0)}
        <div class="form-actions">
          <a class="btn" href="${pagePath(lookup.other, cleanDomain(domain, lookup.other))}">${lookup.otherLabel}</a>
          ${cached}
        </div>
      </section>`);
  }

  function renderUnregistered(domain) {
    showResults(`
      <section class="notice">
        <h2>${texts.freeHeading.replace('{domain}', () => escapeHtml(domain))}</h2>
        <p>${texts.freeText}</p>
      </section>`);
  }

  function renderError(message) {
    showResults('');
    elements.error.textContent = texts.errors[message] || texts.defaultError;
  }

  function renderAnswer(data, domain) {
    if (data.unregistered) {
      renderUnregistered(data.domain);
    } else if (data.main) {
      renderRecord(data, domain);
    } else {
      renderError(data.error || data.result);
    }
  }

  // ---------- Lookup ----------

  function setLoading(isLoading) {
    elements.button.disabled = isLoading;
    // The style hides what is below, so the answer does not push it down in front of the visitor.
    elements.results.classList.toggle('is-loading', isLoading);
    if (!isLoading) return;

    elements.error.textContent = '';
    showResults(`
      <section class="card">
        <h2 class="card-head">${lookup.loading}</h2>
        <div class="card-body">
          <p>${texts.connecting}</p>
          <div class="progress" aria-hidden="true"></div>
        </div>
      </section>`);
  }

  async function postLookup(domain) {
    const response = await fetch(lookup.endpoint, {
      method: 'POST',
      body: new URLSearchParams({ domain, csrf_token: page.csrfToken })
    });
    return response.json();
  }

  // Another tab can replace the session of this page. The answer then holds the current token for one more try.
  async function requestLookup(domain) {
    const answer = await postLookup(domain);
    if (!answer.csrf_token) return answer;

    page.csrfToken = answer.csrf_token;
    return postLookup(domain);
  }

  async function runLookup() {
    if (elements.button.disabled) return;

    const domain = cleanDomain(elements.input.value, page.type);
    if (!domain) {
      showResults('');
      elements.error.textContent = texts.emptyDomain;
      elements.input.focus();
      return;
    }

    elements.input.value = domain;
    updateTypeLinks();
    showAddress(domain);
    setLoading(true);

    try {
      renderAnswer(await requestLookup(domain), domain);
    } catch (error) {
      console.error('Lookup failed:', error);
      renderError(error.message);
    } finally {
      setLoading(false);
    }
  }

  // ---------- Start ----------

  elements.form.addEventListener('submit', (event) => {
    event.preventDefault();
    runLookup();
  });

  elements.input.addEventListener('input', updateTypeLinks);

  elements.tickerSwitch.addEventListener('click', () => {
    const isPaused = elements.ticker.classList.toggle('is-paused');
    elements.tickerSwitch.textContent = isPaused ? texts.startTicker : texts.stopTicker;
  });

  // The mobile menu links to anchors on the same page, so close it after a choice.
  document.querySelector('.menu').addEventListener('click', (event) => {
    if (event.target.closest('a')) event.currentTarget.open = false;
  });

  updateTypeLinks();
  if (page.domain) runLookup();
})();
