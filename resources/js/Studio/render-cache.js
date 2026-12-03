import { config } from 'fabric';

export function configureStudioRenderCache() {
    // Keep a 2160 × 3840 cache at 2×, including Fabric's antialiasing margin.
    config.configure({ perfLimitSizeTotal: 9 * 1024 * 1024, maxCacheSideLimit: 4096 });
}
