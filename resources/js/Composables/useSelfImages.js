import { reactive } from 'vue';
import axios from 'axios';

/**
 * Agents' self-images as the UI knows them.
 *
 * The page props carry each preset's self-image as of page load; the agent
 * status (polled every 2–5 s) carries the current preset's, so when the
 * agent chooses a new one it shows up without a reload. `live` holds what
 * the polls (or an admin removal) said since, keyed by preset id — null
 * included, which means "none now".
 */
export function useSelfImages({ availablePresets, currentPreset }) {
    const live = reactive({});

    function imageFor(presetId) {
        if (presetId == null) return null;
        if (Object.prototype.hasOwnProperty.call(live, presetId)) return live[presetId];
        const fromList = (availablePresets() || []).find(p => p.id === presetId);
        if (fromList) return fromList.self_image ?? null;
        const cur = currentPreset();
        return cur && cur.id === presetId ? (cur.self_image ?? null) : null;
    }

    /** From an agent-status payload of that preset. */
    function applyStatus(presetId, status) {
        if (presetId == null || !status || !('self_image' in status)) return;
        const next = status.self_image ?? null;
        const prev = imageFor(presetId);
        if ((prev?.id ?? null) !== (next?.id ?? null) || prev?.caption !== next?.caption) {
            live[presetId] = next;
        }
    }

    /** Admin: take the current one down. */
    async function remove(presetId) {
        await axios.delete(route('chat.self-image.destroy', { presetId }));
        live[presetId] = null;
    }

    return { imageFor, applyStatus, remove };
}
