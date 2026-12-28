import type { Boot } from './types';

declare global {
	interface Window {
		uxStudioSeoEditor?: Boot;
	}
}

export const boot = (): Boot => window.uxStudioSeoEditor as Boot;
