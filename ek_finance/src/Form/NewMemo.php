<?php

namespace Drupal\ek_finance\Form;

use Drupal\Core\Cache\Cache;
use Drupal\user\Entity\User;
use Drupal\ek_address_book\AddressBookData;
use Drupal\Core\Ajax\AjaxResponse;
use Drupal\Core\Ajax\AppendCommand;
use Drupal\Core\Ajax\InvokeCommand;
use Drupal\Core\Database\Database;
use Drupal\Core\Extension\ModuleHandler;
use Drupal\Core\File\FileSystemInterface;
use Drupal\Core\Form\FormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Url;
use Drupal\Component\Utility\Bytes;
use Drupal\Component\Utility\Environment;
use Drupal\Component\Utility\Xss;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Drupal\ek_admin\Access\AccessCheck;
use Drupal\ek_finance\AidList;
use Drupal\ek_finance\CurrencyData;
use Drupal\ek_finance\FinanceSettings;

/**
 * Provides a form to create and edit finance memo.
 */
class NewMemo extends FormBase {


  protected $moduleHandler;
  protected $settings;
  protected $rounding;

  /**
   * @param \Drupal\Core\Extension\ModuleHandler $module_handler
   *   The module handler.
   */
  public function __construct(ModuleHandler $module_handler) {
    $this->moduleHandler = $module_handler;
    $this->settings = new FinanceSettings();
    $this->rounding = (!NULL == $this->settings->get('rounding')) ? $this->settings->get('rounding') : 2;
  }

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container) {
    return new static(
              $container->get('module_handler')
      );
  }

  /**
   * {@inheritdoc}
   */
  public function getFormId() {
    return 'ek_finance_new_memo';
  }

  /**
   * {@inheritdoc}
   */
  public function buildForm(array $form, FormStateInterface $form_state, $id = NULL, $category = NULL, $tempSerial = NULL, $clone = FALSE) {
    $CurrencyOptions = CurrencyData::listcurrency(1);
    $baseCurrency = $this->settings->get('baseCurrency');

    if (isset($id) && $id != NULL) {

      // Edit existing memo.
      $chart = $this->settings->get('chart');
      $baseCurrency = $this->settings->get('baseCurrency');
      $n = 0;

      $query = Database::getConnection('external_db', 'external_db')
        ->select('ek_expenses_memo', 'memo');
      $query->fields('memo');
      $query->condition('id', $id);
      $data = $query->execute()->fetchObject();

      $query = Database::getConnection('external_db', 'external_db')
        ->select('ek_expenses_memo_list', 'details');
      $query->fields('details');
      $query->condition('serial', $data->serial);
      $query->orderBy('id');
      $detail = $query->execute();

      if ($clone == FALSE) {
        $date = $data->date;
        $form['edit_memo'] = [
          '#type' => 'item',
          '#markup' => $this->t('Memo ref. @p', ['@p' => $data->serial]),
        ];
        $form['serial'] = [
          '#type' => 'hidden',
          '#value' => $data->serial,
        ];
        $form['id'] = [
          '#type' => 'hidden',
          '#value' => $id,
        ];
      }
      else {
        $date = date('Y-m-d');
        $form['edit_memo'] = [
          '#type' => 'item',
          '#markup' => $this->t('Clone ref. @p', ['@p' => $data->serial]),
        ];
        $form['new_memo'] = [
          '#type' => 'hidden',
          '#value' => 2,
        ];
        $form['serial'] = [
          '#type' => 'hidden',
          '#value' => $data->serial,
        ];
        $form['id'] = [
          '#type' => 'hidden',
          '#value' => $id,
        ];
      }

      if (!$form_state->get('num_items')) {
        $form_state->set('num_items', 0);
      }

      if (!$form_state->getValue('currency')) {
        $form_state->setValue('currency', $data->currency);
      }

      if ($category == 'internal') {
        $AidOptions = AidList::listaid($data->entity, [$chart['expenses'], $chart['other_expenses']], 1);
      }
      else {
        $AidOptions = AidList::listaid($data->entity_to, [$chart['expenses'], $chart['other_expenses']], 1);
      }

      if ($category == 'personal' && $this->settings->get('authorizeMemo') == 1) {
        $auth_user = explode('|', $data->auth);
        $this->authorizer = $auth_user[1];
        // Use flag to control form display options when opened by authorizer. Authorizer can't edit all data.
        if (\Drupal::currentUser()->id() == $auth_user[1]) {
          $authorizer = TRUE;
        }
        else {
          $authorizer = FALSE;
        }
      }
      else {
        $authorizer = FALSE;
      }
    }
    else {
      // New.
      $form['new_memo'] = [
        '#type' => 'hidden',
        '#value' => 1,
      ];
      $date = date('Y-m-d');
      $grandtotal = 0;
      $n = 0;
      $AidOptions = $form_state->get('AidOptions');
      $detail = NULL;
      $data = NULL;
    }

    $form['tempSerial'] = [
          // Used for file uploaded.
      '#type' => 'hidden',
      '#default_value' => $tempSerial,
      '#id' => 'tempSerial',
    ];

    $url = Url::fromRoute('ek_finance_manage_list_memo_' . $category, [], [])->toString();
    $form['back'] = [
      '#type' => 'item',
      '#markup' => $this->t('<a href="@url">List</a>', ['@url' => $url]),
    ];

    //
    // Options
    // .
    $form['options'] = [
      '#type' => 'details',
      '#title' => $this->t('Options'),
      '#open' => isset($id) || ($form_state->get('num_items') > 0) ? FALSE : TRUE,
    ];

    if ($category == 'internal') {
      $type = [1 => "Internal invoice", 2 => "Purchase", 3 => "Claim", 4 => "Advance"];
      $type_select = NULL;
    }
    else {
      $type = [5 => "Personal claim"];
      $type_select = 5;
    }

    $form['options']['category'] = [
      '#type' => 'select',
      '#size' => 1,
      '#options' => $type,
      '#required' => TRUE,
      '#default_value' => $data->category ?? $type_select,
      '#title' => $this->t('Memo type'),
    ];

    if ($this->settings->get('companyMemo') == 1) {
      $company = AccessCheck::CompanyListByUid();
    }
    else {
      $company = AccessCheck::CompanyList();
    }
    if ($category != 'internal') {
      if (\Drupal::currentUser()->hasPermission('admin_memos')) {
        $entity = AccessCheck::listUsers();
      }
      else {
        $entity = [
          \Drupal::currentUser()->id() => \Drupal::currentUser()->getAccountName(),
        ];
        $data->entity = \Drupal::currentUser()->id();
      }
    }
    else {
      $entity = $company;
    }

    $form['options']['entity'] = [
      '#type' => 'select',
      '#size' => 1,
      '#options' => $entity,
      '#required' => TRUE,
      '#default_value' => $data->entity ?? NULL,
      '#title' => $this->t('From entity'),
      '#prefix' => "<div class='table'><div class='row'><div class='cell'>",
      '#suffix' => '</div>',
    ];

    $form['options']['entity_to'] = [
      '#type' => 'select',
      '#size' => 1,
      '#options' => $company,
      '#required' => TRUE,
      '#default_value' => $data->entity_to ?? NULL,
      '#title' => $this->t('To entity'),
      '#prefix' => "<div class='cell'>",
      '#suffix' => '</div></div></div>',
    ];

    if ($this->moduleHandler->moduleExists('ek_address_book')) {
      $client = [0 => $this->t('not applicable')];
      $client += AddressBookData::addresslist();

      if (!empty($client)) {
        $form['options']['client'] = [
          '#type' => 'select',
          '#size' => 1,
          '#options' => $client,
          '#required' => TRUE,
          '#default_value' => $data->client ?? NULL,
          '#title' => $this->t('Client or supplier'),
          '#attributes' => ['style' => ['width:300px;']],
        ];
      }
      else {
        $link = Url::fromRoute('ek_address_book.new', [])->toString();

        $form['options']['client'] = [
          '#markup' => $this->t("You do not have any <a title='create' href='@cl'>client</a> in your record.", ['@cl' => $link]),
          '#default_value' => 0,
        ];
      }
    }
    else {
      $form['options']['client'] = [
        '#markup' => $this->t('You do not have any client or supplier list.'),
        '#default_value' => 0,
      ];
    }

    $form['options']['date'] = [
      '#type' => 'date',
      '#id' => 'edit-from',
      '#size' => 12,
      '#required' => TRUE,
      '#default_value' => $date,
      '#title' => $this->t('date'),
      '#prefix' => "<div class='table'><div class='row'><div class='cell'>",
      '#suffix' => '</div>',
    ];

    $form['options']['mission'] = [
      '#type' => 'textfield',
      '#size' => 30,
      '#required' => TRUE,
      '#default_value' => $data->mission ?? NULL,
      '#title' => $this->t('Memo object'),
      '#prefix' => "<div class='cell'>",
      '#suffix' => '</div></div></div>',
    ];

    if ($this->moduleHandler->moduleExists('ek_projects')) {
      // Project.
      $form['options']['pcode'] = [
        '#type' => 'select',
        '#size' => 1,
        '#options' => \Drupal::service('project.service')->listprojects(0),
        '#required' => TRUE,
        '#default_value' => $data->pcode ?? NULL,
        '#title' => $this->t('Project'),
        '#attributes' => ['style' => ['width:250px;']],
      ];
    }
    else {
      $form['options']['pcode'] = [
        '#type' => 'textfield',
        '#size' => 30,
        '#required' => FALSE,
        '#default_value' => $data->pcode ?? NULL,
        '#title' => $this->t('Project tag'),
      ];
    }
    $form['options']['currency'] = [
      '#type' => 'select',
      '#size' => 1,
      '#options' => $CurrencyOptions,
      '#required' => TRUE,
      '#default_value' => $data->currency ?? NULL,
      '#title' => $this->t('currency'),
      '#prefix' => "<div class='table'><div class='row'><div class='cell'>",
      '#suffix' => '</div>',
    ];

    $form['options']['budget'] = [
      '#type' => 'radios',
      '#options' => ['1' => $this->t('yes'), '0' => $this->t('no')],
      '#default_value' => $data->budget ?? NULL,
      '#attributes' => ['title' => $this->t('budget')],
      '#title' => $this->t('Budgeted'),
      '#prefix' => "<div class='cell'>",
      '#suffix' => '</div>',
    ];

    $form['options']['refund'] = [
      '#type' => 'checkbox',
      '#default_value' => $data->refund ?? 0,
      '#attributes' => ['title' => $this->t('action')],
      '#description' => $this->t('Refund'),
      '#prefix' => "<div class='cell'>",
      '#suffix' => '</div>',
    ];

    $form['options']['invoice'] = [
      '#type' => 'checkbox',
      '#default_value' => $data->invoice ?? 0,
      '#attributes' => ['title' => $this->t('action')],
      '#description' => $this->t('Invoice client'),
      '#prefix' => "<div class='cell'>",
      '#suffix' => '</div></div></div>',
    ];

    $form['options']['comment'] = [
      '#type' => 'textarea',
      '#rows' => 1,
      '#default_value' => $data->comment ?? NULL,
      '#attributes' => ['placeholder' => $this->t('comment')],
    ];

    //
    // Authorization
    // .
    if ($category == 'personal' && $this->settings->get('authorizeMemo') == 1) {
      $user_name = '';
      if (isset($auth_user)) {
        $query = Database::getConnection()
          ->select('users_field_data', 'users');
        $query->fields('users', ['name']);
        $query->condition('uid', $auth_user[1]);
        $user_name = $query->execute()->fetchField();
      }

      $form['autho'] = [
        '#type' => 'details',
        '#title' => $this->t('Authorization'),
        '#open' => TRUE,
      ];

      $form['autho']['user'] = [
        '#type' => 'textfield',
        '#size' => 30,
        '#required' => TRUE,
        '#default_value' => $user_name,
        '#title' => $this->t('Authorizer'),
        '#autocomplete_route_name' => 'ek_admin.user_autocomplete',
      ];

      if (isset($id) && $id != NULL) {
        // Implement authorization.
        if ($auth_user[1] == \Drupal::currentUser()->id() || \Drupal::currentUser()->hasPermission('admin_memos')) {
          // Authorizer need to approve.
          $form['autho']['action'] = [
            '#type' => 'radios',
            '#options' => ['read' => $this->t('read only (no action taken)'), 1 => $this->t('request more data or receipts'), 2 => $this->t('authorize'), 3 => $this->t('reject')],
            '#default_value' => $auth_user[0],
            '#attributes' => ['title' => $this->t('action')],
            '#title' => $this->t('Authorization'),
          ];
        }
        elseif (\Drupal::currentUser()->id() == $data->entity) {
          // Display status to owner.
          $action = [0 => $this->t('not required'), 1 => $this->t('pending approval'), 2 => $this->t('authorized'), 3 => $this->t('rejected')];
          $form['autho']['info'] = [
            '#type' => 'item',
            '#markup' => $this->t('Authorization status') . ': ' . $action[$auth_user[0]],
          ];

          $form['autho']['action'] = [
            '#type' => 'hidden',
            '#value' => $auth_user[0],
          ];
        }
      }
    }

    //
    // Items
    // .
    $form['items'] = [
      '#type' => 'details',
      '#title' => $this->t('Items'),
      '#open' => TRUE,
    ];

    $form['items']['actions']['add'] = [
      '#type' => 'submit',
      '#value' => $this->t('Add item'),
      '#submit' => [[$this, 'addForm']],
      '#limit_validation_errors' => [['category'], ['entity'], ['entity_to'], ['itemTable']],
      '#attributes' => ['class' => ['button--add']],
    ];

    $header = [
      'account' => [
        'data' => $this->t('Account'),
      ],
      'description' => [
        'data' => $this->t('Description'),
        'class' => [RESPONSIVE_PRIORITY_MEDIUM],
      ],
      'amount' => [
        'data' => $this->t('Amount'),
      ],
      'receipt' => [
        'data' => $this->t('Receipt'),
      ],
      'delete' => [
        'data' => $this->t('Delete'),
      ],
    ];

    $form['items']['itemTable'] = [
      '#tree' => TRUE,
      '#type' => 'table',
      '#header' => $header,
      '#attributes' => ['id' => 'itemTable'],
      '#empty' => '',
    ];

    $rows = $form_state->getValue('itemTable') ?? [];
    if (isset($detail)) {
      // Edition mode
      // list current items.
      $grandtotal = 0;
      while ($d = $detail->fetchObject()) {
        $n++;
        $grandtotal += $d->amount;
        $rowClass = (isset($rows[$n]) && isset($rows[$n]['delete'])
          && $rows[$n]['delete'] == 1) ? 'delete' : 'current';

        $form['items']['itemTable'][$n] = [
          '#attributes' => ['id' => $n, 'class' => [$rowClass]],
          'account' => [
            '#id' => 'account-' . $n,
            '#type' => 'select',
            '#size' => 1,
            '#options' => $AidOptions,
            '#attributes' => ['style' => ['width:110px;']],
            '#default_value' => $d->aid,
            '#required' => TRUE,
          ],
          'description' => [
            '#id' => 'description-' . $n,
            '#type' => 'textfield',
            '#size' => 38,
            '#maxlength' => 200,
            '#attributes' => ['placeholder' => $this->t('description')],
            '#default_value' => $d->description,
            '#required' => TRUE,
          ],
          'amount' => [
            '#id' => 'amount' . $n,
            '#type' => 'textfield',
            '#size' => 12,
            '#maxlength' => 30,
            '#attributes' => ['placeholder' => $this->t('amount'), 'class' => ['amount']],
            '#default_value' => number_format($d->amount, $this->rounding),
            '#required' => TRUE,
          ],
          'receipt' => [
            '#id' => 'receipt-' . $n,
            '#type' => 'textfield',
            '#size' => 10,
            '#maxlength' => 100,
            '#attributes' => ['placeholder' => $this->t('ref')],
            '#default_value' => $d->receipt,
          ],
          'delete' => [
            '#id' => 'del' . $n,
            '#type' => 'checkbox',
            '#default_value' => 0,
            '#attributes' => [
              'title' => $this->t('delete'),
              'onclick' => "jQuery('#" . $n . "').toggleClass('delete');",
              'class' => ['amount'],
            ],
          ],
        ];
      }
    } // details of current records

    if (isset($detail)) {
      // Reset the new rows items.
      $max = $form_state->get('num_items') + $n;
      $n++;
    }
    else {
      $max = $form_state->get('num_items');
      $n = 1;
    }

    for ($i = $n; $i <= $max; $i++) {
      $amount = $rows[$i]['amount'] ?? NULL;
      if (is_numeric(str_replace(',', '', (string) $amount))) {
        $grandtotal += (float) str_replace(',', '', (string) $amount);
      }
      $n++;
      $form['items']['itemTable'][$i] = [
        '#attributes' => ['id' => $i],
        'account' => [
          '#id' => 'account-' . $i,
          '#type' => 'select',
          '#size' => 1,
          '#options' => $AidOptions,
          '#default_value' => $rows[$i]['account'] ?? NULL,
          '#attributes' => ['style' => ['width:110px;']],
          '#required' => TRUE,
        ],
        'description' => [
          '#id' => 'description-' . $i,
          '#type' => 'textfield',
          '#size' => 38,
          '#maxlength' => 200,
          '#default_value' => $rows[$i]['description'] ?? NULL,
          '#attributes' => ['placeholder' => $this->t('description')],
          '#required' => TRUE,
        ],
        'amount' => [
          '#id' => 'amount' . $i,
          '#type' => 'textfield',
          '#size' => 12,
          '#maxlength' => 30,
          '#default_value' => $rows[$i]['amount'] ?? NULL,
          '#attributes' => ['placeholder' => $this->t('amount'), 'class' => ['amount']],
          '#required' => TRUE,
        ],
        'receipt' => [
          '#id' => 'receipt-' . $i,
          '#type' => 'textfield',
          '#size' => 10,
          '#maxlength' => 100,
          '#default_value' => $rows[$i]['receipt'] ?? NULL,
          '#attributes' => ['placeholder' => $this->t('ref')],
        ],
        'delete' => [
          '#type' => 'item',
        ],
      ];
    }

    $form['items']['count'] = [
      '#type' => 'hidden',
      '#value' => $n - 1,
      '#attributes' => ['id' => 'itemsCount'],
    ];

    if (($form_state->get('num_items') && $form_state->get('num_items') > 0) || isset($detail)) {
      if (isset($id) && $baseCurrency != $data->currency) {
        $c = CurrencyData::currencyRates();
        $converted = round($grandtotal / $c[$data->currency], $this->rounding) . " " . $baseCurrency;
      }
      else {
        $converted = '';
      }
      $n++;
      $form['items']['itemTable'][$n] = [
        '#attributes' => ['id' => $n],
        'account' => [
          '#type' => 'item',
          '#markup' => $this->t('Total'),
        ],
        'description' => [
          '#type' => 'hidden',
          '#value' => 'total',
        ],
        'amount' => [
          '#id' => 'grandTotal',
          '#type' => 'textfield',
          '#size' => 12,
          '#maxlength' => 50,
          '#value' => isset($grandtotal) ? number_format($grandtotal, $this->rounding) : 0,
          '#attributes' => ['placeholder' => $this->t('total'), 'readonly' => 'readonly', 'class' => ['amount']],
        ],
        'receipt' => [
          '#type' => 'item',
          '#markup' => "<div id='convertedValue' class='badge'>" . $converted . "</div>",
        ],
        'delete' => [
          '#type' => 'item',
        ],
      ];

      if ($form_state->get('num_items') > 0) {
        $form['items']['remove'] = [
          '#type' => 'submit',
          '#value' => $this->t('remove last item'),
          '#limit_validation_errors' => [],
          '#submit' => [[$this, 'removeForm']],
          '#attributes' => ['class' => ['button--remove']],
        ];
      }
    }

    //
    // Attachments
    // .
    $form['attach'] = [
      '#type' => 'details',
      '#title' => $this->t('Attachments'),
      '#open' => TRUE,
    ];

    // File is not managed by Drupal.
    $extensions = 'png jpeg jpg';
    $max_bytes = Environment::getUploadMaxSize();
    $max_filesize = Bytes::toNumber($max_bytes);
    $upload_doc = ['FileExtension' => ['extensions' => $extensions], 'FileSizeLimit' => ['fileLimit' => $max_filesize]];
    $form['attach']['upload_doc'] = [
      '#type' => 'file',
      '#title' => $this->t('Select file'),
      '#upload_validators' => $upload_doc,
      '#prefix' => '<div class="container-inline">',
    ];

    $form['attach']['upload'] = [
      '#id' => 'upbuttonid',
      '#type' => 'button',
      '#value' => $this->t('Attach'),
      '#suffix' => '</div>',
      '#ajax' => [
        'callback' => [$this, 'uploadFile'],
        'wrapper' => 'new_attachments',
        'effect' => 'fade',
        'method' => 'append',
      ],
    ];

    $form['attach']['attach_new'] = [
      '#type' => 'container',
      '#attributes' => [
        'id' => 'attachments',
        'class' => 'table',
      ],
    ];

    $form['attach']['attach_error'] = [
      '#type' => 'container',
      '#attributes' => [
        'id' => 'error',
      ],
    ];

    $form['actions'] = ['#type' => 'actions'];
    $form['actions']['record'] = [
      '#type' => 'submit',
      '#value' => $this->t('Record'),
      '#attributes' => ['class' => ['button--record']],
    ];

    if ($clone == TRUE) {
      // Do not display current cloned memo attachements.
      $form['#attached'] = [
        'drupalSettings' => ['id' => 0, 'serial' => $tempSerial, 'currencies' => CurrencyData::currencyRates(), 'baseCurrency' => $baseCurrency],
        'library' => ['ek_finance/ek_finance.memo_form'],
      ];
    }
    else {
      $form['#attached'] = [
        'drupalSettings' => ['id' => $id, 'serial' => $tempSerial, 'currencies' => CurrencyData::currencyRates(), 'baseCurrency' => $baseCurrency],
        'library' => ['ek_finance/ek_finance.memo_form'],
      ];
    }

    return $form;
  }

  /**
   * Callback to Add item to form.
   */
  public function addForm(array &$form, FormStateInterface $form_state) {
    if (!$form_state->get('num_items')) {
      $form_state->set('num_items', 1);
    }
    else {
      $c = $form_state->get('num_items') + 1;
      $form_state->set('num_items', $c);
    }

    $chart = $this->settings->get('chart');
    if ($form_state->getValue('category') < 5) {
      $form_state->set('AidOptions', AidList::listaid($form_state->getValue('entity'), [$chart['expenses'], $chart['other_expenses']], 1));
    }
    else {
      $form_state->set('AidOptions', AidList::listaid($form_state->getValue('entity_to'), [$chart['expenses'], $chart['other_expenses']], 1));
    }

    $form_state->setRebuild();
  }

  /**
   * Callback to Remove item to form.
   */
  public function removeForm(array &$form, FormStateInterface $form_state) {
    $c = $form_state->get('num_items') - 1;
    $form_state->set('num_items', $c);
    $form_state->setRebuild();
  }

  /**
   * Callback for the ajax upload file.
   */
  public function uploadFile(array &$form, FormStateInterface $form_state) {

    // Upload.
    $response = new AjaxResponse();
    $clear = new InvokeCommand('#error', "html", [""]);
    $response->addCommand($clear);
    // Collect errors from messenger service.
    $messenger = \Drupal::messenger();
    $error_messages = $messenger->messagesByType('error');
    if (!empty($error_messages)) {
      foreach ($error_messages as $msg) {
        $response->addCommand(new AppendCommand('#error', "<div class='messages messages--error'>" . $msg . "</div>"));
      }
      $messenger->deleteByType('error');
      return $response;
    }

    if ($file = $form_state->get('upload_doc')) {
      $dir = "private://finance/memos";
      \Drupal::service('file_system')->prepareDirectory($dir, FileSystemInterface::CREATE_DIRECTORY | FileSystemInterface::MODIFY_PERMISSIONS);
      $dest = $dir . '/' . $file->getFilename();
      $uri = \Drupal::service('file_system')->copy($file->getFileUri(), $dest);

      $fields = [
        'serial' => $form_state->getValue('tempSerial'),
        'uri' => $uri,
        'doc_date' => time(),
      ];

      $insert = Database::getConnection('external_db', 'external_db')
        ->insert('ek_expenses_memo_documents')->fields($fields)->execute();

      if ($insert) {
        $field = "upload_doc";
        $form_state->set($field, '');
      }
      else {
        $msg = "<div aria-label='Error message' class='messages messages--error'>"
                        . $this->t('Error') . "</div>";
        $response->addCommand(new AppendCommand('#error', $msg));
      }

      return $response;

    }
  }

  /**
   * {@inheritdoc}
   */
  public function validateForm(array &$form, FormStateInterface $form_state) {

    // Input used to update values set by user
    // validate authorizer.
    if ($form_state->getValue('user')) {
      $query = Database::getConnection()
        ->select('users_field_data', 'users');
      $query->fields('users', ['uid']);
      $query->condition('name', $form_state->getValue('user'));
      $uid = $query->execute()->fetchField();

      if (!$uid || ($uid == \Drupal::currentUser()->id() && $uid != $this->authorizer)) {
        $form_state->setErrorByName("user", $this->t('Authorizer is not valid or unknowned'));
      }
      else {
        // Save data for submission.
        $form_state->setValue('user_uid', $uid);
      }
    }
    $triggering_element = $form_state->getTriggeringElement();
    // Enforce data input.
    if ($triggering_element['#id'] != 'edit-add' && $form_state->getValue('new_memo') == '1' &&
              !$form_state->get('num_items')) {
      $form['options']['#open'] = FALSE;
      $form_state->setErrorByName("add", $this->t('No data'));
    }

    $rows = $form_state->getValue('itemTable');
    if (!empty($rows)) {
      foreach ($rows as $key => $row) {
        /**/
        if ($row['description'] != 'total') {
          if (!is_numeric(str_replace(',', '', $row["amount"]))) {
            $form['options']['#open'] = FALSE;
            $form_state->setErrorByName("itemTable][$key][amount", $this->t('there is no value for item @n', ['@n' => $key]));
          }

          // Validate account.
          // @todo
        }
      }
    }

    $field = "upload_doc";
    if (!empty($form['attach'][$field]['#value'])) {
      $file = _file_save_upload_from_form($form['attach'][$field], $form_state, 0);
      if ($file) {
        if ($errors = $form_state->getErrors()) {
          foreach ($errors as $error) {
            $form_state->setErrorByName($field, $error);
          }
          $file->delete();
        }
        else {
          $form_state->set($field, $file);
        }
      }
      else {
        $form_state->setErrorByName($field, $this->t('File upload failed'));
      }
    }
  }

  /**
   * {@inheritdoc}
   */
  public function submitForm(array &$form, FormStateInterface $form_state) {
    $edit = FALSE;
    if ($form_state->getValue('new_memo') == 1 || $form_state->getValue('new_memo') == 2) {
      // Create new serial No.
      $iid = Database::getConnection('external_db', 'external_db')
        ->query("SELECT count(id) from {ek_expenses_memo}")
        ->fetchField();
      $iid++;

      $query = Database::getConnection('external_db', 'external_db')
        ->select('ek_company', 'co');
      $query->fields('co', ['short']);
      $query->condition('id', $form_state->getValue('entity_to'));
      $short = $query->execute()->fetchField();

      $date = substr($form_state->getValue('date'), 2, 5);
      $serial = ucwords(str_replace('-', '', $short)) . "-EM-" . $date . "-" . $iid;
    }
    else {
      // Edit.
      $edit = TRUE;
      $serial = $form_state->getValue('serial');
      $delete = Database::getConnection('external_db', 'external_db')
        ->delete('ek_expenses_memo_list')->condition('serial', $serial)
        ->execute();
      $query = Database::getConnection('external_db', 'external_db')
        ->select('ek_expenses_memo', 'memo');
      $query->fields('memo', ['id']);
      $query->condition('serial', $serial);
      $iid = $query->execute()->fetchField();
    }

    $currencyRate = CurrencyData::rate($form_state->getValue('currency'));
    if ($currencyRate == 0 || $currencyRate == NULL) {
      $currencyRate = 1;
    }

    // Items.
    $line = 0;
    $total = 0;
    $rows = $form_state->getValue('itemTable');
    foreach ($rows as $key => $row) {
      if ($row["delete"] != 1 && $row['description'] != 'total') {
        $item = Xss::filter($row['description']);
        $amount = str_replace(',', '', $row['amount']);
        $linebase = (round($amount / $currencyRate, $this->rounding));
        $total = $total + $amount;

        if ($row['account'] == NULL) {
          $aid = 0;
        }
        else {
          $aid = $row['account'];
        }

        $fields = [
          'serial' => $serial,
          'aid' => $aid,
          'description' => $item,
          'amount' => $amount,
          'value_base' => $linebase,
          'receipt' => Xss::filter($row['receipt']),
        ];

        $insert = Database::getConnection('external_db', 'external_db')
          ->insert('ek_expenses_memo_list')
          ->fields($fields)
          ->execute();
      }
    }

    if ($form_state->getValue('pcode') == '') {
      $pcode = 'n/a';
    }
    else {
      $pcode = $form_state->getValue('pcode');
    }

    if ($form_state->getValue('category') == 5 && $this->settings->get('authorizeMemo') == 1) {
      $uid = $form_state->getValue('user_uid');

      if (!$form_state->getValue('action')) {
        $auth = '1|' . $uid;
      }
      else {
        switch ($form_state->getValue('action')) {
          case 'read':
            $auth = Database::getConnection('external_db', 'external_db')
              ->query('SELECT auth from {ek_expenses_memo} where serial=:s', [':s' => $serial])
              ->fetchField();
            break;

          case 1:
          case 2:
          case 3:
            $auth = $form_state->getValue('action') . '|' . $uid;
            break;
        }
      }
    }
    else {
      $auth = '0|0';
    }

    $fields1 = [
      'serial' => $serial,
      'category' => $form_state->getValue('category'),
      'entity' => $form_state->getValue('entity'),
      'entity_to' => $form_state->getValue('entity_to'),
      'client' => $form_state->getValue('client'),
      'pcode' => $pcode,
      'mission' => Xss::filter($form_state->getValue('mission')),
      'budget' => $form_state->getValue('budget'),
      'refund' => $form_state->getValue('refund'),
      'invoice' => $form_state->getValue('invoice'),
      'date' => $form_state->getValue('date'),
      'status' => '0',
      'value' => $total,
      'currency' => $form_state->getValue('currency'),
      'value_base' => round($total / $currencyRate, $this->rounding),
      'amount_paid' => 0,
      'amount_paid_base' => 0,
      'comment' => Xss::filter($form_state->getValue('comment')),
      'reconcile' => 0,
      'post' => 0,
      'auth' => $auth,
    ];

    if ($form_state->getValue('new_memo') && ($form_state->getValue('new_memo') == 1 || $form_state->getValue('new_memo') == 2)) {
      $insert = Database::getConnection('external_db', 'external_db')->insert('ek_expenses_memo')
        ->fields($fields1)
        ->execute();
      $reference = $insert;
    }
    else {
      $update = Database::getConnection('external_db', 'external_db')->update('ek_expenses_memo')
        ->fields($fields1)
        ->condition('serial', $serial)
        ->execute();
      $reference = $iid;
    }

    if (isset($insert) || isset($update)) {
      \Drupal::messenger()->addStatus(t('The memo is recorded'));
    }

    // Update the documents table.
    Database::getConnection('external_db', 'external_db')->update('ek_expenses_memo_documents')
      ->fields(['serial' => $serial])
      ->condition('serial', $form_state->getValue('tempSerial'))
      ->execute();
    $params = [];
    if ($form_state->getValue('category') == 5 && $this->settings->get('authorizeMemo') == 1) {
      // Send a notification.
      $user_memo = User::load(\Drupal::currentUser()->id());
      $authorizer_mail = User::load($uid);
      $entity_mail = User::load($form_state->getValue('entity'));
      $action = [1 => $this->t('pending approval'), 2 => $this->t('authorized'), 3 => $this->t('rejected')];
      $params['subject'] = $this->t("Authorization notification") . ' - ' . $action[$form_state->getValue('action')];
      $params['options']['link'] = \Drupal::request()->getSchemeAndHttpHost() . Url::fromRoute('ek_finance_manage_personal_memo', ['id' => $reference])->toString();
      $params['options']['url'] = "<a href='" . $params['options']['link'] . "'>" . $serial . "</a>";
      $params['options']['user'] = $user_memo->getAccountName();
      $params['options']['serial'] = $serial;
      $body = '';
      $body .= "<p>" . $this->t('Memo ref. @p', ['@p' => $serial]) . "</p>";
      $body .= "<p>" . $this->t('Status') . ': ' . $action[$form_state->getValue('action')] . "</p>";
      $error = [];
      if (\Drupal::currentUser()->id() == $form_state->getValue('entity')) {
        // Current user is accessing his/her own claim.
        $body .= "<p>" . $this->t('Authorization action is required. Thank you.') . "</p>";
        $params['body'] = $body;
        if ($authorizer_mail) {
          $target_langcode = $authorizer_mail->getPreferredLangcode();
        }
        else {
          $target_langcode = \Drupal::languageManager()->getDefaultLanguage()->getId();
        }
        if ($authorizer_mail) {
          $send = \Drupal::service('plugin.manager.mail')->mail(
                    'ek_finance', 'key_memo_note', $authorizer_mail->getEmail(), $target_langcode, $params, $user_memo->getEmail(), TRUE
            );

          if ($send['result'] == FALSE) {
            $error[] = $authorizer_mail->getEmail();
          }
        }
      }
      elseif (\Drupal::currentUser()->id() == $uid) {
        // Authorizer editing.
        $body .= "<p>" . $this->t('Authorization has been reviewed. Thank you.') . "</p>";
        $params['body'] = $body;
        if ($entity_mail) {
          $target_langcode = $entity_mail->getPreferredLangcode();
        }
        else {
          $target_langcode = \Drupal::languageManager()->getDefaultLanguage()->getId();
        }
        if ($entity_mail) {
          $send = \Drupal::service('plugin.manager.mail')->mail(
                    'ek_finance', 'key_memo_note', $entity_mail->getEmail(), $target_langcode, $params, $user_memo->getEmail(), TRUE
            );

          if ($send['result'] == FALSE) {
            $error[] = $user_memo->getEmail();
          }
        }
      }

      if (!empty($error)) {
        $errors = implode(',', $error);
        \Drupal::messenger()->addError(t('Error sending notification to :t', [':t' => $errors]));
      }
      else {
        \Drupal::messenger()->addStatus(t('Notification message sent'));
      }
    }
    else {
      // Notify for new memo.
      if ($form_state->getValue('category') < 5) {
        $query = Database::getConnection('external_db', 'external_db')
          ->select('ek_company', 'c');
        $query->fields('c', ['name', 'email', 'contact']);
        $query->condition('id', $form_state->getValue('entity'), '=');
        $entity = $query->execute()->fetchObject();
        $entity_mail = $entity->email;
        $entity_name = $entity->name;
      }
      else {
        $query = User::load($form_state->getValue('entity'));
        if ($query) {
          $entity_mail = $query->getEmail();
          $entity_name = $query->getAccountName();
        }
      }

      $query = Database::getConnection('external_db', 'external_db')
        ->select('ek_company', 'c');
      $query->fields('c', ['name', 'email', 'contact']);
      $query->condition('id', $form_state->getValue('entity_to'), '=');
      $entity_to = $query->execute()->fetchObject();

      if (isset($insert) && isset($entity_mail) && isset($entity_to->email)) {

        $params['subject'] = ($edit == FALSE) ? $this->t("New memo") . ': ' . $serial : $this->t("Edited memo") . ': ' . $serial;
        $link = Url::fromRoute('ek_finance_manage_print_html', ['id' => $reference])->toString();
        $url = Url::fromRoute('user.login', [], ['absolute' => TRUE, 'query' => ['destination' => $link]])->toString();
        $params['options']['link'] = $url;
        $params['options']['serial'] = $serial;
        $params['options']['url'] = "<a title='" . $serial . "' href='" . $params['options']['link'] . "'>" . $this->t('Open') . "</a>";
        $params['options']['user'] = $entity_name;
        $params['body'] = "<p>" . $this->t('Memo ref. @p', ['@p' => $serial]) . "." . $this->t('Issued to') . ": " . $entity_to->name . "</p>";
        // Send notification email to central email queue;.
        $data['module'] = 'ek_finance';
        $data['key'] = 'key_memo_note';
        $data['email'] = $entity_to->email;
        $data['subject'] = $params['subject'];
        $data['message'] = '';
        $data['params'] = $params;
        $data['lang'] = \Drupal::languageManager()->getDefaultLanguage()->getId();
        $queue = \Drupal::queue('ek_email_queue');
        $queue->createQueue();
        $queue->createItem($data);
        $data['subject'] = ($edit == FALSE) ? $this->t("New memo") . ': ' . $serial . " (" . $this->t('copy') . ")" : $this->t("Edited memo") . ': ' . $serial . " (" . $this->t('copy') . ")";
        $data['email'] = $entity_mail;
        $queue->createItem($data);
      }
    }

    Cache::invalidateTags(['reporting']);

    if ($form_state->getValue('category') < 5) {
      $form_state->setRedirect('ek_finance_manage_list_memo_internal');
    }
    else {
      $form_state->setRedirect('ek_finance_manage_list_memo_personal');
    }
  }

}
