# Hooks React

Hooks React : **`useState`**, **`useEffect`**, **`useMemo`**, **`useCallback`**, hooks personnalisés
(custom hooks). Fiche technique React 18/19, exemples de code complets.

## useState : état local

`const [state, setState] = useState(initialValue)`. `setState` accepte une valeur ou une fonction
`(prev) => next`. Les mises à jour sont asynchrones et regroupées (batching). Ne jamais muter
l'état directement : produire un nouvel objet/tableau immuable.

```tsx
import { useState } from 'react';

export function Counter(): JSX.Element {
  const [count, setCount] = useState<number>(0);
  const [user, setUser] = useState<{ name: string; age: number }>({ name: 'Ada', age: 36 });

  return (
    <div>
      <p>Compteur : {count}</p>
      <button onClick={() => setCount((c) => c + 1)}>+1</button>
      <button onClick={() => setCount(0)}>Reset</button>

      {/* mise à jour immuable d'un objet */}
      <button onClick={() => setUser((u) => ({ ...u, age: u.age + 1 }))}>
        Anniversaire de {user.name}
      </button>
      <p>{user.name} a {user.age} ans</p>
    </div>
  );
}
```

## useEffect : effets de bord & synchronisation

`useEffect(fn, deps)`. `fn` s'exécute après le rendu. Le `return` renvoie une fonction de
nettoyage (cleanup) exécutée avant le prochain effet et au démontage. Tableau de dépendances :
`[]` = une seule fois (montage) ; `[a, b]` = re-exécute quand `a`/`b` changent ; omis = après
chaque rendu.

```tsx
import { useEffect, useState } from 'react';

export function UserProfile({ userId }: { userId: number }): JSX.Element {
  const [user, setUser] = useState<{ name: string } | null>(null);
  const [loading, setLoading] = useState<boolean>(true);

  useEffect(() => {
    const controller = new AbortController();   // annulation pour éviter les races
    let active = true;

    async function load(): Promise<void> {
      setLoading(true);
      try {
        const res = await fetch(`/api/users/${userId}`, { signal: controller.signal });
        const data = await res.json();
        if (active) setUser(data);
      } catch (err) {
        if ((err as Error).name !== 'AbortError' && active) setUser(null);
      } finally {
        if (active) setLoading(false);
      }
    }

    load();

    return () => {              // cleanup : annuler la requête + ignorer les résultats tardifs
      active = false;
      controller.abort();
    };
  }, [userId]);                 // re-charge quand userId change

  if (loading) return <p>Chargement…</p>;
  return <p>{user?.name ?? 'Introuvable'}</p>;
}

// Abonnement avec cleanup
useEffect(() => {
  const onResize = (): void => { /* … */ };
  window.addEventListener('resize', onResize);
  return () => window.removeEventListener('resize', onResize);   // désabonner
}, []);
```

## useMemo : mémoriser une valeur calculée

`useMemo(() => compute(a, b), [a, b])`. Recalcule seulement si une dépendance change. À utiliser
pour les calculs coûteux ou pour stabiliser une référence passée à un enfant mémoïsé. Ne pas
s'en servir comme garantie sémantique. `useMemo` ≠ `useCallback` : `useMemo` mémorise une **valeur**,
`useCallback` mémorise une **fonction**.

```tsx
import { useMemo, useState } from 'react';

export function FilteredList({ items }: { items: string[] }): JSX.Element {
  const [query, setQuery] = useState<string>('');

  const filtered = useMemo(() => {
    // tri + filtrage coûteux recalculés seulement si items ou query changent
    return items
      .filter((x) => x.toLowerCase().includes(query.toLowerCase()))
      .sort((a, b) => a.localeCompare(b));
  }, [items, query]);

  return (
    <>
      <input value={query} onChange={(e) => setQuery(e.target.value)} />
      <ul>{filtered.map((x) => <li key={x}>{x}</li>)}</ul>
    </>
  );
}
```

## useCallback : mémoriser une fonction stable

`useCallback(fn, deps)`. Renvoie une référence de fonction stable tant que les dépendances ne
changent pas. Utile pour ne pas casser la mémoïsation d'un enfant (`React.memo`) ou pour stabiliser
une dépendance d'un autre `useEffect`. Équivalent : `useCallback(fn, deps)` ≡ `useMemo(() => fn, deps)`.

```tsx
import { useCallback, useState, memo } from 'react';

const Child = memo(function Child({ onSelect }: { onSelect: (id: number) => void }): JSX.Element {
  return <button onClick={() => onSelect(1)}>Choisir</button>;
});

export function Parent(): JSX.Element {
  const [count, setCount] = useState<number>(0);

  // référence stable : Child ne re-rend pas quand count change
  const handleSelect = useCallback((id: number): void => {
    console.log('sélection', id);
  }, []);                       // pas de dépendance → jamais recréé

  return (
    <>
      <button onClick={() => setCount((c) => c + 1)}>count {count}</button>
      <Child onSelect={handleSelect} />
    </>
  );
}
```

## Hooks personnalisés (custom hooks)

Un custom hook est une fonction `useXxx` qui compose d'autres hooks pour réutiliser de la logique
d'état/effets. Il ne rend rien ; il retourne des valeurs/fonctions.

### useFetch complet

```tsx
import { useCallback, useEffect, useRef, useState } from 'react';

interface UseFetchResult<T> {
  data: T | null;
  error: Error | null;
  loading: boolean;
  refetch: () => void;
}

export function useFetch<T>(url: string): UseFetchResult<T> {
  const [data, setData] = useState<T | null>(null);
  const [error, setError] = useState<Error | null>(null);
  const [loading, setLoading] = useState<boolean>(true);
  const [tick, setTick] = useState<number>(0);
  const cache = useRef<Map<string, T>>(new Map());

  const refetch = useCallback((): void => setTick((t) => t + 1), []);

  useEffect(() => {
    const controller = new AbortController();
    let active = true;

    if (cache.current.has(url)) {
      setData(cache.current.get(url) as T);
      setLoading(false);
    } else {
      setLoading(true);
    }

    fetch(url, { signal: controller.signal })
      .then((res) => { if (!res.ok) throw new Error(`HTTP ${res.status}`); return res.json(); })
      .then((json: T) => {
        if (!active) return;
        cache.current.set(url, json);
        setData(json);
        setError(null);
      })
      .catch((err: Error) => { if (active && err.name !== 'AbortError') setError(err); })
      .finally(() => { if (active) setLoading(false); });

    return () => { active = false; controller.abort(); };
  }, [url, tick]);

  return { data, error, loading, refetch };
}
```

### useDebounce complet

```tsx
import { useEffect, useState } from 'react';

export function useDebounce<T>(value: T, delayMs = 300): T {
  const [debounced, setDebounced] = useState<T>(value);

  useEffect(() => {
    const id = setTimeout(() => setDebounced(value), delayMs);
    return () => clearTimeout(id);     // annule le timer précédent
  }, [value, delayMs]);

  return debounced;
}
```

### useLocalStorage complet

```tsx
import { useState } from 'react';

export function useLocalStorage<T>(key: string, initialValue: T): [T, (v: T | ((p: T) => T)) => void] {
  const [stored, setStored] = useState<T>(() => {
    try {
      const raw = window.localStorage.getItem(key);
      return raw !== null ? (JSON.parse(raw) as T) : initialValue;
    } catch {
      return initialValue;
    }
  });

  const setValue = (value: T | ((p: T) => T)): void => {
    setStored((prev) => {
      const next = value instanceof Function ? value(prev) : value;
      try { window.localStorage.setItem(key, JSON.stringify(next)); } catch { /* quota */ }
      return next;
    });
  };

  return [stored, setValue];
}
```

## useRef : valeur mutable sans re-render & accès au DOM

```tsx
import { useRef, useEffect } from 'react';

export function FocusInput(): JSX.Element {
  const inputRef = useRef<HTMLInputElement>(null);
  const renderCount = useRef<number>(0);
  renderCount.current += 1;                 // mutation sans déclencher de re-render

  useEffect(() => { inputRef.current?.focus(); }, []);

  return <input ref={inputRef} placeholder={`rendus: ${renderCount.current}`} />;
}
```

## useContext : partager de l'état sans prop-drilling

```tsx
import { createContext, useContext, useState } from 'react';

interface ThemeCtx { theme: 'light' | 'dark'; toggle: () => void }
const ThemeContext = createContext<ThemeCtx | null>(null);

export function ThemeProvider({ children }: { children: React.ReactNode }): JSX.Element {
  const [theme, setTheme] = useState<'light' | 'dark'>('dark');
  const toggle = (): void => setTheme((t) => (t === 'dark' ? 'light' : 'dark'));
  return <ThemeContext.Provider value={{ theme, toggle }}>{children}</ThemeContext.Provider>;
}

export function useTheme(): ThemeCtx {
  const ctx = useContext(ThemeContext);
  if (ctx === null) throw new Error('useTheme doit être utilisé dans un ThemeProvider');
  return ctx;
}
```

## Règles des hooks (à respecter)

1. Appeler les hooks **uniquement au niveau supérieur** du composant ou d'un autre hook.
2. **Jamais** dans des conditions, boucles, `try/catch`, ou fonctions imbriquées/callbacks.
3. Ne les appeler que depuis des **fonctions React** (composants `useXxx`/PascalCase ou custom hooks).
4. Dépendances **complètes** et **stables** dans `useEffect`/`useMemo`/`useCallback`.
5. Ne pas muter l'état ni les `ref` pendant le rendu.
