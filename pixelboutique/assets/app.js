(function () {
  "use strict";

  var products = window.PRODUCTS || [];
  var fcfa = new Intl.NumberFormat("fr-FR");

  function price(p) {
    var html = '<span class="price">' + fcfa.format(p.price) + " FCFA";
    if (p.oldPrice) html += '<s>' + fcfa.format(p.oldPrice) + " FCFA</s>";
    return html + "</span>";
  }

  function esc(s) {
    return String(s).replace(/[&<>"']/g, function (c) {
      return { "&": "&amp;", "<": "&lt;", ">": "&gt;", '"': "&quot;", "'": "&#39;" }[c];
    });
  }

  // Accueil : grille des produits
  var grid = document.getElementById("product-grid");
  if (grid) {
    grid.innerHTML = products.map(function (p) {
      var badge = p.badge
        ? '<span class="badge ' + (p.badge === "Promo" ? "promo" : "") + '">' + esc(p.badge) + "</span>"
        : "";
      return (
        '<a class="card" href="produit.html?id=' + encodeURIComponent(p.id) + '">' +
        '<img src="' + esc(p.image) + '" alt="' + esc(p.name) + '" loading="lazy">' +
        badge +
        "<h3>" + esc(p.name) + "</h3>" +
        "<p>" + esc(p.tagline) + "</p>" +
        price(p) +
        "</a>"
      );
    }).join("");
  }

  // Fiche produit
  var page = document.getElementById("product-page");
  if (page) {
    var id = new URLSearchParams(window.location.search).get("id");
    var p = products.filter(function (x) { return x.id === id; })[0] || products[0];
    if (!p) {
      page.innerHTML = "<p>Produit introuvable.</p>";
    } else {
      document.title = p.name + " | Pixel Boutique CI";
      document.getElementById("crumb-name").textContent = p.name;

      var state = { color: p.colors[0], storage: p.storage[0] };

      var optionsHtml = function (list, key, label) {
        return (
          '<div class="option-label">' + label + ": <strong>" + esc(state[key]) + "</strong></div>" +
          '<div class="options">' +
          list.map(function (v) {
            return '<button class="opt ' + (v === state[key] ? "active" : "") +
              '" data-key="' + key + '" data-value="' + esc(v) + '">' + esc(v) + "</button>";
          }).join("") +
          "</div>"
        );
      };

      var specRows = Object.keys(p.specs).map(function (k) {
        return "<tr><td>" + esc(k.replace(/_/g, " ")) + "</td><td>" + esc(p.specs[k]) + "</td></tr>";
      }).join("");

      page.innerHTML =
        '<div class="product">' +
          '<div class="gallery"><img src="' + esc(p.image) + '" alt="' + esc(p.name) + '"></div>' +
          '<div class="buybox">' +
            (p.badge ? '<span class="badge ' + (p.badge === "Promo" ? "promo" : "") + '">' + esc(p.badge) + "</span>" : "") +
            "<h1>" + esc(p.name) + "</h1>" +
            '<p class="tagline">' + esc(p.tagline) + "</p>" +
            '<div id="price-box">' + price(p) + "</div>" +
            '<div id="options">' +
              optionsHtml(p.colors, "color", "Couleur") +
              optionsHtml(p.storage, "storage", "Stockage") +
            "</div>" +
            '<button class="btn" id="add-btn">Ajouter au panier</button>' +
            '<div class="trust">' +
              "<span>Livraison à domicile ou en point relais</span>" +
              "<span>Garantie constructeur et service après-vente</span>" +
              "<span>Paiement sécurisé</span>" +
            "</div>" +
          "</div>" +
        "</div>" +
        '<div class="tabs">' +
          "<h2>Description</h2><p>" + esc(p.description) + "</p>" +
          "<h2 style=\"margin-top:40px\">Caractéristiques</h2>" +
          '<table class="specs">' + specRows + "</table>" +
        "</div>";

      page.addEventListener("click", function (e) {
        var btn = e.target.closest(".opt");
        if (!btn) return;
        state[btn.getAttribute("data-key")] = btn.getAttribute("data-value");
        // Re-rendu simple des options
        document.getElementById("options").innerHTML =
          optionsHtml(p.colors, "color", "Couleur") +
          optionsHtml(p.storage, "storage", "Stockage");
      });

      document.getElementById("add-btn").addEventListener("click", function () {
        this.textContent = "Ajouté (" + state.color + ", " + state.storage + ")";
      });
    }
  }
})();
