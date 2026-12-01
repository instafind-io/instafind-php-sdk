### Added

- `IntegrationApi::storedProductIds()` lists the product ids of an API-sourced index with their revisions, a page of up to 5000 at a time (`StoredProductIdsPage`, `StoredProductId`), and `eachStoredProductId()` walks every page lazily, past the 10,000 products `storedProducts()` reaches. Needs the backend's `GET …/stored-product-ids`.
- `IntegrationApi::deleteProducts()` deletes any number of products in requests of 500 and sums them in a `BulkResult`, with the `BulkListener` of the bulk loader. Needs the backend's `POST …/products/delete`.
- The README shows how to reconcile an index with your catalogue.
