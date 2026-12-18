<?php

namespace Drupal\ek_sales\Service;

use Drupal\Component\Utility\Xss;
use Drupal\Core\Cache\Cache;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Database\Database;
use Drupal\ek_admin\Access\AccessCheck;
use Drupal\ek_products\ItemData;
use Drupal\ek_sales\SalesSettings;
use Drupal\file\Entity\File;
use Drupal\Core\File\FileSystemInterface;
use Drupal\Core\File\FileExists;
use Drupal\file\FileInterface;
use Drupal\Core\Extension\ModuleHandler;
use Drupal\Core\Logger\LoggerChannelFactoryInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Class SalesService.
 */
class SalesService implements SalesServiceInterface {


    protected $extdb;
    protected $logger;
    protected $configFactory;
    protected $Financesettings;
    protected $moduleHandler;
    protected $baseCurrency;

  /**
   * Constructs a PromptService object.
   */
    public function __construct(ConfigFactoryInterface $config_factory, LoggerChannelFactoryInterface $logger_factory, ModuleHandler $module_handler) {
        $this->configFactory = $config_factory;
        $this->extdb = Database::getConnection('external_db', 'external_db');
        $this->logger = $logger_factory->get('ek_sales');
        $this->baseCurrency = "";
        $this->moduleHandler = $module_handler;
        if ($this->moduleHandler->moduleExists('ek_finance')) {
            $this->Financesettings = new \Drupal\ek_finance\FinanceSettings();
            $this->baseCurrency = $this->Financesettings->get('baseCurrency');
        }
    }

    /**
     * {@inheritdoc}
     */
    public static function create(ContainerInterface $container) {
        return new static(
                $container->get('config.factory'),
                $container->get('logger.factory'),
                $container->get('module_handler')
        );
    }

    /**
     * {@inheritdoc}
     */
    public function getInvoice(array $options = []) {
        
        // Set default options
        $options += [
            'project_code' => NULL,
            'company_id' => NULL,
            'year' => NULL,
            'type' => NULL,
            'serial' => NULL,
        ];
        $type = [1 => 'invoice', 2 => 'invoice', 3 => 'debit note', 4 => 'credit note'];

        try {
            // Build the query
            $query = $this->extdb->select('ek_sales_invoice', 's')
                ->fields('s', ['serial', 'head', 'status', 'amount', 'currency', 'date', 'type', 'pcode','comment', 'client', 'amountbase']);

            if ($options['project_code']) {
                $query->condition('s.pcode',$options['project_code'], '=');
            }

            if ($options['company_id']) {
                $query->condition('s.head',$options['company_id'], '=');
            }

            if ($options['year']) {
                $query->condition('s.date',$options['year'] . '%', 'LIKE');
            }

            if ($options['type']) {
                // filter type to corresponding int
                $op = ['invoice' => 1, 'commercial' => 2, 'debit' => 3 , 'credit' => 4];
                if($options['type'] == 'invoice' || $options['type'] == 'commercial') {
                    $or = $query->orConditionGroup();
                    $or->condition('type', 1, '=');
                    $or->condition('type', 2, '=');
                    $query->condition($or);
                } else {
                    $query->condition('s.type',$op[$options['type']] , '=');
                }
            }

            if (!empty($options['serial'])) {
                $query->condition('s.serial', $options['serial'], '=');
                $query->range(0, 1);
            } else {
                $query->orderBy('s.date', 'ASC');
            }

            // Execute query
            $results = $query->execute()->fetchAll();

            // Format results
            $inv = [];
            $stat = [0 => 'unpaid',1 => 'paid',2 => 'partially paid'];
            foreach ($results as $row) {
                $item = [
                'serial' => $row->serial,
                'company_id' => $row->head,
                'status' => $row->status . " - " . $stat[$row->status],
                'value' => $row->amount . " " . $row->currency,
                'date' => $row->date,
                'type' => $type[$row->type],
                'project_code' => $row->pcode,
                'comment' => $row->comment, 
                'client_id' => $row->client, 
                'amount_base_currency' => $row->amountbase . " " . $this->baseCurrency,
                ];

                // If queried by serial, attach line items from details table
                if (!empty($options['serial'])) {
                    $item['items'] = $this->getInvoiceDetails($options['serial']);
                }

                $inv[] = $item;
            }

            return $inv;

        } catch (\Exception $e) {
            // Log the error
            $this->logger->error('Error retrieving invoices: @message', [
                '@message' => $e->getMessage(),
            ]);
            
            throw new \RuntimeException('Unable to retrieve invoices data', 0, $e);
        }
    }



    /**
     * {@inheritdoc}
     */
    public function getPurchase(array $options = []) {
        // Set default options
        $options += [
            'project_code' => NULL,
            'company_id' => NULL,
            'year' => NULL,
            'type' => NULL,
            'serial' => NULL,
        ];
        $type = [1 => 'purchase', 4 => 'debit note'];

        try {
            // Build the query
            $query = $this->extdb->select('ek_sales_purchase', 'p')
                ->fields('p', ['serial', 'head', 'status', 'amount', 'currency', 'date', 'type', 'pcode','comment', 'client', 'amountbase']);

            if ($options['project_code']) {
                $query->condition('p.pcode',$options['project_code'], '=');
            }

            if ($options['company_id']) {
                $query->condition('p.head',$options['company_id'], '=');
            }

            if ($options['year']) {
                $query->condition('p.date',$options['year'] . '%', 'LIKE');
            }

            if ($options['type']) {
                // filter type to corresponding int
                $op = ['purchase' => 1, 'debit' => 4 ];
                $query->condition('p.type',$op[$options['type']] , '=');
                
            }

            if (!empty($options['serial'])) {
                $query->condition('p.serial', $options['serial'], '=');
                $query->range(0, 1);
            } else {
                $query->orderBy('p.date', 'ASC');
            }

            // Execute query
            $results = $query->execute()->fetchAll();

            // Format results
            $pur = [];
            $stat = [0 => 'unpaid',1 => 'paid',2 => 'partially paid'];
            foreach ($results as $row) {
                $item = [
                'serial' => $row->serial,
                'company_id' => $row->head,
                'status' => $row->status . " - " . $stat[$row->status],
                'value' => $row->amount . " " . $row->currency,
                'date' => $row->date,
                'type' => $type[$row->type],
                'project_code' => $row->pcode,
                'comment' => $row->comment, 
                'client_id' => $row->client, 
                'amount_base_currency' => $row->amountbase . " " . $this->baseCurrency,
                ];

                // If queried by serial, attach line items from details table
                if (!empty($options['serial'])) {
                    $item['items'] = $this->getPurchaseDetails($options['serial']);
                }

                $pur[] = $item;
            }

            return $pur;

        } catch (\Exception $e) {
            // Log the error
            $this->logger->error('Error retrieving purchases: @message', [
                '@message' => $e->getMessage(),
            ]);
            
            throw new \RuntimeException('Unable to retrieve purchases data', 0, $e);
        }
    }

    /**
     * {@inheritdoc}
     */
    public function getQuotation(array $options = []) {
        // Set default options
        $options += [
            'project_code' => NULL,
            'company_id' => NULL,
            'year' => NULL,
            'client_id' => NULL,
            'serial' => NULL,
        ];
        

        try {
            // Build the query
            $query = $this->extdb->select('ek_sales_quotation', 'q')
                ->fields('q', ['serial', 'head', 'status', 'amount', 'currency', 'date', 'pcode','comment', 'client', 'amount']);

            if ($options['project_code']) {
                $query->condition('q.pcode',$options['project_code'], '=');
            }

            if ($options['company_id']) {
                $query->condition('q.head',$options['company_id'], '=');
            }

            if ($options['year']) {
                $query->condition('q.date',$options['year'] . '%', 'LIKE');
            }

            if ($options['client_id']) {
                $query->condition('q.client',$options['client_id'] , '=');
                
            }

            if (!empty($options['serial'])) {
                $query->condition('q.serial', $options['serial'], '=');
                $query->range(0, 1);
            } else {
                $query->orderBy('q.date', 'ASC');
            }

            // Execute query
            $results = $query->execute()->fetchAll();

            // Format results
            $pur = [];
            foreach ($results as $row) {
                $item = [
                'serial' => $row->serial,
                'company_id' => $row->head,
                'date' => $row->date,
                'project_code' => $row->pcode,
                'comment' => $row->comment, 
                'client_id' => $row->client, 
                'amount' => $row->amount . " " . $row->currency,
                ];

                // If queried by serial, attach line items from details table
                if (!empty($options['serial'])) {
                    $item['items'] = $this->getQuotationDetails($options['serial']);
                }

                $pur[] = $item;
            }

            return $pur;

        } catch (\Exception $e) {
            // Log the error
            $this->logger->error('Error retrieving quotation: @message', [
                '@message' => $e->getMessage(),
            ]);
            
            throw new \RuntimeException('Unable to retrieve quotations data', 0, $e);
        }
    }

  /**
   * Get invoice line items by serial number.
   *
   * @param string $serial
   *   The invoice serial number.
   *
   * @return array
   *   Array of detail items with fields: id, serial, item, itemdetail, value,
   *   quantity, total, totalbase, aid.
   */
  private function getInvoiceDetails(string $serial): array {
      try {
          $results = $this->extdb->select('ek_sales_invoice_details', 'd')
              ->fields('d', ['id', 'serial', 'item', 'itemdetail', 'value', 'quantity', 'total', 'totalbase', 'aid'])
              ->condition('d.serial', $serial, '=')
              ->orderBy('d.id', 'ASC')
              ->execute()
              ->fetchAll();

          $items = [];
          foreach ($results as $row) {
                if($row->itemdetail != '') {
                    // the field is reference to ek_items table
                    $row->ek_items_table_id = $row->itemdetail;
                    unset($row->itemdetail);
                }
                $items[] = (array) $row;
          }

          return $items;
      } catch (\Exception $e) {
          $this->logger->error('Error retrieving invoice details for serial @serial: @message', [
              '@serial' => $serial,
              '@message' => $e->getMessage(),
          ]);

          return [];
      }
  }

  /**
   * Get purchase line items by serial number.
   *
   * @param string $serial
   *   The purchase serial number.
   *
   * @return array
   *   Array of detail items with fields: id, serial, item, itemdetail, value,
   *   quantity, total, aid.
   */
  private function getPurchaseDetails(string $serial): array {
      try {
          $results = $this->extdb->select('ek_sales_purchase_details', 'd')
              ->fields('d', ['id', 'serial', 'item', 'itemdetail', 'value', 'quantity', 'total', 'aid'])
              ->condition('d.serial', $serial, '=')
              ->orderBy('d.id', 'ASC')
              ->execute()
              ->fetchAll();

          $items = [];
          foreach ($results as $row) {
                if($row->itemdetail != '') {
                    // the field is reference to ek_items table
                    $row->ek_items_table_id = $row->itemdetail;
                    unset($row->itemdetail);
                }
               $items[] = (array) $row;
          }

          return $items;
      } catch (\Exception $e) {
          $this->logger->error('Error retrieving purchase details for serial @serial: @message', [
              '@serial' => $serial,
              '@message' => $e->getMessage(),
          ]);

          return [];
      }
  }

  /**
   * Get quotation line items by serial number.
   *
   * Maps quotation-specific field names (itemid, itemdetails, unit)
   * to standard field names (item, itemdetail, quantity).
   *
   * @param string $serial
   *   The quotation serial number.
   *
   * @return array
   *   Array of detail items with standard fields: id, serial, item, itemdetail,
   *   value, quantity, total, aid.
   */
  private function getQuotationDetails(string $serial): array {
      try {
          $results = $this->extdb->select('ek_sales_quotation_details', 'd')
              ->fields('d', ['id', 'serial', 'itemid', 'itemdetails', 'value', 'unit', 'total'])
              ->condition('d.serial', $serial, '=')
              ->orderBy('d.id', 'ASC')
              ->execute()
              ->fetchAll();

          $items = [];
          foreach ($results as $row) {
              $items[] = [
                  'id' => $row->id,
                  'serial' => $row->serial,
                  'ek_items_table_itemcode' => $row->itemid,
                  'itemdetail' => $row->itemdetails,
                  'value' => $row->value,
                  'quantity' => $row->unit,
                  'total' => $row->total,
                  'totalbase' => NULL,
                  'aid' => NULL,
              ];
          }

          return $items;
      } catch (\Exception $e) {
          $this->logger->error('Error retrieving quotation details for serial @serial: @message', [
              '@serial' => $serial,
              '@message' => $e->getMessage(),
          ]);

          return [];
      }
  }

  /**
   * {@inheritdoc}
   */
  public function editDocument(array $data): array {

    // Allowed fields per document type.
    $allowed_fields = [
      'head',
      'allocation',
      'client',
      'date',
      'pcode',
      'bank_account',
      'comment',
    ];

    // Validate required parameters.
    if (empty($data['doc_type']) || !in_array($data['doc_type'], ['quotation', 'invoice', 'purchase'])) {
      throw new \InvalidArgumentException('Invalid or missing doc_type. Must be "quotation", "invoice", or "purchase".');
    }

    if (empty($data['doc_id']) || !is_numeric($data['doc_id'])) {
      throw new \InvalidArgumentException('Invalid or missing doc_id (numeric row ID required).');
    }

    $doc_type = $data['doc_type'];
    $doc_id = (int) $data['doc_id'];
    $table_name = 'ek_sales_' . $doc_type;

    // Fetch current record to check status and get serial.
    $query = "SELECT * FROM {" . $table_name . "} WHERE id=:id";
    $record = $this->extdb->query($query, [':id' => $doc_id])->fetchObject();

    if (!$record) {
      throw new \RuntimeException("Document not found in {$table_name} with ID={$doc_id}.");
    }

    // Determine editability based on document status (same logic as QuickEdit).
    $edit = TRUE;
    if ($doc_type == 'quotation' && $record->status == 2) {
      $edit = FALSE;
    }
    if (($doc_type == 'purchase' || $doc_type == 'invoice') && ($record->status > 1 || $record->lock == 1)) {
      $edit = FALSE;
    }

    // Build dynamic fields array from provided data only.
    $fields = [];
    $updated_field_names = [];
    $pcode_value = NULL;

    // Process each allowed field present in the request.
    foreach ($allowed_fields as $field) {
      if (!array_key_exists($field, $data)) {
        continue;
      }
      if ($data[$field] === NULL || $data[$field] === '') {
        continue;
      }

      // For non-editable documents, restrict to pcode only.
      if (!$edit && $field !== 'pcode') {
        continue;
      }

      switch ($field) {
        case 'head':
          $fields['head'] = (int) $data['head'];
          break;

        case 'allocation':
          $fields['allocation'] = (int) $data['allocation'];
          break;

        case 'client':
          $fields['client'] = (int) $data['client'];
          break;

        case 'date':
          $new_date = date('Y-m-d', strtotime($data['date']));
          $fields['date'] = $new_date;
          break;

        case 'pcode':
          $pcode_input = trim($data['pcode']);
          if (!empty($pcode_input)) {
            // Validate project code via project service if module exists.
            if ($this->moduleHandler->moduleExists('ek_projects')) {
              $p = explode(' ', $pcode_input);
              $pid = \Drupal::service('project.service')->getId($p[1] ?? $p[0]);
              if ($pid) {
                $pcode_value = trim($p[1] ?? $p[0]);
              } else {
                throw new \InvalidArgumentException("Unknown project code: {$data['pcode']}");
              }
            } else {
              $pcode_value = $pcode_input;
            }
          } else {
            // Default pcode based on doc type.
            if ($doc_type == 'quotation') {
              $pcode_value = '';
            } else {
              $pcode_value = 'n/a';
            }
          }
          $fields['pcode'] = $pcode_value;
          break;

        case 'bank_account':
          // Only applicable for invoice documents.
          if ($doc_type == 'invoice') {
            $fields['bank'] = (int) $data['bank_account'];
          }
          break;

        case 'comment':
          $fields['comment'] = Xss::filter($data['comment']);
          break;
      }

      $updated_field_names[] = $field;
    }

    if (empty($updated_field_names)) {
      return [
        'success' => FALSE,
        'message' => 'No valid fields to update.',
        'updated_fields' => [],
        'serial' => $record->serial,
      ];
    }

    // Perform the update.
    $update = $this->extdb->update($table_name)
      ->fields($fields)
      ->condition('serial', $record->serial)
      ->execute();

    // Update journal entries if finance module is enabled and relevant fields changed.
    if ($this->moduleHandler->moduleExists('ek_finance') && ($doc_type == 'invoice' || $doc_type == 'purchase')) {
      // If head changed, update journal company header and account.
      if (isset($fields['head'])) {
        $coSettings = new \Drupal\ek_admin\CompanySettings($fields['head']);
        if ($doc_type == 'invoice') {
          $account = $coSettings->get('asset_account', $record->currency);
        } else {
          $account = $coSettings->get('liability_account', $record->currency);
        }
        $journalType = ($doc_type == 'invoice') ? 'debit' : 'credit';
        $this->extdb->update('ek_journal')
          ->fields(['aid' => $account])
          ->condition('source', $doc_type)
          ->condition('type', $journalType)
          ->condition('reference', $doc_id)
          ->execute();
        $this->extdb->update('ek_journal')
          ->fields(['coid' => $fields['head']])
          ->condition('source', $doc_type)
          ->condition('reference', $doc_id)
          ->execute();
      }

      // If date changed, update journal date.
      if (isset($fields['date'])) {
        $this->extdb->update('ek_journal')
          ->fields(['date' => $fields['date']])
          ->condition('source', $doc_type)
          ->condition('reference', $doc_id)
          ->execute();
      }
    }

    // Invalidate cache tag for project pages.
    Cache::invalidateTags(['project_page_view']);

    // Notify project followers if linked to a project.
    if ($this->moduleHandler->moduleExists('ek_projects') && $pcode_value && $pcode_value != 'n/a') {
      if ($doc_type != 'quotation') {
        \Drupal::service('project.service')->status($pcode_value, 'awarded');
      }
      $pid = $this->extdb->query('SELECT id FROM {ek_project} WHERE pcode=:p', [':p' => $pcode_value])->fetchField();
      if ($pid) {
        $param = serialize([
          'id' => $pid,
          'field' => $doc_type . '_edit',
          'input' => $updated_field_names,
          'value' => $record->serial,
          'pcode' => $pcode_value,
        ]);
        \Drupal::service('project.service')->notify_user($param);
      }
    }

    return [
      'success' => TRUE,
      'message' => "The {$doc_type} document updated successfully.",
      'updated_fields' => $updated_field_names,
      'serial' => $record->serial,
    ];
  }

  /**
   * {@inheritdoc}
   */
  public function createQuotation(array $data) {

    // Company access, same list as the Quotation form.
    $company = AccessCheck::CompanyListByUid();

    if (empty($data['head']) || !is_numeric($data['head']) || !isset($company[(int) $data['head']])) {
      throw new \InvalidArgumentException('Invalid or missing head (company not accessible).');
    }
    $head = (int) $data['head'];

    if (!empty($data['allocation'])) {
      if (!is_numeric($data['allocation']) || !isset($company[(int) $data['allocation']])) {
        throw new \InvalidArgumentException('Invalid allocation (company not accessible).');
      }
      $allocation = (int) $data['allocation'];
    }
    elseif (count($company) == 1) {
      $allocation = (int) key($company);
    }
    else {
      $allocation = $head;
    }

    if (empty($data['client']) || !is_numeric($data['client'])) {
      throw new \InvalidArgumentException('Invalid or missing client (address book ID required).');
    }
    $client = (int) $data['client'];
    $sup = $this->extdb->select('ek_address_book', 'a')
      ->fields('a', ['shortname'])
      ->condition('id', $client)
      ->execute()
      ->fetchField();
    if ($sup === FALSE) {
      throw new \InvalidArgumentException("Unknown client ID={$client}.");
    }

    $date_input = $data['date'] ?? '';
    $date_object = \DateTime::createFromFormat('Y-m-d', (string) $date_input);
    if (!$date_object || $date_object->format('Y-m-d') !== $date_input) {
      throw new \InvalidArgumentException('Invalid or missing date. Format Y-m-d required.');
    }

    $currency = trim((string) ($data['currency'] ?? ''));
    if ($currency === '' || strlen($currency) > 5) {
      throw new \InvalidArgumentException('Invalid or missing currency.');
    }

    // Incoterm: name|rate, '0|0' when not applicable (as the form).
    $incoterm_name = trim((string) ($data['incoterm'] ?? '0'));
    if ($incoterm_name === '') {
      $incoterm_name = '0';
    }
    if ($incoterm_name !== '0') {
      if (!isset($data['incoterm_rate']) || !is_numeric($data['incoterm_rate'])) {
        throw new \InvalidArgumentException('Incoterm rate error: incoterm_rate must be numeric.');
      }
      $incoterm = Xss::filter($incoterm_name) . '|' . $data['incoterm_rate'];
    }
    else {
      $incoterm = '0|0';
    }

    // Tax: name|rate.
    $tax_name = trim((string) ($data['tax'] ?? ''));
    if ($tax_name !== '') {
      if (!isset($data['tax_rate']) || !is_numeric($data['tax_rate'])) {
        throw new \InvalidArgumentException('Tax value error: tax_rate must be numeric.');
      }
      $tax = Xss::filter($tax_name) . '|' . $data['tax_rate'];
    }
    else {
      $tax = '';
    }

    // Project reference.
    $pcode = '';
    $pcode_input = trim((string) ($data['pcode'] ?? ''));
    if ($pcode_input !== '' && $pcode_input !== 'n/a') {
      if ($this->moduleHandler->moduleExists('ek_projects')) {
        $p = explode(' ', $pcode_input);
        $pid = \Drupal::service('project.service')->getId($p[1] ?? $p[0]);
        if (!$pid) {
          throw new \InvalidArgumentException("Unknown project code: {$data['pcode']}");
        }
        $pcode = trim($p[1] ?? $p[0]);
      }
      else {
        $pcode = $pcode_input;
      }
    }

    $short = $this->extdb->select('ek_company', 'c')
      ->fields('c', ['short'])
      ->condition('id', $head)
      ->execute()
      ->fetchField();

    $serial = $this->generateQuotationSerial((string) $short, (string) $sup, $date_input);

    $fields = [
      'serial' => $serial,
      'head' => $head,
      'allocation' => $allocation,
      'status' => 0,
      'amount' => 0,
      'currency' => $currency,
      'date' => $date_input,
      'title' => Xss::filter($data['title'] ?? ''),
      'pcode' => $pcode,
      'comment' => Xss::filter($data['comment'] ?? ''),
      'client' => $client,
      'incoterm' => $incoterm,
      'tax' => $tax,
      'bank' => '',
      'principal' => '',
      'type' => $data['type'] ?? '',
    ];

    $id = $this->extdb->insert('ek_sales_quotation')
      ->fields($fields)
      ->execute();

    Cache::invalidateTags(['project_page_view']);

    return [
      'success' => TRUE,
      'message' => 'The quotation is recorded.',
      'id' => (int) $id,
      'serial' => $serial,
    ];
  }

  /**
   * Generate a new quotation serial, same logic as the Quotation form.
   *
   * @param string $short
   *   The company short name.
   * @param string $sup
   *   The client short name.
   * @param string $date
   *   The document date Y-m-d.
   *
   * @return string
   *   The new serial.
   */
  private function generateQuotationSerial(string $short, string $sup, string $date): string {
    $settings = new SalesSettings();
    $format = $settings->get('serialFormat');
    if (!is_array($format)) {
      $format = [];
    }
    if (empty($format['code'])) {
      $format['code'] = [1, 2, 3, 4, 5];
    }
    if (empty($format['increment']) || $format['increment'] < 1) {
      $format['increment'] = 1;
    }

    $type = 'QU';
    $date_code = substr($date, 2, 5);

    $count = $this->extdb->select('ek_sales_quotation', 'q')
      ->countQuery()
      ->execute()
      ->fetchField();
    $quid = (int) $count + 1 + (int) $format['increment'];

    // Prevent serial duplication after documents have been deleted.
    while ($this->serialSuffixExists($quid)) {
      $quid++;
    }

    $serial = '';
    foreach ($format['code'] as $v) {
      switch ($v) {
        case 1:
          $serial .= ucwords(str_replace('-', '', $short)) . '-';
          break;

        case 2:
          $serial .= $type . '-';
          break;

        case 3:
          $serial .= $date_code . '-';
          break;

        case 4:
          $serial .= ucwords(str_replace('-', '', $sup)) . '-';
          break;

        case 5:
          $serial .= $quid;
          break;
      }
    }

    return $serial;
  }

  /**
   * Check if a quotation serial ends with -{quid}.
   */
  private function serialSuffixExists(int $quid): bool {
    $found = $this->extdb->select('ek_sales_quotation', 'q')
      ->fields('q', ['id'])
      ->condition('serial', '%' . $this->extdb->escapeLike('-' . $quid), 'LIKE')
      ->range(0, 1)
      ->execute()
      ->fetchField();
    return $found !== FALSE;
  }

  /**
   * {@inheritdoc}
   */
  public function addQuotationItems(array $data) {

    $serial = trim((string) ($data['serial'] ?? ''));
    if ($serial === '') {
      throw new \InvalidArgumentException('Missing serial.');
    }
    if (empty($data['items']) || !is_array($data['items'])) {
      throw new \InvalidArgumentException('Missing items: a non-empty items array is required.');
    }

    $header = $this->extdb->select('ek_sales_quotation', 'q')
      ->fields('q', ['id', 'status', 'pcode'])
      ->condition('serial', $serial)
      ->execute()
      ->fetchObject();
    if (!$header) {
      throw new \RuntimeException("Quotation not found with serial={$serial}.");
    }
    if ($header->status == 2) {
      throw new \InvalidArgumentException('The quotation is locked and cannot be edited.');
    }

    $existing = $this->extdb->select('ek_sales_quotation_details', 'd')
      ->condition('serial', $serial)
      ->countQuery()
      ->execute()
      ->fetchField();
    $replace = !empty($data['replace']) && filter_var($data['replace'], FILTER_VALIDATE_BOOLEAN);

    if ($existing > 0 && !$replace) {
      throw new \InvalidArgumentException('Items already exist for this serial. Use "replace": true to replace them.');
    }

    // Current revision, kept when replacing (as the form).
    $revision = $this->extdb->select('ek_sales_quotation_details', 'd')
      ->fields('d', ['revision'])
      ->condition('serial', $serial)
      ->orderBy('revision', 'DESC')
      ->range(0, 1)
      ->execute()
      ->fetchField();
    $revision = ($revision === FALSE || $revision === NULL || $revision === '') ? 0 : $revision;

    // Validate and build all lines before any write.
    $values = [];
    $sum = 0;
    $z = 0;
    foreach (array_values($data['items']) as $index => $row) {
      $z++;
      $n = $index + 1;
      if (!is_array($row)) {
        throw new \InvalidArgumentException("Item {$n} is invalid.");
      }

      $description = trim((string) ($row['description'] ?? ''));
      $code = trim((string) ($row['itemid'] ?? ''));
      if ($description === '' && $code === '') {
        throw new \InvalidArgumentException("Item {$n} is empty.");
      }
      if (!isset($row['quantity']) || !is_numeric($row['quantity'])) {
        throw new \InvalidArgumentException("There is no quantity for item {$n}.");
      }
      if (!isset($row['value']) || !is_numeric($row['value'])) {
        throw new \InvalidArgumentException("There is no value for item {$n}.");
      }

      $itemId = '';
      $itemDetails = Xss::filter($description);

      if ($this->moduleHandler->moduleExists('ek_products')) {
        // If the item is in the DB, record its code only, else record input.
        if ($code !== '' && ItemData::item_description_bycode($code, 1)) {
          $itemId = $code;
          $itemDetails = '';
        }
        elseif ($description !== '') {
          $parts = explode(' ', $description);
          if (isset($parts[1])) {
            $itemCode = trim($parts[1]);
            if (ItemData::item_description_bycode($itemCode, 1)) {
              $itemId = $itemCode;
              $itemDetails = '';
            }
          }
        }
      }
      if ($itemId === '' && $itemDetails === '') {
        throw new \InvalidArgumentException("Item {$n}: unknown item code or empty description.");
      }

      $line = round($row['quantity'] * $row['value'], 2);
      $sum += $line;

      $values[] = [
        'serial' => $serial,
        'itemid' => $itemId,
        'itemdetails' => $itemDetails,
        'unit' => $row['quantity'],
        'value' => $row['value'],
        'weight' => isset($row['weight']) && is_numeric($row['weight']) ? (int) $row['weight'] : $z,
        'total' => $line,
        'opt' => !empty($row['tax']) ? 1 : 0,
        'revision' => $revision,
        'column_2' => Xss::filter($row['column_2'] ?? ''),
        'column_3' => Xss::filter($row['column_3'] ?? ''),
      ];
    }

    $transaction = $this->extdb->startTransaction();
    try {
      if ($existing > 0 && $replace) {
        $this->extdb->delete('ek_sales_quotation_details')
          ->condition('serial', $serial)
          ->execute();
      }

      $insert = $this->extdb->insert('ek_sales_quotation_details')
        ->fields(['serial', 'itemid', 'itemdetails', 'unit', 'value', 'weight', 'total', 'opt', 'revision', 'column_2', 'column_3']);
      foreach ($values as $record) {
        $insert->values($record);
      }
      $insert->execute();

      $this->extdb->update('ek_sales_quotation')
        ->fields(['amount' => $sum])
        ->condition('serial', $serial)
        ->execute();
    }
    catch (\Exception $e) {
      $transaction->rollBack();
      $this->logger->error('Error recording quotation items: @message', [
        '@message' => $e->getMessage(),
      ]);
      throw $e;
    }
    unset($transaction);

    Cache::invalidateTags(['project_page_view']);

    // Notify project followers if linked to a project.
    if ($this->moduleHandler->moduleExists('ek_projects') && $header->pcode && $header->pcode != 'n/a') {
      $pid = $this->extdb->select('ek_project', 'p')
        ->fields('p', ['id'])
        ->condition('pcode', $header->pcode)
        ->execute()
        ->fetchField();
      if ($pid) {
        $param = serialize([
          'id' => $pid,
          'field' => 'quotation_edit',
          'input' => ['items', 'amount'],
          'value' => $serial,
          'pcode' => $header->pcode,
        ]);
        \Drupal::service('project.service')->notify_user($param);
      }
    }

    return [
      'success' => TRUE,
      'message' => 'The quotation items are recorded.',
      'serial' => $serial,
      'items_count' => count($values),
      'amount' => $sum,
      'revision' => $revision,
    ];
  }

    /**
     * {@inheritdoc}
     */
    public function uploadSalesDocument($abid, $file_data, $folder = null, $comment = null) {
        try {
            // Validate address book exists
            $query = $this->extdb->select('ek_address_book', 'ab')
                ->fields('ab', ['id', 'name', 'type'])
                ->condition('ab.id', $abid);
            $ab = $query->execute()->fetchObject();

            if (!$ab) {
                return ['success' => FALSE, 'errors' => ['address_book' => 'Address book not found']];
            }

            // default folder
            if (!empty($folder) && !preg_match('/^[a-zA-Z0-9 _-]+$/', $folder)) {
                return ['success' => FALSE, 'errors' => ['folder' => 'Folder contains invalid characters']];
            } elseif (empty($folder)) {
                $folder = 'no folder';
            }

            // Validate file data
            if (empty($file_data['tmp_name']) || !file_exists($file_data['tmp_name'])) {
                return ['success' => FALSE, 'errors' => ['file' => 'No valid file provided']];
            }

            // Validate comment if provided
            if (!empty($comment) && !preg_match('/^[a-zA-Z0-9 _-]+$/', $comment)) {
                return ['success' => FALSE, 'errors' => ['comment' => 'Comment contains invalid characters']];
            }

            // Build destination directory
            $destination = "private://sales/documents/{$abid}"  ;  

            /** @var \Drupal\Core\File\FileSystemInterface $file_system */
            $file_system = \Drupal::service('file_system');
            $file_system->prepareDirectory($destination, FileSystemInterface::CREATE_DIRECTORY | FileSystemInterface::MODIFY_PERMISSIONS);

            // Move uploaded file to destination
            $filename = $file_data['name'];
            $destination_uri = $destination . '/' . $filename;

            // Handle duplicate filenames
            $counter = 0;
            $base_name = pathinfo($filename, PATHINFO_FILENAME);
            $extension = pathinfo($filename, PATHINFO_EXTENSION);
            while (file_exists($file_system->realpath($destination_uri))) {
                $counter++;
                $filename = $base_name . '_' . $counter . '.' . $extension;
                $destination_uri = $destination . '/' . $filename;
            }

            $uri = $file_system->copy($file_data['tmp_name'], $destination_uri, FileExists::Replace);

            if (!$uri) {
                return ['success' => FALSE, 'errors' => ['file' => 'Failed to save file']];
            }

            // Create file managed entry
            $file = File::create([
                'uri' => $uri,
                'uid' => \Drupal::currentUser()->id(),
                'filename' => $filename,
                'filesize' => filesize($file_data['tmp_name']),
                'filemime' => $file_data['type'] ?? mime_content_type($file_data['tmp_name']),
                'status' => FileInterface::STATUS_PERMANENT,
            ]);
            $file->save();

            /** @var \Drupal\file\FileUsage\FileUsageInterface $file_usage */
            $file_usage = \Drupal::service('file.usage');
            $file_usage->add($file, 'ek_sales', 'address_book_document', $file->id());

            // Insert record into ek_sales_documents
            
            $fields = [
                'abid' => $abid,
                'filename' => $filename,
                'uri' => $uri,
                'comment' => $comment,
                'date' => time(),
                'size' => $file->getSize(),
                'share' => 0,
                'deny' => 0,
                'folder' => $folder,
            ];

            $document_id = $this->extdb->insert('ek_sales_documents')
                ->fields($fields)
                ->execute();

            // Log the action
            $log = 'address book | ' .$abid . ' | ' . \Drupal::currentUser()->id() . ' | upload | ' . $filename;
            $this->logger->notice($log);

            return [
                'success' => TRUE,
                'document_id' => (int) $document_id,
                'filename' => $filename,
                'name' => $ab->name,
                'type' => $ab->type,
                'message' => 'Document uploaded successfully',
            ];

        } catch (\Exception $e) {
            $this->logger->error('Error uploading sales document: @message', [
                '@message' => $e->getMessage(),
            ]);
            return ['success' => FALSE, 'errors' => ['file' => 'Internal error uploading document']];
        }
    }


  /**
   * {@inheritdoc}
   */
  public function searchAllDocument($document_name) {
    try {
      $uid = \Drupal::currentUser()->id();
      $return = [];
      $document_name = trim($document_name);
      $key = '%' . $this->extdb->escapeLike($document_name) . '%';
      $query = $this->extdb->select('ek_address_book', 'ab');
      $query->fields('ab', ['name']);
      $query->leftJoin('ek_sales_documents', 's', 's.abid = ab.id');
      $query->fields('s', ['id', 'filename','comment','folder', 'date', 'size']);
      $query->distinct();
      $query->condition('s.filename', $key, 'LIKE');

      $results = $query->execute();
      $count = 0;
      while ($result = $results->fetchObject()) {
        if (
          !empty($result->id)
          // insert access filter to module ?
        ) {
          $filename = htmlspecialchars($result->filename, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
          $return[] = [
            'id' => $result->id,
            'filename' => $filename,
            'date' => date('Y-m-d', $result->date),
            'size' => $result->size,
            'client' => $result->name,
            'folder' => $result->folder,
            'comment' => $result->comment,
          ];
          $count++;
        }
      }

      return [
          'success' => TRUE,
          'message' => $return,
          'count' => $count
      ];
      

    }
    catch (\Exception $e) { dpm($e->getMessage());
      $this->logger->error('Error searching sales documents: @message', [
        '@message' => $e->getMessage(),
      ]);
      throw new \RuntimeException('Unable to search sales documents.', 0, $e);
    }

  }

    /**
     * {@inheritdoc}
     */
    public function getTaskAlertsBySerial(string $source, array $serials, int $uid = 0) {
        $alerts = [];

        if (empty($serials)) {
            return $alerts;
        }

        $tables = [
            'purchase' => 'ek_sales_purchase_tasks',
            'invoice' => 'ek_sales_invoice_tasks',
        ];

        if (!isset($tables[$source])) {
            return $alerts;
        }

        if ($uid === 0) {
            $uid = (int) \Drupal::currentUser()->id();
        }

        $now = time();
        $query = $this->extdb->select($tables[$source], 't');
        $query->fields('t', ['serial', 'end', 'completion_rate']);
        $query->condition('t.uid', $uid, '=');
        $query->condition('t.serial', $serials, 'IN');
        $data = $query->execute();

        while ($row = $data->fetchObject()) {
            $serial = $row->serial;
            if (!isset($alerts[$serial])) {
                $alerts[$serial] = ['open' => 0, 'expired' => 0];
            }

            // Completed tasks do not raise an alert.
            if ((int) $row->completion_rate >= 100) {
                continue;
            }

            $alerts[$serial]['open']++;
            $end = (int) $row->end;
            if ($end > 0 && $end < $now) {
                $alerts[$serial]['expired']++;
            }
        }

        return $alerts;
    }
}
