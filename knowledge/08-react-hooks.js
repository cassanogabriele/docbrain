// Hooks React — exemples complets JSX/TSX. React 18/19.
// Règles : appels au niveau supérieur uniquement, jamais dans conditions/boucles.

import { useState, useEffect, useMemo, useCallback, useRef, memo } from 'react';

// useState : état local immuable
export function Counter() {
  const [count, setCount] = useState(0);
  return <button onClick={() => setCount((c) => c + 1)}>count {count}</button>;
}

// useEffect : effet + cleanup + annulation, dépendances complètes
export function UserProfile({ userId }) {
  const [user, setUser] = useState(null);
  useEffect(() => {
    const controller = new AbortController();
    let active = true;
    fetch(`/api/users/${userId}`, { signal: controller.signal })
      .then((r) => r.json())
      .then((d) => { if (active) setUser(d); })
      .catch(() => {});
    return () => { active = false; controller.abort(); };   // cleanup
  }, [userId]);
  return <p>{user?.name ?? '…'}</p>;
}

// useMemo : mémoriser une valeur calculée
export function Filtered({ items, query }) {
  const filtered = useMemo(
    () => items.filter((x) => x.toLowerCase().includes(query.toLowerCase())),
    [items, query]
  );
  return <ul>{filtered.map((x) => <li key={x}>{x}</li>)}</ul>;
}

// useCallback : fonction stable pour React.memo / deps d'effet
const Child = memo(({ onSelect }) => <button onClick={() => onSelect(1)}>x</button>);
export function Parent() {
  const onSelect = useCallback((id) => console.log(id), []);
  return <Child onSelect={onSelect} />;
}

// useRef : valeur mutable sans re-render + accès DOM
export function Focus() {
  const ref = useRef(null);
  useEffect(() => { ref.current?.focus(); }, []);
  return <input ref={ref} />;
}

// hook personnalisé (custom hook) réutilisable
export function useDebounce(value, delayMs = 300) {
  const [debounced, setDebounced] = useState(value);
  useEffect(() => {
    const id = setTimeout(() => setDebounced(value), delayMs);
    return () => clearTimeout(id);
  }, [value, delayMs]);
  return debounced;
}
