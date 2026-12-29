import { useQuasar } from 'quasar';
import { stockTextOf } from './catalogItem';
import { formatRupiah } from './useMoneyFormat';

/**
 * @param {object} cart what {@see useCart} gives
 * @param {() => string} productsUrl
 */
export function useCartRefresh(cart, productsUrl) {
    const $q = useQuasar();

    /**
     * The cart survives a refresh in the browser, with the prices and stock it had then. They are fetched again, so the
     * total on the screen is the one the server will charge; what changed is told to the cashier.
     *
     * @param {{isStockReported?: boolean}} [options] `isStockReported` also tells which items' stock moved, for a sale the server
     *   refused: someone else may have sold the shelf empty meanwhile. Not told on a plain reload, where stock always moves a little.
     */
    async function refreshCart({ isStockReported = false } = {}) {
        try {
            const { changed, removed, restocked } = await cart.refresh(async (unitIds, isForTinting) => {
                const unitsQuery = unitIds.map((unitId) => `units[]=${unitId}`).join('&');
                const response = await fetch(`${productsUrl()}?${unitsQuery}${isForTinting ? '&for=tinting' : ''}`, { headers: { Accept: 'application/json' }, credentials: 'same-origin' });

                if (!response.ok) {
                    throw new Error('Cart lookup failed');
                }

                return (await response.json()).data;
            });

            if (removed.length > 0) {
                $q.notify({ type: 'warning', position: 'top', message: `${removed.map((line) => line.product.name).join(', ')} tidak bisa dijual lagi, dihapus dari keranjang.` });
            }

            if (isStockReported && restocked.length > 0) {
                $q.notify({ type: 'warning', position: 'top', message: `Stok berubah: ${restocked.map((line) => `${line.product.name} sekarang ${stockTextOf(line)}`).join(', ')}. Periksa lagi sebelum bayar.` });
            }

            if (changed.length > 0) {
                $q.notify({
                    type: 'warning',
                    position: 'top',
                    message: `Harga berubah: ${changed.map(({ line, priceBefore }) => `${line.product.name} ${formatRupiah(priceBefore)} → ${formatRupiah(cart.priceOf(line))}`).join(', ')}.`,
                });
            }
        } catch {
            // The server prices the sale again anyway; a failed refresh only leaves the screen's figures as they were.
        }
    }

    return refreshCart;
}
