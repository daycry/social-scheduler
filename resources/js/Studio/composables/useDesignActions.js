import { ref } from 'vue';
import { router } from '@inertiajs/vue3';
import { useConfirm } from '../../Composables/useConfirm.js';
import { workflowError, workflowRequest } from '../../Composables/useWorkflow.js';
import { studioRequest } from '../api.js';

/** Acciones de la tarjeta de un diseño o plantilla propios. */
export function useDesignActions({ error, busy }) {
    const ask = useConfirm();
    const instanceOpen = ref(false);
    const instanceTemplate = ref(null);
    const moving = ref(null);
    const moveOpen = ref(false);
    const moveTarget = ref('');

    async function run(action) {
        if (busy.value) return;
        busy.value = true;
        error.value = '';
        try {
            await action();
        } catch (failure) {
            error.value = failure.message;
        } finally {
            busy.value = false;
        }
    }

    async function archive(design) {
        if (busy.value) return;
        const confirmed = await ask({
            title: 'Mover a papelera',
            message: `¿Mover ${design.is_template ? 'la plantilla' : 'el diseño'} «${design.name}» a la papelera? Podrás ${design.is_template ? 'restaurarla' : 'restaurarlo'} después.`,
            confirmLabel: 'Mover a papelera',
        });
        if (!confirmed) return;
        await run(async () => {
            await studioRequest('DELETE', route('studio.designs.destroy', design.id));
            router.reload({ only: ['designs'] });
        });
    }

    async function releaseTemplate(design) {
        if (busy.value) return;
        const confirmed = await ask({
            title: 'Dejar de ser plantilla',
            message: `«${design.name}» saldrá de «Tus plantillas» y seguirá en «Mis diseños» con todo su contenido.`,
            confirmLabel: 'Dejar de ser plantilla',
        });
        if (!confirmed) return;
        await run(async () => {
            await studioRequest('DELETE', route('studio.designs.template.destroy', design.id));
            router.reload({ only: ['designs'] });
        });
    }

    const restore = (design) =>
        run(async () => {
            await studioRequest('POST', route('studio.designs.restore', design.id));
            router.reload({ only: ['designs'] });
        });

    async function removeForever(design) {
        if (busy.value) return;
        const confirmed = await ask({
            title: 'Eliminar para siempre',
            message: `«${design.name}» se eliminará con su historial de versiones, comentarios, enlaces, accesos compartidos y descargas, y se cancelarán sus exportaciones en curso. Las personas invitadas pierden también el acceso a las copias que hicieron de él, que siguen siendo tuyas. Se conservan los archivos de Recursos, las publicaciones y los lotes creados con él. No se puede deshacer.`,
            confirmLabel: 'Eliminar para siempre',
        });
        if (!confirmed) return;
        await run(async () => {
            await studioRequest('DELETE', route('studio.designs.force-destroy', design.id));
            router.reload({ only: ['designs'] });
        });
    }

    const duplicate = (design) =>
        run(async () => {
            const result = await studioRequest('POST', route('studio.designs.duplicate', design.id), {
                name: `${design.name} — copia`,
            });
            router.visit(route('studio.designs.edit', result.design.id));
        });

    const requestApproval = (design) =>
        run(async () => {
            const result = await workflowRequest('POST', route('workflow.design-approval.request', design.id));
            if (result.ok) router.visit(route('approvals.index'));
            else error.value = workflowError(result);
        });

    const useTemplate = (design) =>
        run(async () => {
            const result = await studioRequest('GET', route('studio.designs.show', design.id));
            instanceTemplate.value = result.design;
            instanceOpen.value = true;
        });

    const instantiateTemplate = (payload) =>
        run(async () => {
            const result = await studioRequest(
                'POST',
                route('studio.designs.instantiate', instanceTemplate.value.id),
                payload,
            );
            instanceOpen.value = false;
            router.visit(route('studio.designs.edit', result.design.id));
        });

    function askMove(design) {
        moving.value = design;
        moveTarget.value = design.folder_id ?? '';
        error.value = '';
        moveOpen.value = true;
    }

    const moveDesign = () =>
        run(async () => {
            await studioRequest('PATCH', route('studio.designs.move', moving.value.id), {
                folder_id: moveTarget.value || null,
            });
            moveOpen.value = false;
            router.reload({ only: ['designs', 'folders'] });
        });

    return {
        instanceOpen,
        instanceTemplate,
        moving,
        moveOpen,
        moveTarget,
        archive,
        releaseTemplate,
        restore,
        removeForever,
        duplicate,
        requestApproval,
        useTemplate,
        instantiateTemplate,
        askMove,
        moveDesign,
    };
}
