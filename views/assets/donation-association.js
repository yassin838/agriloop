(() => {
  const associationSelect = document.getElementById("id_association");
  const productSelect = document.getElementById("produit");
  const productsData = document.getElementById("produits-par-association");

  if (!associationSelect || !productSelect || !productsData) {
    return;
  }

  const productsByAssociation = JSON.parse(productsData.textContent || "{}");
  const allProducts = Object.values(productsByAssociation).reduce(
    (products, associationProducts) => products.concat(associationProducts),
    []
  );

  function updateProducts(clearSelection) {
    const associationId = associationSelect.value;
    const availableProducts =
      associationId === "0"
        ? Array.from(new Set(allProducts))
        : productsByAssociation[associationId] || [];
    const currentProduct = clearSelection ? "" : productSelect.value;

    productSelect.replaceChildren(new Option("Choisir un produit demande...", ""));
    availableProducts.forEach((product) => {
      productSelect.add(new Option(product, product));
    });

    if (currentProduct && !availableProducts.includes(currentProduct)) {
      productSelect.add(
        new Option(`${currentProduct} — a revalider`, currentProduct, true, true)
      );
    } else if (currentProduct) {
      productSelect.value = currentProduct;
    }
  }

  associationSelect.addEventListener("change", () => updateProducts(true));
  updateProducts(false);
})();
