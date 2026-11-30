vcl 4.1;
backend default { .host = "127.0.0.1"; .port = "8080"; }
# Configure the backend and the site's exact host, and replace the example token
# with the same dedicated random value as ACEREDIS_PUBLIC_ESI_TOKEN in wp-config.php.
# Restrict this ACL to the origin address observed by Varnish. If a public
# forwarding proxy also connects from this address, deny PURGE at that proxy.
acl aceredis_origin { "127.0.0.1"; }
sub vcl_recv {
    if (req.method == "PURGE") {
        if (client.ip !~ aceredis_origin || req.http.host != "www.example.com" || req.esi_level > 0) {
            return (synth(403));
        }
        if (req.url == ".") { ban("obj.http.X-AceRedis-Ban-Host == " + req.http.host); }
        else { ban("obj.http.X-AceRedis-Ban-Host == " + req.http.host + " && obj.http.X-AceRedis-Ban-Path ~ " + req.url); }
        return (synth(200, "Purged"));
    }
    unset req.http.X-AceRedis-ESI;
    unset req.http.X-AceRedis-Fragment-Request;
    if (req.esi_level > 0 && (req.esi_level != 1 || req.http.host != "www.example.com" || req.url !~ "^/aceredis-public-fragment/[a-z][a-z0-9-]{0,47}$")) {
        return (synth(404));
    }
    if (req.esi_level == 1) { set req.http.X-AceRedis-Fragment-Request = "1"; }
    if (req.http.host != "www.example.com") { return (pass); }
    if (req.method != "GET" || req.http.Cookie || req.http.Authorization || req.url ~ "[?]") { return (pass); }
    if (req.url ~ "^/(wp-admin|wp-login[.]php|wp-json|wp-cron[.]php|xmlrpc[.]php)(/|$)") { return (pass); }
    set req.http.X-AceRedis-ESI = "replace-with-a-random-secret-at-least-32-bytes";
    unset req.http.If-None-Match;
    unset req.http.If-Modified-Since;
}
sub vcl_backend_fetch {
    if (bereq.http.X-AceRedis-ESI) { set bereq.http.Accept-Encoding = "identity"; }
}
sub vcl_backend_response {
    set beresp.http.X-AceRedis-Ban-Host = bereq.http.host;
    set beresp.http.X-AceRedis-Ban-Path = bereq.url;
    if (bereq.url ~ "^/aceredis-public-fragment/" && (beresp.status != 200 || beresp.http.X-AceRedis-Public-Fragment != "1" || beresp.http.Set-Cookie)) {
        if (bereq.http.X-AceRedis-Fragment-Request) { return (abandon); }
        set beresp.uncacheable = true;
        set beresp.ttl = 0s;
    }
    unset beresp.http.X-AceRedis-Public-Fragment;
    unset beresp.http.X-AceRedis-Assembled;
    if (bereq.url ~ "^/aceredis-public-fragment/") { set beresp.grace = 0s; }
    if (bereq.http.X-AceRedis-ESI && beresp.status == 200 && beresp.http.X-AceRedis-Public-Shell == "1"
        && !beresp.http.Set-Cookie && beresp.http.Cache-Control ~ "(?i)public"
        && beresp.http.Cache-Control !~ "(?i)(private|no-store|no-cache)") {
        set beresp.do_esi = true;
        set beresp.http.X-AceRedis-Assembled = "1";
        unset beresp.http.ETag;
        unset beresp.http.Last-Modified;
    }
    unset beresp.http.X-AceRedis-Public-Shell;
}
sub vcl_deliver {
    unset resp.http.X-AceRedis-Ban-Host;
    unset resp.http.X-AceRedis-Ban-Path;
    if (req.http.Cookie || req.http.Authorization) { set resp.http.Cache-Control = "private, no-store"; }
    if (resp.http.X-AceRedis-Assembled) {
        unset resp.http.X-AceRedis-Assembled;
        unset resp.http.CDN-Cache-Control;
        unset resp.http.Surrogate-Control;
        set resp.http.Cache-Control = "no-store";
    }
}
