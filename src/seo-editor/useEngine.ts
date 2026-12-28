import { useSyncExternalStore } from 'react';
import type { Engine, State } from './engine';

export const useEngine = ( engine: Engine ): State => useSyncExternalStore( engine.subscribe, engine.get );
