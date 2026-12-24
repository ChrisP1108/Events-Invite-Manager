/* global ajaxurl, eimRegistryAdmin */

/**
 * Gifts & Registry → API Integrations.
 *
 * - RegistryTable: the integration list and an integration's cached-product
 *   list. Live search (250 ms debounce), the "search in column" dropdown,
 *   extra filter selects (status / category / retailer), sortable headers and
 *   pagination, all through WordPress AJAX. Rows come back as server-rendered
 *   HTML from RegistryIntegrationsPage.
 * - StatusPoller: while a sync is queued or running, refreshes the status
 *   panel every few seconds so the page shows when it finishes.
 *
 * Nonces and initial state come from eimRegistryAdmin (AdminMenu::enqueueScripts()).
 */
(() => {
    'use strict';

    const config = window.eimRegistryAdmin ?? {};

    const ajaxUrl = (action, params = {}) => {
        const url = new URL(ajaxurl, window.location.href);
        url.searchParams.set('action', action);
        for (const [key, value] of Object.entries(params)) {
            url.searchParams.set(key, String(value));
        }
        return url;
    };

    const debounce = (fn, delay = 250) => {
        let timer = 0;
        return (...args) => {
            window.clearTimeout(timer);
            timer = window.setTimeout(() => fn(...args), delay);
        };
    };

    class RegistryTable {
        #opts;
        #table;
        #tbody;
        #search;
        #field;
        #count;
        #spinner;
        #perPageSel;
        #paginationNav;
        #filters;
        #sort;
        #order;
        #page = 1;
        #perPage = 10;
        #request = 0;

        /**
         * @param {Object} opts
         * @param {string} opts.prefix   Search input ID (renderSearchBar's $inputId).
         * @param {string} opts.tableId
         * @param {string} opts.countId
         * @param {string} opts.spinnerId
         * @param {string} opts.action   wp_ajax action.
         * @param {string} opts.nonce
         * @param {string} opts.storageKey Per-page preference key.
         * @param {string} opts.defaultSort
         * @param {Object} [opts.extra]  Extra fixed query params.
         * @param {string} [opts.filterSelector] Selects whose data-filter value is sent.
         */
        constructor(opts) {
            this.#opts          = opts;
            this.#table         = document.getElementById(opts.tableId);
            this.#tbody         = this.#table?.querySelector('tbody') ?? null;
            this.#search        = document.getElementById(opts.prefix);
            this.#field         = document.getElementById(`${opts.prefix}-field`);
            this.#count         = document.getElementById(opts.countId);
            this.#spinner       = document.getElementById(opts.spinnerId);
            this.#perPageSel    = document.getElementById(`${opts.prefix}-per-page`);
            this.#paginationNav = document.getElementById(`${opts.prefix}-pagination`);
            this.#filters       = opts.filterSelector ? Array.from(document.querySelectorAll(opts.filterSelector)) : [];

            if (!this.#table || !this.#tbody || !opts.nonce) return;

            this.#sort    = this.#table.dataset.sort  || opts.defaultSort;
            this.#order   = this.#table.dataset.order || 'asc';
            this.#perPage = window.eimRestorePerPage?.(this.#perPageSel, opts.storageKey, 10, () => this.#refresh()) ?? 10;

            this.#perPageSel?.addEventListener('change', () => {
                this.#perPage = Number(this.#perPageSel.value);
                window.eimPersistPerPage?.(opts.storageKey, this.#perPage);
                this.#page = 1;
                this.#refresh();
            });
            this.#search?.addEventListener('input', debounce(() => { this.#page = 1; this.#refresh(); }));
            this.#field?.addEventListener('change', () => { this.#page = 1; this.#refresh(); });
            for (const select of this.#filters) {
                select.addEventListener('change', () => { this.#page = 1; this.#refresh(); });
            }

            for (const link of this.#table.querySelectorAll('.eim-sort-link')) {
                link.addEventListener('click', (event) => {
                    event.preventDefault();
                    this.#sort  = link.dataset.sort  || opts.defaultSort;
                    this.#order = link.dataset.order || 'asc';
                    this.#page  = 1;
                    this.#refresh();
                });
            }

            this.#renderPagination(Number(this.#table.dataset.total || 0));
        }

        async #refresh() {
            const requestId = ++this.#request;
            this.#spinner?.classList.add('is-active');

            try {
                const params = {
                    nonce:    this.#opts.nonce,
                    query:    this.#search?.value || '',
                    field:    this.#field?.value || '',
                    sort:     this.#sort,
                    order:    this.#order,
                    page:     this.#page,
                    per_page: this.#perPage,
                    ...(this.#opts.extra ?? {}),
                };
                for (const select of this.#filters) {
                    params[select.dataset.filter] = select.value;
                }

                const response = await fetch(ajaxUrl(this.#opts.action, params), { credentials: 'same-origin' });
                const { success, data } = await response.json();

                // Ignore answers to superseded requests.
                if (!success || requestId !== this.#request) return;

                this.#tbody.innerHTML = data.html || '';
                const count = Number(data.count || 0);
                if (this.#count) this.#count.textContent = `${count} result${count === 1 ? '' : 's'}`;
                this.#updateSortLinks();
                this.#renderPagination(Number(data.total || 0));
            } catch (err) {
                console.error('[EIM] Registry table refresh failed:', err);
            } finally {
                if (requestId === this.#request) this.#spinner?.classList.remove('is-active');
            }
        }

        #renderPagination(total) {
            window.eimRenderPagination?.(this.#paginationNav, {
                total,
                perPage: this.#perPage,
                page:    this.#page,
                onPageChange: (p) => { this.#page = p; this.#refresh(); },
            });
        }

        #updateSortLinks() {
            this.#table.dataset.sort  = this.#sort;
            this.#table.dataset.order = this.#order;
            for (const link of this.#table.querySelectorAll('.eim-sort-link')) {
                const isCurrent = link.dataset.sort === this.#sort;
                link.dataset.order = isCurrent && this.#order === 'asc' ? 'desc' : 'asc';
                const indicator = link.querySelector('span');
                if (indicator) indicator.textContent = isCurrent ? (this.#order === 'asc' ? '^' : 'v') : '';
            }
        }
    }

    class StatusPoller {
        static #ACTIVE = new Set(['queued', 'running']);
        static #INTERVAL = 4000;
        static #MAX_POLLS = 90;

        #panel;
        #polls = 0;
        #wasActive = false;

        constructor(panel) {
            this.#panel = panel;
            if (!panel || !config.statusNonce) return;
            this.#wasActive = StatusPoller.#ACTIVE.has(panel.dataset.state || '');
            if (this.#wasActive) this.#schedule();
        }

        #schedule() {
            window.setTimeout(() => this.#poll(), StatusPoller.#INTERVAL);
        }

        async #poll() {
            if (++this.#polls > StatusPoller.#MAX_POLLS) return;

            try {
                const url = ajaxUrl('eim_registry_status', { nonce: config.statusNonce, integration_id: this.#panel.dataset.integrationId });
                const response = await fetch(url, { credentials: 'same-origin' });
                const { success, data } = await response.json();
                if (!success) return;

                const active = StatusPoller.#ACTIVE.has(data.state);
                this.#panel.dataset.state = data.state;
                this.#panel.innerHTML = data.html || '';

                if (active) {
                    this.#schedule();
                } else if (this.#wasActive) {
                    // Finished: reload so the product list shows the new snapshot.
                    window.location.reload();
                }
            } catch (err) {
                console.error('[EIM] Registry status refresh failed:', err);
                this.#schedule();
            }
        }
    }

    document.addEventListener('DOMContentLoaded', () => {
        if (config.table?.enabled) {
            new RegistryTable({
                prefix: 'eim-registry-search',
                tableId: 'eim-registry-table',
                countId: 'eim-registry-count',
                spinnerId: 'eim-registry-loading',
                action: 'eim_search_registry_integrations',
                nonce: config.searchNonce,
                storageKey: 'eim_per_page_registry_integrations',
                defaultSort: config.table.sort || 'name',
            });
        }

        if (config.gifts?.enabled) {
            const table = document.getElementById('eim-registry-gifts-table');
            new RegistryTable({
                prefix: 'eim-registry-gift-search',
                tableId: 'eim-registry-gifts-table',
                countId: 'eim-registry-gift-count',
                spinnerId: 'eim-registry-gift-loading',
                action: 'eim_search_registry_gifts',
                nonce: config.giftSearchNonce,
                storageKey: 'eim_per_page_registry_gifts',
                defaultSort: config.gifts.sort || 'position',
                extra: { integration_id: table?.dataset.integrationId || '0' },
                filterSelector: '.eim-registry-filters select[data-filter]',
            });
            new StatusPoller(document.getElementById('eim-registry-status'));
        }
    });
})();
