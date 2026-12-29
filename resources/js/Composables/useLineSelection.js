import { nextTick, ref, watch } from 'vue';

/**
 * The cart line the keyboard stands on: walking the lines from the search box, changing the highlighted one and the keys
 * inside its quantity and unit fields.
 *
 * @param {object} options
 * @param {object} options.cart what {@see useCart} gives
 * @param {import('vue').Ref} options.searchInput the search box, which holds the focus while lines are walked
 * @param {import('vue').Ref<string>} options.searchTerm
 * @param {(line: object) => void} options.openTintingFor
 */
export function useLineSelection({ cart, searchInput, searchTerm, openTintingFor }) {
    /** The cart line the arrow keys stand on while the search box is empty. */
    const selectedLineKey = ref(null);

    /** Whether Tab walks through the cart lines, with the focus still in the search box (so a scan or a typed letter ends it). */
    const isBrowsingLines = ref(false);

    watch(searchTerm, (term) => {
        if (term !== '') {
            isBrowsingLines.value = false;
        }
    });

    function scrollSelectedLineIntoView() {
        nextTick(() => document.querySelector('.line--selected')?.scrollIntoView({ block: 'nearest' }));
    }

    /** Arrow up and down stop at the first and last line, unlike Tab, which goes back to the search box there. */
    function moveLineSelection(step) {
        const lines = cart.lines.value;

        if (lines.length === 0) {
            return;
        }

        const currentIndex = lines.findIndex((line) => line.key === selectedLineKey.value);
        const nextIndex = currentIndex === -1 ? (step > 0 ? 0 : lines.length - 1) : Math.min(Math.max(currentIndex + step, 0), lines.length - 1);

        selectedLineKey.value = lines[nextIndex].key;
        isBrowsingLines.value = true;
        scrollSelectedLineIntoView();
    }

    /** Whether a line is pointed at (the one just added, or the last one worked on) and still in the cart. */
    const isSelectedLineInCart = () => cart.lines.value.some((line) => line.key === selectedLineKey.value);

    /** Shift+Tab, or Tab with no line pointed at, starts walking the lines: from the line pointed at, else the first, or the last with Shift. */
    function enterLines(isBackward) {
        const lines = cart.lines.value;

        if (lines.length === 0) {
            return;
        }

        if (!isSelectedLineInCart()) {
            selectedLineKey.value = (isBackward ? lines[lines.length - 1] : lines[0]).key;
        }

        isBrowsingLines.value = true;
        scrollSelectedLineIntoView();
    }

    /** Letting go of the lines drops the highlight, so the next Tab starts over from the top. */
    function leaveLines() {
        isBrowsingLines.value = false;
        selectedLineKey.value = null;
    }

    /** Tab and Shift+Tab step through the lines; past the first or the last they go back to the search box. */
    function stepLines(step) {
        const lines = cart.lines.value;
        const nextIndex = lines.findIndex((line) => line.key === selectedLineKey.value) + step;

        if (nextIndex < 0 || nextIndex >= lines.length) {
            leaveLines();

            return;
        }

        selectedLineKey.value = lines[nextIndex].key;
        scrollSelectedLineIntoView();
    }

    /** Arrow left and right move the line to the unit before or after its own, stopping at the first and last. */
    function moveLineUnit(line, step) {
        const units = line.product.units;
        const nextIndex = Math.min(Math.max(units.findIndex((unit) => unit.id === line.unitId) + step, 0), units.length - 1);

        line.unitId = units[nextIndex].id;
    }

    /**
     * + and - change the quantity of the highlighted line by one, left and right its unit; Delete takes it out. Only while the
     * lines are being browsed, since a line that is not shown as highlighted must not be the one a key acts on.
     */
    function changeSelectedLine(event) {
        const line = cart.lines.value.find((candidate) => candidate.key === selectedLineKey.value);

        if (!line) {
            return false;
        }

        // A tinted paint is sold by the can: + and - change the cans, but it has no other unit to move to, and what a can holds is
        // changed in the tinting window.
        if (cart.isTinted(line) && (event.key === 'ArrowLeft' || event.key === 'ArrowRight')) {
            return false;
        }

        if (event.key === '+' || event.key === '=') {
            line.quantity = cart.quantityOf(line) + 1;
        } else if (event.key === '-') {
            line.quantity = Math.max(1, cart.quantityOf(line) - 1);
        } else if (event.key === 'ArrowLeft' || event.key === 'ArrowRight') {
            moveLineUnit(line, event.key === 'ArrowRight' ? 1 : -1);
        } else if (event.key === 'Delete') {
            const index = cart.lines.value.indexOf(line);

            cart.remove(line);
            selectedLineKey.value = cart.lines.value[Math.min(index, cart.lines.value.length - 1)]?.key ?? null;
        } else {
            return false;
        }

        event.preventDefault();

        return true;
    }

    /** The quantity and unit fields of the highlighted line (the markup only has them on the line that is `.line--selected`). */
    const selectedLineField = (selector) => document.querySelector(`.line--selected ${selector}`);

    /** Enter on a highlighted line: the keyboard goes into its quantity, selected so a typed number replaces it. */
    function editSelectedLineQuantity() {
        const quantityInput = selectedLineField('.line__quantity input');

        quantityInput?.focus();
        quantityInput?.select();
    }

    /**
     * Shift+Enter on a highlighted tinted line opens its mix in the tinting window.
     * @returns {boolean} whether the highlighted line is a tinted paint (and its window was opened)
     */
    function editSelectedTintedLine() {
        const line = cart.lines.value.find((candidate) => candidate.key === selectedLineKey.value);

        if (!line || !cart.isTinted(line)) {
            return false;
        }

        openTintingFor(line);

        return true;
    }

    function focusSelectedLineUnit() {
        selectedLineField('.line__unit [role="combobox"]')?.focus();
    }

    /** Back out of a line's fields to the highlighted line itself (the search box holds the focus while lines are walked). */
    function returnToLines() {
        isBrowsingLines.value = true;
        searchInput.value?.focus();
    }

    /** Done with a line: the keyboard goes back to the search box for the next item. */
    function returnToSearch() {
        isBrowsingLines.value = false;
        searchInput.value?.focus();
    }

    const handledLineFieldKeys = new WeakSet();

    /**
     * The keys inside a line's quantity or unit. Enter finishes (search box), Escape backs out to the highlighted line, Tab goes
     * quantity → unit → line and Shift+Tab the way back, left and right change the unit. An open unit list handles its own keys.
     * A q-select hands this listener the same key twice (its own emit and the one on its field), so each key is handled once.
     * @param {KeyboardEvent} event
     * @param {object} line
     * @param {'quantity'|'unit'} field the field the keyboard is in
     */
    function onLineFieldKeydown(event, line, field) {
        if (handledLineFieldKeys.has(event) || event.target.getAttribute('aria-expanded') === 'true') {
            return;
        }

        handledLineFieldKeys.add(event);

        const isInUnit = field === 'unit';

        if (event.key === 'Enter' && event.shiftKey && cart.isTinted(line)) {
            event.preventDefault();
            openTintingFor(line);
        } else if (event.key === 'Enter') {
            event.preventDefault();
            returnToSearch();
        } else if (event.key === 'Escape') {
            event.preventDefault();
            returnToLines();
        } else if (event.key === 'Tab') {
            event.preventDefault();

            if (!event.shiftKey && !isInUnit && !cart.isTinted(line)) {
                focusSelectedLineUnit();
            } else if (event.shiftKey && isInUnit) {
                editSelectedLineQuantity();
            } else {
                returnToLines();
            }
        } else if (isInUnit && (event.key === 'ArrowLeft' || event.key === 'ArrowRight')) {
            event.preventDefault();
            moveLineUnit(line, event.key === 'ArrowRight' ? 1 : -1);
        }
    }

    /** Points at the cart line that was just added or grown, so after a scan the cashier sees which line it was and by how much. */
    function showAddedLine(line) {
        selectedLineKey.value = line.key;
        isBrowsingLines.value = false;
        scrollSelectedLineIntoView();
    }

    return {
        selectedLineKey,
        isBrowsingLines,
        isSelectedLineInCart,
        scrollSelectedLineIntoView,
        moveLineSelection,
        enterLines,
        leaveLines,
        stepLines,
        changeSelectedLine,
        editSelectedLineQuantity,
        editSelectedTintedLine,
        returnToSearch,
        onLineFieldKeydown,
        showAddedLine,
    };
}
