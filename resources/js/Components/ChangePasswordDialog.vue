<script setup>
import { ref, watch } from 'vue';
import { useForm, usePage } from '@inertiajs/vue3';
import InfoTip from './InfoTip.vue';

const props = defineProps({
    modelValue: { type: Boolean, required: true },
});

const emit = defineEmits(['update:modelValue']);

const page = usePage();

const form = useForm({ current_password: '', password: '', password_confirmation: '' });

const isPasswordVisible = ref(false);

/** Each time the window opens it starts empty, so a half-typed password is never left behind. */
watch(
    () => props.modelValue,
    (isOpen) => {
        if (isOpen) {
            form.reset();
            form.clearErrors();
            isPasswordVisible.value = false;
        }
    },
);

function submit() {
    form.put(page.props.app_urls.account_password, {
        preserveScroll: true,
        preserveState: true,
        onSuccess: () => emit('update:modelValue', false),
    });
}
</script>

<template>
    <q-dialog :model-value="modelValue" persistent @update:model-value="emit('update:modelValue', $event)">
        <q-card class="password-dialog">
            <q-form @submit.prevent="submit">
                <q-card-section class="password-dialog__head">
                    <div class="password-dialog__title">Ganti password</div>
                    <InfoTip>Setelah diganti, perangkat lain yang sedang masuk dengan akun ini akan keluar sendiri dan harus masuk lagi dengan password baru.</InfoTip>
                </q-card-section>

                <q-card-section class="password-dialog__fields">
                    <q-input
                        v-model="form.current_password"
                        :type="isPasswordVisible ? 'text' : 'password'"
                        outlined
                        label="Password saat ini"
                        autocomplete="current-password"
                        autofocus
                        :error="!!form.errors.current_password"
                        :error-message="form.errors.current_password"
                    />
                    <q-input
                        v-model="form.password"
                        :type="isPasswordVisible ? 'text' : 'password'"
                        outlined
                        label="Password baru"
                        autocomplete="new-password"
                        :error="!!form.errors.password"
                        :error-message="form.errors.password"
                    />
                    <q-input
                        v-model="form.password_confirmation"
                        :type="isPasswordVisible ? 'text' : 'password'"
                        outlined
                        label="Ulangi password baru"
                        autocomplete="new-password"
                    >
                        <template #append>
                            <q-icon :name="isPasswordVisible ? 'visibility_off' : 'visibility'" class="cursor-pointer" @click="isPasswordVisible = !isPasswordVisible">
                                <q-tooltip>{{ isPasswordVisible ? 'Sembunyikan' : 'Tampilkan' }}</q-tooltip>
                            </q-icon>
                        </template>
                    </q-input>
                </q-card-section>

                <q-card-actions align="right">
                    <q-btn flat no-caps label="Batal" v-close-popup />
                    <q-btn type="submit" color="primary" unelevated no-caps label="Simpan" :loading="form.processing" />
                </q-card-actions>
            </q-form>
        </q-card>
    </q-dialog>
</template>

<style scoped>
.password-dialog {
    width: 400px;
    max-width: 94vw;
}

.password-dialog__head {
    display: flex;
    gap: 6px;
    align-items: center;
}

.password-dialog__title {
    font-size: 17px;
    font-weight: 700;
}

.password-dialog__fields {
    display: flex;
    flex-direction: column;
    gap: 8px;
}
</style>
