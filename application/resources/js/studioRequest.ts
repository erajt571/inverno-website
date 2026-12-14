const csrfToken = () => document.querySelector<HTMLMetaElement>('meta[name="csrf-token"]')?.content

export async function post(path: string, payload: unknown = {}) {
    const csrf = csrfToken()
    if (!csrf) throw new Error()
    const result = await fetch(path, {
        method: 'POST',
        headers: { 'Content-Type': 'application/json', 'X-CSRF-TOKEN': csrf, 'Accept': 'application/json' },
        body: JSON.stringify(payload),
        redirect: 'error',
    })
    if (!result.ok) throw new Error()
    return result
}
