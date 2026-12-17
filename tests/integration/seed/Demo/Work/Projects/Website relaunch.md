# Website relaunch

Load estimate for the new server, with $n$ visitors per hour and $t$ seconds per request:

$$
\text{load} = \frac{n \cdot t}{3600}
$$

```js
// Redirect old addresses to the new ones
export function redirect(path) {
	return routes[path] ?? '/'
}
```

| Page | Owner | Status |
|---|---|---|
| Home | Anna | ✅ done |
| Blog | Ben | 🚧 in progress |
| Contact | Dana | ⏳ open |
