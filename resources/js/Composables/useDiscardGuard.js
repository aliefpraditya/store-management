import { useQuasar } from 'quasar';

/**
 * The way out of a dialog that holds something typed: closing it while it is still clean just closes it, closing it with
 * something typed asks first, so a stray click or key never throws a long entry away. Pair it with `:persistent="isDirty"`
 * on the q-dialog (so the backdrop and Escape leave a dirty dialog alone) and with a {@see DialogCloseButton}.
 *
 * @param {import('vue').Ref<boolean>|import('vue').ComputedRef<boolean>} isDirty whether the dialog holds something that would be lost
 * @param {() => void} close closes the dialog
 * @returns {{requestClose: () => void}}
 */
export function useDiscardGuard(isDirty, close) {
    const $q = useQuasar();

    function requestClose() {
        if (!isDirty.value) {
            close();

            return;
        }

        $q.dialog({
            title: 'Buang isian?',
            message: 'Isian yang belum disimpan akan hilang.',
            cancel: { label: 'Kembali', flat: true, noCaps: true },
            ok: { label: 'Buang', color: 'negative', unelevated: true, noCaps: true },
            persistent: true,
        }).onOk(close);
    }

    return { requestClose };
}
