// The member's own time zone, for event emails ("Your time: 12:00 AM to 1:00 AM GMT, Fri").
// The app sends the device's zone quietly: once, and again only when it changes. No setting,
// no screen. The server keeps it for this member's own emails and never shows it to anyone.
// No imports, so tests/zone-check.mjs can run it with stand-ins for the server.

/** The device's time zone name ("Europe/London"), or '' when the browser can't say. */
export function deviceZone(intl = globalThis.Intl) {
  try {
    const zone = intl.DateTimeFormat().resolvedOptions().timeZone
    return typeof zone === 'string' && zone.length <= 64 ? zone : ''
  } catch {
    return ''
  }
}

/** The zone to send: the device's, when it's known and differs from the saved one; else ''. */
export function zoneToSend(device, saved) {
  return device && device !== saved ? device : ''
}

const tried = new Set() // zones the server already answered for, in this page: never asked twice
const REFUSED = 'mbcom-zone-refused' // a zone this server doesn't know: { zone, at }, not sent again for a while
const RETRY_AFTER = 30 * 24 * 60 * 60 * 1000 // 30 days: a browser update may have given it a name the server knows

/** The zone this server refused within the last 30 days, or ''. */
function refused(storage, now) {
  try {
    const { zone, at } = JSON.parse(storage?.getItem(REFUSED) || '{}')
    return typeof zone === 'string' && now - at < RETRY_AFTER ? zone : ''
  } catch {
    return ''
  }
}

/**
 * Sends the device's zone when it's new. `cfg` is the app's config (cfg.user.id, cfg.myZone),
 * `save` sends it (api.saveZone). Quiet either way: a refusal or no connection is no one's
 * business, and the emails simply stay in the event's own time until the next visit.
 */
export function rememberMyZone(cfg, save, device = deviceZone(), storage = globalThis.localStorage, now = Date.now()) {
  if (!cfg?.user?.id) return null
  const zone = zoneToSend(device, cfg.myZone)
  if (!zone || tried.has(zone) || (zone === refused(storage, now) && !cfg.myZone)) return null
  tried.add(zone)
  return Promise.resolve()
    .then(() => save(zone))
    .then(() => {
      cfg.myZone = zone
    })
    .catch((err) => {
      if (err?.code !== 'mbcom_bad_zone') return // no connection, or a firewall's 400: try again on the next visit
      cfg.myZone = '' // the server forgot the old zone too
      try {
        storage?.setItem(REFUSED, JSON.stringify({ zone, at: now }))
      } catch {
        // private browsing: it just asks again next time
      }
    })
}
