/*
 * Husk at beskeden blev lukket.
 *
 * WordPress tegner selv X'et paa en is-dismissible-besked, men den fjerner kun
 * boksen fra denne sidevisning - serveren faar intet at vide, saa beskeden er
 * tilbage ved naeste klik. Her sendes lukningen videre, saa valget gaelder.
 *
 * Fejler kaldet, sker der ikke noget slemt: boksen er allerede vaek for denne
 * visning, og brugeren kan lukke den igen naeste gang.
 */
(function () {
  "use strict";

  var cfg = window.NimbleLeadToCashProNotice;
  var box = document.getElementById("nimble-ltc-pro-notice");
  if (!cfg || !box) {
    return;
  }

  box.addEventListener("click", function (event) {
    var target = event.target;
    if (!target || !target.classList || !target.classList.contains("notice-dismiss")) {
      return;
    }

    var body = new URLSearchParams();
    body.set("action", "nimble_ltc_dismiss_pro_notice");
    body.set("nonce", cfg.nonce);

    window.fetch(cfg.ajaxUrl, {
      method: "POST",
      credentials: "same-origin",
      headers: { "Content-Type": "application/x-www-form-urlencoded" },
      body: body.toString(),
    })["catch"](function () {
      /* Lukket for denne visning uanset hvad. */
    });
  });
})();
