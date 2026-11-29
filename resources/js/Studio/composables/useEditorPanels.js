import { ref } from 'vue';
import { useTabs } from '../../Composables/useTabs.js';

export function useEditorPanels() {
    const panel = ref('layers');
    const leftPanel = ref('elements');
    return { panel, leftPanel, leftTabs: useTabs(leftPanel), rightTabs: useTabs(panel) };
}
