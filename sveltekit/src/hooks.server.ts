import type { RequestEvent } from "@sveltejs/kit";
import { sequence, type Handle } from "@sveltejs/kit/hooks";
import type { WPLokerBJMThemedData, DeviceType } from "#src/types/index.js";
import { cookieJwtName } from "#lib/server/constants/constants.js";
import { handleDeviceDetector } from "sveltekit-device-detector";
import { APIServiceServer } from "#src/services/graphql/APIService.js";
import { dev } from "$app/env";
import { getEtag, setEtag } from "#lib/server/cache/eTagCache.js";
import { getThemeCache, setThemeCache } from "#lib/server/cache/themeCache.js";
import {
  buildPreloadLink,
  isAuthenticated,
} from "#lib/server/utils/http.server.js";

class HttpUtils {
  private static readonly encoder = new TextEncoder();
  public static prependHeader(
    headers: Headers,
    name: string,
    value: string[],
  ): void {
    value.forEach((v) => {
      const existing = headers.get(name);
      headers.set(name, existing ? `${v}, ${existing}` : v);
    });
  }

  public static async calculateAuthETag(
    event: RequestEvent,
    response: Response,
  ): Promise<string> {
    const baseHash = event.locals.postTime?.trim() || response;
    const authToken = event.locals.authToken || null;
    const nonce = event.locals.themeData.wpGraphqlNonce;
    const hash = await HttpUtils.calculateHash(
      `${baseHash}:${authToken}:${nonce}`,
    );
    return `W/"${hash}"`;
  }

  public static handleETagResponse(
    ifNoneMatch: string | null,
    eTagValue: string,
    cachePolicy: string,
  ): Response | null {
    if (ifNoneMatch === eTagValue) {
      return new Response(null, {
        status: 304,
        headers: { ETag: eTagValue, "Cache-Control": cachePolicy },
      });
    }
    return null;
  }

  public static async calculateHash(
    response: Response | string,
    deviceType?: DeviceType,
  ): Promise<string> {
    const body = `${response}-${deviceType}`;
    return HttpUtils.hashString(body);
  }

  public static async hashString(input: string): Promise<string> {
    const hashBuffer = await crypto.subtle.digest(
      "SHA-256",
      HttpUtils.encoder.encode(input),
    );
    return Array.from(new Uint8Array(hashBuffer))
      .map((b) => b.toString(16).padStart(2, "0"))
      .join("");
  }

  public static filterCookieString(raw: string): string {
    return raw
      .split(";")
      .map((p) => p.trim())
      .filter((cook) => {
        const name = cook.split("=")[0] || "";
        const lowerName = name.toLowerCase();

        return (
          lowerName.startsWith("wordpress") ||
          lowerName.startsWith("wp") ||
          lowerName.startsWith(cookieJwtName)
        );
      })
      .join("; ");
  }
  public static setCrossOriginIsolationHeaders(headers: Headers): void {
    headers.set("Cross-Origin-Opener-Policy", "same-origin");
    headers.set("Cross-Origin-Embedder-Policy", "credentialless");
    headers.set("Cross-Origin-Resource-Policy", "same-site");
    headers.set("Origin-Agent-Cluster", "?1");
  }
}

const setEventFetch = (
  event: RequestEvent,
  wrappedFetch: typeof globalThis.fetch,
): void => {
  // Kit 3 types event.fetch as readonly; the runtime event object is writable.
  Object.assign(event, { fetch: wrappedFetch });
};

// --- Middleware Split ---

/**
 * 1. Fast-Path Bypass Middleware
 */
const handleBypass: Handle = async ({ event, resolve }) => {
  if (event.url.pathname.startsWith("/.well-known/acme-challenge/")) {
    return resolve(event);
  }
  return resolve(event);
};

/**
 * 2. Real IP Resolution Middleware
 *
 * Uses SvelteKit's built-in getClientAddress()
 *
 * NOTE: We only store in event.locals — we cannot .set() headers on the
 * incoming Request (it's immutable in Cloudflare Workers). Downstream code
 * should read from event.locals.clientIp instead.
 */
const handleClientIp: Handle = async ({ event, resolve }) => {
  event.locals.clientIp = event.getClientAddress();
  return resolve(event);
};

/**
 * 3. Auth Context & Fetch Wrapper Middleware
 *
 * Wraps event.fetch to:
 * - Forward the real visitor IP (from handleClientIp) as X-Forwarded-For
 * - Filter cookies to only pass WordPress/wp/JWT cookies upstream
 * - Inject Authorization header from JWT cookie
 */
const handleSecurityContext: Handle = async ({ event, resolve }) => {
  const originalFetch = event.fetch;

  const securityFetch: typeof globalThis.fetch = async (input, init = {}) => {
    const headers = new Headers(init.headers);

    if (event.locals.clientIp) {
      headers.set("X-Forwarded-For", event.locals.clientIp);
    }

    const cookie = event.request.headers.get("cookie");

    if (cookie) {
      const filtered = HttpUtils.filterCookieString(cookie);

      if (filtered) {
        headers.set("Cookie", filtered);
        event.locals.authToken = filtered;

        if (!headers.has("Authorization")) {
          const m = filtered.match(
            new RegExp(`(?:^|;\\s*)${cookieJwtName}=([^;]+)`),
          );

          if (m) {
            headers.set("Authorization", `Bearer ${decodeURIComponent(m[1])}`);
          }
        }
      }
    }

    return originalFetch(input, {
      ...init,
      headers,
    });
  };

  setEventFetch(event, securityFetch);

  const response = await resolve(event);

  response.headers.append("Vary", "Cookie");
  response.headers.append("Vary", "Authorization");
  return response;
};
/**
 * 4. GraphQL ETag Middleware
 *
 * Wraps event.fetch to add server-to-server ETag caching for /graphql calls.
 * Runs after handleSecurityContext, so WordPress already has auth context
 * and IP forwarding when we add If-None-Match.
 */
const handleGraphQLETag: Handle = async ({ event, resolve }) => {
  const originalFetch = event.fetch;

  const etagFetch: typeof globalThis.fetch = (...args) => {
    const [input, init = {}] = args;
    const url =
      typeof input === "string"
        ? input
        : input instanceof URL
          ? input.href
          : input.url;

    if (!url.includes("/graphql")) {
      return originalFetch(input, init);
    }

    const rawBody = typeof init.body === "string" ? init.body : "";

    return (async () => {
      const hashKey = (await HttpUtils.hashString(rawBody || url)).slice(0, 32);

      const cached = await getEtag(hashKey);
      const response = await originalFetch(input, init);

      if (cached && response.status === 304) {
        return new Response(JSON.stringify(cached.data), {
          status: 200,
          headers: {
            "Content-Type": "application/json",
            ETag: cached.etag,
            "X-ETag-Hit": "true",
          },
        });
      }

      if (response.ok && response.status !== 304) {
        const wpEtag = response.headers.get("ETag");
        response
          .clone()
          .json()
          .then((data) => {
            const etag = wpEtag ?? `W/"${hashKey}"`;
            setEtag(hashKey, etag, data).catch(() => {});
          })
          .catch(() => {});
      }

      return response;
    })();
  };

  setEventFetch(event, etagFetch);

  return resolve(event);
};

/**
 * 5. Layout Discovery Middleware
 */
const handleThemeContext: Handle = async ({ event, resolve }) => {
  APIServiceServer.setFetchFn(event.fetch); //! set fetchFn function for server
  let cache: WPLokerBJMThemedData | undefined = getThemeCache();

  if (cache) {
    cache.wpGraphqlNonce = APIServiceServer.getNonce;
    event.locals.themeData = { ...cache };
    return resolve(event);
  }

  try {
    const result: WPLokerBJMThemedData =
      await APIServiceServer.getThemeDataGraphQL();
    cache = { ...result, wpGraphqlNonce: undefined };
    setThemeCache(cache);
    event.locals.themeData = {
      ...cache,
      wpGraphqlNonce: result.wpGraphqlNonce,
    };
  } catch (e) {
    console.warn("hooks.handleThemeContext: failed to fetch theme data", e);
  }
  return resolve(event);
};

/**
 * 6. Device Identification Middleware
 */
const handleDevice: Handle = async ({ event, resolve }) => {
  const deviceHandler = handleDeviceDetector({});
  let response: Response;

  try {
    response = await deviceHandler({ event, resolve });
  } catch (err) {
    console.error("hooks.handleDevice: error in device handler", err);
    response = await deviceHandler({ event, resolve });
  }

  if (event.locals.deviceType) {
    const existing = response.headers.get("Vary");
    const baseVary = existing
      ? `${existing}, CF-Device-Type`
      : "CF-Device-Type";
    response.headers.set("Vary", `${baseVary}, Content-Encoding`);

    try {
      const dt: DeviceType = event.locals.deviceType.isMobile
        ? "mobile"
        : "desktop";
      response.headers.set("CF-Device-Type", dt);
    } catch (e) {
      console.warn("hooks.handleDevice: failed to set Device-Type header", e);
    }
  }

  return response;
};

/**
 * 7. Caching & Transformation (Edge Optimization) Middleware
 */
const handleCacheAndTransform: Handle = async ({ event, resolve }) => {
  const path = event.url.pathname;
  const search = event.url.search;
  const dt: DeviceType = event.locals.deviceType?.isMobile
    ? "mobile"
    : "desktop";
  const cookie = event.request.headers.get("Cookie");
  const authenticated = isAuthenticated(cookie);

  const publicCache = "public, no-cache, must-revalidate";
  const privateCache = "private, no-cache, must-revalidate";
  const devModeCache = !!event.locals.themeData.wpGraphqlNonce
    ? privateCache
    : "public, no-cache, must-revalidate";
  const cachePolicy = dev
    ? devModeCache
    : authenticated
      ? privateCache
      : publicCache;

  const isPreview = Boolean(event.locals.isPreview);

  let response = await resolve(event);
  const contentType = response.headers.get("Content-Type") || "";
  const isHtml = contentType.startsWith("text/html");
  const isJsonOrXml =
    contentType.includes("application/json") ||
    contentType.includes("application/xml");

  if (isHtml || isJsonOrXml) response.headers.set("Cache-Control", cachePolicy);

  if (isHtml) {
    // Draft/preview pages must not be indexed by search engines.
    if (isPreview) response.headers.set("X-Robots-Tag", "noindex, nofollow");
    // Inject links for early hints
    try {
      const links = new Set<string>();
      const logoUrl = event.locals.themeData.logo.logoUrl;
      if (logoUrl) {
        const link = buildPreloadLink(logoUrl, "image", { nopush: true });
        links.add(link);
      }
      if (event.locals.earlyHintsLink) links.add(event.locals.earlyHintsLink);
      const validLinks = Array.from(links).filter((l): l is string =>
        Boolean(l),
      );
      if (validLinks.length > 0)
        HttpUtils.prependHeader(response.headers, "Link", validLinks);
    } catch (e) {
      console.warn("hooks.handleCacheAndTransform: preload parsing failed", e);
    }

    response.headers.set("Service-Worker-Allowed", "/");
    HttpUtils.setCrossOriginIsolationHeaders(response.headers);
  }

  if (path.startsWith("/~partytown") || path.includes("/~partytown")) {
    response.headers.set("Service-Worker-Allowed", "/");
    HttpUtils.setCrossOriginIsolationHeaders(response.headers);
  }

  if (path.includes(".worker") || search.includes("worker_file")) {
    response.headers.set("Service-Worker-Allowed", "/");
    HttpUtils.setCrossOriginIsolationHeaders(response.headers);
  }

  response.headers.set(
    "Access-Control-Expose-Headers",
    "ETag, CF-Ray, Last-Modified",
  );
  response.headers.set(
    "Access-Control-Allow-Headers",
    "Authorization, Content-Type, If-None-Match, If-Match, If-Modified-Since, If-Unmodified-Since",
  );

  if ((isHtml || isJsonOrXml) && response.ok && response.status < 300) {
    try {
      const clonedResponse = response.clone();
      const ifNoneMatch = event.request.headers.get("If-None-Match");
      if (!authenticated) {
        // Public: CDN edge cache handles this via s-maxage. Just set ETag.
        //! Make sure Wrangler.jsonc its cache config enabled!
        const etag = await HttpUtils.calculateHash(clonedResponse, dt);
        const eTagValue = `W/"${etag}"`;
        const notModified = HttpUtils.handleETagResponse(
          ifNoneMatch,
          eTagValue,
          cachePolicy,
        );
        if (notModified) return notModified;
        response.headers.set("ETag", eTagValue);
        return response;
      }

      const eTagValue = await HttpUtils.calculateAuthETag(
        event,
        clonedResponse,
      );
      const notModified = HttpUtils.handleETagResponse(
        ifNoneMatch,
        eTagValue,
        cachePolicy,
      );
      if (notModified) return notModified;
      response.headers.set("ETag", eTagValue);

      return response;
    } catch (e) {
      console.warn("ETag generation failed", e);
    }
  }

  return response;
};

// --- Execution Pipeline ---
export const handle = sequence(
  handleBypass,
  handleClientIp,
  handleSecurityContext,
  handleGraphQLETag,
  handleThemeContext,
  handleDevice,
  handleCacheAndTransform,
);
