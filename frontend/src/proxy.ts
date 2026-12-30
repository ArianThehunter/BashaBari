import { NextResponse, type NextRequest } from "next/server";

/**
 * Edge gate for authenticated areas.
 *
 * Next.js 16 renamed Middleware to Proxy; the convention is a single `proxy.ts`
 * beside `app/`, exporting a function named `proxy`.
 *
 * Route protection was previously a `useEffect` redirect inside the dashboard
 * layout, so the full dashboard shell was served to anonymous visitors and only
 * bounced after hydration. This stops the request before any of it is sent.
 *
 * This is the "optimistic check" pattern the Next docs describe: it only looks
 * for the presence of a session cookie, never whether it is valid. The Laravel
 * API remains the authority on every request.
 */

/**
 * Laravel names the cookie after APP_NAME ("bashabari-session", or
 * "laravel-session" when unset), and SESSION_COOKIE can override it. Matching
 * the ending means a backend setting cannot lock everyone out of the app.
 */
const SESSION_COOKIE = /[-_]session$/;

const PROTECTED_PREFIXES = [
  "/dashboard",
  "/properties",
  "/units",
  "/tenants",
  "/leases",
  "/invoices",
  "/payments",
  "/expenses",
  "/maintenance",
  "/utilities",
  "/reports",
  "/financials",
  "/settings",
  "/building-staff",
  "/tenant-portal",
];

function hasSessionCookie(request: NextRequest): boolean {
  return request.cookies.getAll().some(({ name, value }) => SESSION_COOKIE.test(name) && Boolean(value));
}

export function proxy(request: NextRequest) {
  const { pathname, search } = request.nextUrl;

  const isProtected = PROTECTED_PREFIXES.some(
    (prefix) => pathname === prefix || pathname.startsWith(`${prefix}/`),
  );

  if (isProtected && !hasSessionCookie(request)) {
    const login = request.nextUrl.clone();
    login.pathname = "/login";
    login.search = "";
    // Preserve where they were heading so login can send them back.
    login.searchParams.set("next", `${pathname}${search}`);

    return NextResponse.redirect(login);
  }

  // /login is never redirected from here. Laravel gives guests a session cookie
  // too, so the cookie does not mean signed in: sending its holder to the
  // dashboard would loop, because the API's 401 sends them straight back.
  return NextResponse.next();
}

export const config = {
  // Everything except API proxying, Next internals and static assets.
  matcher: ["/((?!api|sanctum|_next/static|_next/image|favicon.ico|.*\\.(?:svg|png|jpg|jpeg|gif|webp|ico)$).*)"],
};
