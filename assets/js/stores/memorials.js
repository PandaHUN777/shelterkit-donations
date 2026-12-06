/**
 * Memorials Store — Unified
 *
 * Single Interactivity store for the Memorial Wall block.
 *
 * Architecture:
 * - Instance state lives in data-wp-context (set by render.php).
 * - Context is split: mutable state at root, immutable config in ctx.config.
 * - Derived getters use getContext() — multi-instance safe.
 * - Filter / search / paged-pagination changes fetch results from the
 *   Abilities REST endpoint and replace context.items, then sync the URL
 *   via history.pushState. This keeps the loading indicator (isLoading)
 *   bracketing the actual request precisely. A popstate listener reloads
 *   on back/forward so the URL and the rendered filters stay in sync.
 * - "Load More" mode uses the same REST endpoint but appends.
 * - Highlighting is applied client-side via a data-wp-watch callback
 *   that reads the search term and applies <mark> tags via DOM manipulation.
 *
 * @package Starter_Shelter
 * @since   2.1.0
 */

import { store, getConfig, getContext, getElement, withSyncEvent } from '@wordpress/interactivity';

/**
 * Monotonically increasing navigation counter.
 * When a new navigation starts, the previous one is considered stale and
 * its finally{} block skips resetting isLoading (the new nav owns that).
 *
 * @type {number}
 */
let navCounter = 0;


const { state, actions } = store( 'shelter-donations/memorials', {

    state: {
        /**
         * Derived: are results empty (and not loading)?
         */
        get isEmpty() {
            const ctx = getContext();
            return ! ctx.isLoading && ( ! ctx.items || ctx.items.length === 0 );
        },

        /**
         * Derived: has more pages to load.
         */
        get hasMore() {
            const ctx = getContext();
            return ( ctx.page ?? 0 ) < ( ctx.totalPages ?? 0 );
        },

        /**
         * Derived: has a previous page.
         */
        get hasPrev() {
            const ctx = getContext();
            return ( ctx.page ?? 0 ) > 1;
        },

        /**
         * Derived: has a next page.
         */
        get hasNext() {
            const ctx = getContext();
            return ( ctx.page ?? 0 ) < ( ctx.totalPages ?? 0 );
        },

        /**
         * Derived: total pages (used in template binding).
         */
        get totalPages() {
            const ctx = getContext();
            return ctx.totalPages ?? 0;
        },

        /**
         * Derived: should the paged pagination nav be visible?
         *
         * The Interactivity API directive processor only supports path
         * references and ! negation — no inline comparison expressions.
         */
        get showPagedPagination() {
            const ctx = getContext();
            return ( ctx.totalPages ?? 0 ) > 1;
        },

        /**
         * Derived: any active filter?
         */
        get hasActiveFilters() {
            const ctx = getContext();
            const f   = ctx.filters ?? {};
            return !!(
                f.search ||
                ( f.type && f.type !== 'all' ) ||
                ( f.dedication && f.dedication !== 'all' ) ||
                f.year
            );
        },

        /**
         * Derived: human-readable results summary.
         */
        get resultsText() {
            const ctx = getContext();
            // Any in-flight filter/pagination shows a busy message — the
            // count area is aria-live, so this announces to screen readers
            // too. (Initial empty load also lands here.)
            if ( ctx.isLoading ) {
                return ( ! ctx.items || ctx.items.length === 0 )
                    ? 'Loading…'
                    : 'Updating…';
            }
            const t = ctx.total ?? 0;
            return t === 1 ? '1 memorial' : `${ t } memorials`;
        },

        /**
         * Derived: pagination info for load-more mode.
         */
        get paginationInfo() {
            const ctx     = getContext();
            const showing = ctx.items?.length ?? 0;
            return `Showing ${ showing } of ${ ctx.total ?? 0 }`;
        },

        /**
         * Derived: "Page X of Y" label for paged mode. Bound so it tracks
         * the live page/total after client-side filtering (the SSR text is
         * only the initial value).
         */
        get pagedInfo() {
            const ctx = getContext();
            return `Page ${ ctx.page ?? 1 } of ${ ctx.totalPages ?? 1 }`;
        },

        /**
         * Derived: previous page URL.
         */
        get prevPageUrl() {
            const ctx = getContext();
            if ( ( ctx.page ?? 0 ) <= 1 ) return '';
            return buildFilterUrl( ctx, ctx.page - 1 );
        },

        /**
         * Derived: next page URL.
         */
        get nextPageUrl() {
            const ctx = getContext();
            if ( ( ctx.page ?? 0 ) >= ( ctx.totalPages ?? 0 ) ) return '';
            return buildFilterUrl( ctx, ctx.page + 1 );
        },

        /**
         * Derived: truncated tribute for the current item in data-wp-each.
         */
        get truncatedTribute() {
            const ctx  = getContext();
            const text = ctx.item?.tribute_message ?? '';
            if ( ! text ) return '';

            const max = ctx.config?.truncateLength || 100;
            if ( text.length <= max ) return text;

            const cut       = text.substring( 0, max );
            const lastSpace = cut.lastIndexOf( ' ' );
            return ( lastSpace > max * 0.7 ? cut.substring( 0, lastSpace ) : cut ) + '…';
        },

        /**
         * Derived: type badge label for the current item.
         */
        get typeBadgeLabel() {
            const ctx = getContext();
            return ctx.item?.memorial_type === 'pet' ? 'Pet' : 'Person';
        },

        /**
         * Derived: is the current item a person memorial?
         */
        get isTypePerson() {
            const ctx = getContext();
            return ctx.item?.memorial_type === 'person';
        },

        /**
         * Derived: is the current item a pet memorial?
         */
        get isTypePet() {
            const ctx = getContext();
            return ctx.item?.memorial_type === 'pet';
        },

        /**
         * Derived: is the current data-wp-each item lit by this user?
         * Reads the lit-list from the candles namespace (seeded by PHP).
         */
        get isLit() {
            const ctx = getContext();
            const id  = ctx.item?.id;
            if ( ! id ) return false;
            const candlesState = store( 'shelter-donations/candles' ).state;
            return ( candlesState.candles || [] ).includes( id );
        },

        /**
         * Derived: human-readable candle label for the current item.
         */
        get candleLabel() {
            const ctx = getContext();
            const count = ctx.item?.candle_count ?? 0;
            if ( count === 0 ) return 'Light a candle';
            if ( count === 1 ) return '1 candle';
            return count + ' candles';
        },

        /**
         * Derived: aria label for the candle toggle button.
         */
        get candleAriaLabel() {
            const ctx  = getContext();
            const name = ctx.item?.honoree_name || '';
            const id   = ctx.item?.id;
            const lit  = id
                ? ( store( 'shelter-donations/candles' ).state.candles || [] ).includes( id )
                : false;
            return lit
                ? 'Remove candle for ' + name
                : 'Light a candle for ' + name;
        },
    },

    actions: {
        /**
         * Toggle candle on/off for the current data-wp-each item.
         * Optimistic update: UI changes immediately, server confirms.
         */
        *toggleCandle( event ) {
            event.preventDefault();
            event.stopPropagation();

            const ctx        = getContext();
            const item       = ctx.item;
            const memorialId = item?.id;
            if ( ! memorialId ) return;

            const candlesState = store( 'shelter-donations/candles' ).state;
            const wasLit       = ( candlesState.candles || [] ).includes( memorialId );

            const writeCount = ( delta ) => {
                if ( typeof item.candle_count === 'number' ) {
                    item.candle_count = Math.max( 0, item.candle_count + delta );
                }
            };

            // Optimistic update.
            if ( wasLit ) {
                candlesState.candles = ( candlesState.candles || [] ).filter(
                    function( id ) { return id !== memorialId; }
                );
                writeCount( -1 );
            } else {
                candlesState.candles = [ ...( candlesState.candles || [] ), memorialId ];
                writeCount( 1 );
            }

            // Server call.
            const apiUrl = ctx.candleApiUrl || '/wp-json/shelter-donations/v1/candles/toggle';

            try {
                const response = yield fetch( apiUrl, {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify( { memorial_id: memorialId } ),
                    credentials: 'same-origin',
                } );

                const result = yield response.json();

                if ( result.count !== undefined && typeof item.candle_count === 'number' ) {
                    item.candle_count = result.count;
                }
                if ( result.candles ) {
                    candlesState.candles = result.candles;
                }
            } catch ( error ) {
                // Rollback on failure.
                if ( wasLit ) {
                    candlesState.candles = [ ...( candlesState.candles || [] ), memorialId ];
                    writeCount( 1 );
                } else {
                    candlesState.candles = ( candlesState.candles || [] ).filter(
                        function( id ) { return id !== memorialId; }
                    );
                    writeCount( -1 );
                }
            }
        },

        /**
         * Handle filter <select> changes.
         *
         * Reads `name` from the element to derive the filter key, resets
         * page to 1, and navigates via the Interactivity router.
         */
        handleFilterChange: function* ( event ) {
            const ctx       = getContext();
            const filterKey = event.target.name.replace( 'memorial-', '' );

            ctx.filters = {
                ...ctx.filters,
                [ filterKey ]: event.target.value,
            };
            ctx.page = 1;

            yield* fetchAndRender( ctx );
        },

        /**
         * Submit search — reads the input value and navigates.
         *
         * Triggered by the search button click. Reads the input's
         * current value directly from the DOM (no reactive binding
         * needed), updates context, and navigates.
         */
        submitSearch: function* () {
            const ctx     = getContext();
            const { ref } = getElement();
            const region  = ref?.closest( '[data-wp-router-region]' );
            const input   = region?.querySelector( '.sd-search-input' );
            const value   = input?.value ?? '';

            ctx.filters = { ...ctx.filters, search: value };
            ctx.page    = 1;

            yield* fetchAndRender( ctx );
        },

        /**
         * Handle Enter key in the search input.
         *
         * Submits the search on Enter. Wrapped in withSyncEvent
         * to call preventDefault synchronously and prevent form
         * submission if the block is inside a <form>.
         */
        handleSearchKeydown: withSyncEvent( function* ( event ) {
            if ( event.key !== 'Enter' ) return;
            event.preventDefault();

            const ctx   = getContext();
            const value = event.target.value ?? '';

            ctx.filters = { ...ctx.filters, search: value };
            ctx.page    = 1;

            yield* fetchAndRender( ctx );
        } ),

        /**
         * Clear all active filters and navigate to the unfiltered URL.
         *
         * Also clears the search input directly since it no longer has
         * a data-wp-bind--value binding (removed to fix iOS composition).
         */
        clearFilters: function* () {
            const ctx    = getContext();
            ctx.filters  = { type: 'all', dedication: 'all', year: '', search: '' };
            ctx.page     = 1;

            // Clear the search input DOM element directly.
            const { ref } = getElement();
            const region  = ref?.closest( '[data-wp-router-region]' );
            const input   = region?.querySelector( '.sd-search-input' );
            if ( input ) input.value = '';

            yield* fetchAndRender( ctx );
        },

        /**
         * Handle pagination link clicks (paged mode).
         *
         * Reads the target page from the href to stay URL-consistent.
         * Wrapped in withSyncEvent() because we need event.preventDefault().
         */
        handlePagination: withSyncEvent( function* ( event ) {
            event.preventDefault();

            const { ref } = getElement();
            const href    = ref.getAttribute( 'href' );

            if ( ! href || ref.getAttribute( 'aria-disabled' ) === 'true' ) {
                return;
            }

            const url     = new URL( href, window.location.origin );
            const newPage = parseInt( url.searchParams.get( 'memorial-page' ) || '1', 10 );
            const ctx     = getContext();

            ctx.page = newPage;
            yield* fetchAndRender( ctx );
        } ),

        /**
         * Load More button (load-more mode).
         *
         * Increments page, fetches via the Abilities REST endpoint,
         * and appends items to the context array.
         */
        loadMore: function* () {
            const ctx = getContext();
            if ( ctx.isLoading || ctx.page >= ctx.totalPages ) return;

            ctx.page     += 1;
            ctx.isLoading = true;

            try {
                const filters = ctx.filters || {};
                const input   = {
                    page:     ctx.page,
                    per_page: ctx.config?.perPage || 12,
                };

                if ( filters.type && filters.type !== 'all' ) input.type = filters.type;
                if ( filters.dedication && filters.dedication !== 'all' ) input.dedication = filters.dedication;
                if ( filters.year )   input.year   = parseInt( filters.year, 10 );
                if ( filters.search ) input.search = filters.search;

                const result = yield fetchList( ctx, input );
                ctx.items = [ ...ctx.items, ...( result.items || [] ) ];

            } catch ( error ) {
                ctx.page -= 1; // Rollback on failure.
                console.error( 'Memorial Wall: Load more failed', error );
            } finally {
                ctx.isLoading = false;
            }
        },
    },

    callbacks: {
        /**
         * Client-side search highlighting.
         *
         * Bound via data-wp-watch on the grid container. Reads
         * context.filters.search and context.items to create reactive
         * dependencies on both the search term and the rendered cards.
         * After each change, walks the DOM and wraps matching text
         * in <mark> tags.
         *
         * Runs in a requestAnimationFrame to ensure the DOM has been
         * updated by data-wp-text before we manipulate innerHTML.
         */
        applyHighlights() {
            const ctx    = getContext();
            const search = ( ctx.filters?.search ?? '' ).trim();
            // Read items to create a reactive dep — when items change
            // (after navigation), this callback re-runs.
            const items  = ctx.items;

            const { ref } = getElement();
            if ( ! ref ) return;

            // Schedule after the current reactive flush so data-wp-text
            // has written its textContent before we read it.
            requestAnimationFrame( () => {
                // Highlightable elements — honoree, tribute, donor spans.
                const targets = ref.querySelectorAll(
                    '.sd-memorial-name, .sd-memorial-tribute, .sd-donor span'
                );

                if ( ! search ) {
                    // Clear any existing highlights.
                    for ( const el of targets ) {
                        const marks = el.querySelectorAll( 'mark.sd-search-highlight' );
                        if ( marks.length ) {
                            el.textContent = el.textContent;
                        }
                    }
                    return;
                }

                const safeSearch = search.replace( /[.*+?^${}()|[\]\\]/g, '\\$&' );
                const regex      = new RegExp( `(${ safeSearch })`, 'gi' );

                for ( const el of targets ) {
                    // Read textContent (safe, no HTML injection).
                    const text = el.textContent;
                    if ( ! text || ! regex.test( text ) ) continue;

                    // Reset lastIndex (regex with 'g' flag is stateful).
                    regex.lastIndex = 0;

                    // Build highlighted HTML from escaped text.
                    const escaped = text
                        .replace( /&/g, '&amp;' )
                        .replace( /</g, '&lt;' )
                        .replace( />/g, '&gt;' );

                    el.innerHTML = escaped.replace(
                        regex,
                        '<mark class="sd-search-highlight">$1</mark>'
                    );
                }
            } );
        },
    },
} );

// ─── Private helpers ──────────────────────────────────────────────────

/**
 * The REST nonce fetched to replace the page's once it has died, or '' when
 * WordPress gave none, so later requests go without it; null until then (#88).
 */
let freshRestNonce = null;

/**
 * Fetch a page of memorials from the Abilities REST endpoint.
 *
 * REST base + nonce come from the block context (server-provided in
 * render.php) rather than a wpApiSettings global, which isn't enqueued on
 * the frontend. The list ability is public, so the nonce only matters for
 * logged-in cookie auth.
 *
 * @param {Object} ctx   - The block context (for config.restRoot/restNonce).
 * @param {Object} input - Ability input (page, per_page, filters).
 * @return {Promise<Object>} The list ability output ({ items, total, ... }).
 */
async function fetchList( ctx, input ) {
    const restRoot  = ctx.config?.restRoot ?? '/wp-json/';
    const restNonce = null !== freshRestNonce ? freshRestNonce : ( ctx.config?.restNonce ?? '' );

    // shelter-memorials/list is a read-only ability, so the Abilities REST
    // run endpoint requires GET with input as `input[...]` query params
    // (POST/JSON-body is rejected with 405). The ability name keeps its
    // literal slash in the path — the route regex allows it.
    const params = new URLSearchParams();
    for ( const [ key, value ] of Object.entries( input ) ) {
        params.append( `input[${ key }]`, value );
    }

    const url  = `${ restRoot }wp-abilities/v1/abilities/shelter-memorials/list/run?${ params.toString() }`;
    const send = ( nonce ) => fetch( url, {
        method:      'GET',
        credentials: 'same-origin',
        headers:     nonce ? { 'X-WP-Nonce': nonce } : {},
    } );

    let response = await send( restNonce );

    // Only a logged-in visitor's page carries a nonce. One served from a
    // cache keeps it after it dies, a day later, and WordPress refuses the
    // request ("Cookie check failed"). Get a fresh nonce from WordPress,
    // which answers only a logged-in visitor, or else read as any visitor
    // does (#88). Kept here rather than imported from utils.js: the store
    // modules load without a version, so an updated file can meet an
    // older cached one, and a missing export would stop the whole store.
    if ( restNonce && 403 === response.status ) {
        const refused = await response.clone().json().catch( () => ( {} ) );
        if ( 'rest_cookie_invalid_nonce' === refused.code ) {
            const ajaxUrl = new URL( getConfig( 'shelterkit-donations' )?.ajaxUrl || '/wp-admin/admin-ajax.php', window.location.href );
            ajaxUrl.searchParams.set( 'action', 'rest-nonce' );
            const fresh = await fetch( ajaxUrl, { credentials: 'same-origin', cache: 'no-store' } )
                .then( ( r ) => ( r.ok ? r.text() : '' ) )
                .catch( () => '' );
            freshRestNonce = /^[a-f0-9]{10}$/.test( fresh.trim() ) ? fresh.trim() : '';
            response = await send( freshRestNonce );
        }
    }

    if ( ! response.ok ) throw new Error( `HTTP ${ response.status }` );

    const data = await response.json();
    // The Abilities REST endpoint returns the callback's output directly,
    // or wrapped in an 'output' key.
    return data.output ?? data;
}

/**
 * Build a URL with current filter parameters.
 *
 * Derives from the current window.location (not a stored baseUrl) so that
 * non-memorial query params added by other blocks or plugins are preserved.
 * Then strips only the memorial-* params and re-adds the current values.
 *
 * @param {Object} ctx  - The block context.
 * @param {number} page - Target page number.
 * @return {string} Absolute URL.
 */
function buildFilterUrl( ctx, page = 1 ) {
    const url = new URL( window.location.href );

    // Strip all memorial-specific params (we'll re-add what's needed).
    url.searchParams.delete( 'memorial-page' );
    url.searchParams.delete( 'memorial-type' );
    url.searchParams.delete( 'memorial-dedication' );
    url.searchParams.delete( 'memorial-year' );
    url.searchParams.delete( 'memorial-search' );

    if ( page > 1 ) {
        url.searchParams.set( 'memorial-page', page );
    }

    const f = ctx.filters ?? {};
    if ( f.type && f.type !== 'all' ) {
        url.searchParams.set( 'memorial-type', f.type );
    }
    if ( f.dedication && f.dedication !== 'all' ) {
        url.searchParams.set( 'memorial-dedication', f.dedication );
    }
    if ( f.year ) {
        url.searchParams.set( 'memorial-year', f.year );
    }
    if ( f.search ) {
        url.searchParams.set( 'memorial-search', f.search );
    }

    return url.toString();
}

/**
 * Apply the current filters/page by fetching results and replacing the
 * grid, then sync the URL.
 *
 * Replaces the previous Interactivity-Router navigation. The router's
 * navigate() resolves around when the region signal is swapped, which
 * decoupled the loading indicator from the actual request — the dim
 * could clear a beat before the new results painted. Fetching here (the
 * same Abilities REST path "Load More" already uses) lets isLoading
 * bracket the real request precisely: it stays true for the whole fetch
 * and clears in the same render that shows the new items.
 *
 * A monotonic counter guards against races: if a newer apply starts
 * while this one is in flight, this one neither writes results nor
 * clears isLoading (the newer one owns both).
 *
 * @param {Object} ctx - The block context.
 */
function* fetchAndRender( ctx ) {
    const myNavId = ++navCounter;
    ctx.isLoading = true;

    const newUrl = buildFilterUrl( ctx, ctx.page );

    try {
        const filters = ctx.filters || {};
        const input   = {
            page:     ctx.page,
            per_page: ctx.config?.perPage || 12,
        };

        if ( filters.type && filters.type !== 'all' ) input.type = filters.type;
        if ( filters.dedication && filters.dedication !== 'all' ) input.dedication = filters.dedication;
        if ( filters.year )   input.year   = parseInt( filters.year, 10 );
        if ( filters.search ) input.search = filters.search;

        const result = yield fetchList( ctx, input );

        // A newer apply superseded this one — drop the stale result.
        if ( navCounter !== myNavId ) return;

        ctx.items      = result.items || [];
        ctx.total      = result.total ?? 0;
        ctx.totalPages = result.total_pages ?? 0;
        ctx.page       = result.page ?? ctx.page;

        // Keep the URL bookmarkable/shareable without a full navigation.
        window.history.pushState( {}, '', newUrl );

        const region = document.querySelector(
            `[data-wp-router-region="${ ctx.archiveId }"]`
        );
        if ( region ) {
            region.scrollIntoView( { behavior: 'smooth', block: 'start' } );
        }
    } catch ( error ) {
        console.error( 'Memorial Wall: filter failed, falling back', error );
        // Hard navigation as a last resort so the user still gets results.
        window.location.href = newUrl;
        return;
    } finally {
        if ( navCounter === myNavId ) {
            ctx.isLoading = false;
        }
    }
}

// Filtering now syncs the URL via history.pushState (instead of the
// Interactivity Router). On a back/forward, reload so the server re-renders
// the wall from the memorial-* query args — keeping the visible filters in
// sync with the URL. Scoped to pages where this module loads (i.e. pages
// with a Memorial Wall block).
window.addEventListener( 'popstate', () => {
    window.location.reload();
} );


export { state, actions };
