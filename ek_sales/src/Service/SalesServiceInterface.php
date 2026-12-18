<?php

namespace Drupal\ek_sales\Service;

/**
 * Interface for SalesService.
 */
interface SalesServiceInterface {

/**
 * Get invoice by request.
 *  company_id|project_code|year|type|serial
 *
 * @param array $options
 *   The query options. When 'serial' is provided, returns a single invoice
 *   with line items from ek_sales_invoice_details attached as 'items' key.
 *
 * @return array
 *   Invoices data (with optional 'items' when queried by serial).
 */
  public function getInvoice(array $options = []);

/**
 * Get purchase by request.
 *  company_id|project_code|year|type|serial
 *
 * @param array $options
 *   The query options. When 'serial' is provided, returns a single purchase
 *   with line items from ek_sales_purchase_details attached as 'items' key.
 *
 * @return array
 *   Purchases data (with optional 'items' when queried by serial).
 */
  public function getPurchase(array $options = []);

/**
 * Get quotation by request.
 *  company_id|project_code|year|client_id|serial
 *
 * @param array $options
 *   The query options. When 'serial' is provided, returns a single quotation
 *   with line items from ek_sales_quotation_details attached as 'items' key.
 *
 * @return array
 *   Quotations data (with optional 'items' when queried by serial).
 */
  public function getQuotation(array $options = []);

/**
 * Edit a sales document (quotation/invoice/purchase) fields.
 *
 * @param array $data
 *   The data array containing:
 *   - doc_type: (string) 'quotation', 'invoice', or 'purchase'
 *   - doc_id: (int) the document row ID
 *   - head: (int, optional) company header ID
 *   - allocation: (int, optional) allocation entity ID
 *   - client: (int, optional) client/supplier ID from address book
 *   - date: (string, optional) date in Y-m-d format
 *   - pcode: (string, optional) project code reference
 *   - bank_account: (int, optional) bank account ID (invoice only)
 *   - comment: (string, optional) comment text
 *
 * @return array
 *   Result array with keys:
 *   - success: (bool)
 *   - message: (string)
 *   - updated_fields: (array) list of fields that were updated
 *   - serial: (string) document serial number
 */
  public function editDocument(array $data);

/**
 * Create a quotation header in ek_sales_quotation and generate its serial.
 *
 * Follows the logic of the Quotation form (step 1: main document data).
 *
 * @param array $data
 *   The data array containing:
 *   - head: (int, required) company header ID, limited to the companies
 *     accessible by the current user
 *   - allocation: (int, optional) allocated company ID, defaults to head
 *   - client: (int, required) client ID from address book
 *   - date: (string, required) date in Y-m-d format
 *   - currency: (string, required) currency code
 *   - title: (string, optional)
 *   - comment: (string, optional)
 *   - pcode: (string, optional) project code reference
 *   - incoterm: (string, optional) incoterm name, '0' when not applicable
 *   - incoterm_rate: (float, optional) incoterm rate in %
 *   - tax: (string, optional) tax name, i.e. VAT
 *   - tax_rate: (float, optional) tax rate in %
 *
 * @return array
 *   Result array with keys: success, message, id, serial.
 *
 * @throws \InvalidArgumentException
 *   When the payload is invalid.
 */
  public function createQuotation(array $data);

/**
 * Record items of a quotation in ek_sales_quotation_details.
 *
 * Follows the logic of the Quotation form (step 2: item lines).
 *
 * @param array $data
 *   The data array containing:
 *   - serial: (string, required) serial returned by createQuotation()
 *   - replace: (bool, optional) when TRUE, existing items of the serial are
 *     deleted and re-inserted at the same revision
 *   - items: (array, required) list of lines with:
 *     - description: (string) item description, or "id code" as in the form
 *     - itemid: (string, optional) item code in ek_products
 *     - quantity: (numeric, required)
 *     - value: (numeric, required) unit price
 *     - tax: (int, optional) 1 when the line is taxable
 *     - weight: (int, optional) row order
 *     - column_2, column_3: (string, optional)
 *
 * @return array
 *   Result array with keys: success, message, serial, items_count, amount,
 *   revision.
 *
 * @throws \InvalidArgumentException
 *   When the payload is invalid.
 * @throws \RuntimeException
 *   When the quotation is not found.
 */
  public function addQuotationItems(array $data);

/**
  * Upload a sales document by abid.
  *
  * @param string $abid
  *   The address book id.
  * @param array $file_data
  *   The uploaded file data with 'name', 'tmp_name', 'size', 'type'.
  * @param string $folder
  *   Optional folder or tag.
  * @param string|null $comment
  *   Optional comment.
  *
  * @return array
  *   Result array with success status, document ID, or errors.
  */
  public function uploadSalesDocument($abid, $file_data, $folder = null, $comment = null);

  /**
   * Search any document by name.
   *
   * @param string $document_name
   *   The document name.
   *
   * @return array
   *   A list of matching project documents.
   */
  public function searchAllDocument($document_name);

/**
 * Get per-user task alerts keyed by document serial.
 *
 * @param string $source
 *   The document source: 'purchase' or 'invoice'.
 * @param array $serials
 *   The document serials to check (e.g. the rows of the current page).
 * @param int $uid
 *   The task owner user id. Defaults to the current user when 0.
 *
 * @return array
 *   Map of serial => ['open' => int, 'expired' => int]. A serial key is only
 *   present when the user has at least one task on that document. Completed
 *   tasks do not contribute to either counter.
 */
  public function getTaskAlertsBySerial(string $source, array $serials, int $uid = 0);

}
