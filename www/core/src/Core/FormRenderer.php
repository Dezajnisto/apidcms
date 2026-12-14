<?php
/**
 * FormRenderer — рендеринг и обработка форм
 *
 * Новая версия: использует Twig-шаблоны вместо генерации HTML строками.
 * Конфигурация загружается через FormManager из таблицы forms.
 */

namespace Core;

class FormRenderer {
    private $database;
    private $twig;
    private $formManager;
    private $config;

    public function __construct($database, $twig = null, $config = []) {
        $this->database = $database;
        $this->twig = $twig;
        $this->config = $config;
        $this->formManager = new FormManager($database);
    }

    /**
     * Задать Twig (если не был передан в конструктор)
     */
    public function setTwig($twig): void {
        $this->twig = $twig;
    }

    /**
     * Получить FormManager
     */
    public function getFormManager(): FormManager {
        return $this->formManager;
    }

    /**
     * Рендеринг формы по имени
     *
     * @param string $formName Имя формы из таблицы forms
     * @param array $options   Опции переопределения:
     *                         - template    : шаблон формы
     *                         - submit_text : текст кнопки
     *                         - submit_class: CSS класс кнопки
     *                         - field_class : CSS класс полей
     *                         - form_class  : CSS класс формы
     *                         - action      : URL обработчика
     * @return string HTML формы
     */
    public function renderForm(string $formName, array $options = []): string {
        if (!$this->twig) {
            return '<!-- FormRenderer: Twig not initialized -->';
        }

        $form = $this->formManager->getForm($formName);
        if (!$form) {
            return '<!-- Form "' . htmlspecialchars($formName) . '" not found -->';
        }

        // Определяем шаблон
        $templateName = $options['template'] ?? $form['template'] ?? 'default';

        // Проверяем pd_consent
        $showConsent = in_array('pd_consent', $form['table_columns']);

        // CSRF
        $enableCsrf = $form['enable_csrf'] ?? 1;
        $csrfToken = '';
        if ($enableCsrf) {
            $csrfToken = $this->generateCsrfToken();
        }

        // Consent is a standalone document (152-FZ, art. 9 as amended by 156-FZ).
        // The URL and revision are configurable per site/form without touching core.
        $consentUrl = isset($options['consent_url']) && $options['consent_url'] !== ''
            ? (string) $options['consent_url']
            : '/consent';
        $consentVersion = isset($options['consent_version']) && $options['consent_version'] !== ''
            ? (string) $options['consent_version']
            : '2026-12-14';

        // Собираем данные для шаблона
        $data = [
            'form_name'      => $formName,
            'form_hash'      => $options['form_hash'] ?? '',
            'fields'         => $form['fields'],
            'show_consent'   => $showConsent,
            'consent_url'    => $consentUrl,
            'consent_version'=> $consentVersion,
            'enable_csrf'    => $enableCsrf,
            'csrf_token'     => $csrfToken,
            'action'         => $options['action'] ?? '/form-handler',
            'submit_text'    => $options['submit_text'] ?? $form['design']['submit_text'] ?? 'Отправить',
            'submit_class'   => $options['submit_class'] ?? $form['design']['submit_class'] ?? '',
            'field_class'    => $options['field_class'] ?? $form['design']['field_class'] ?? '',
            'label_class'    => $options['label_class'] ?? $form['design']['label_class'] ?? '',
            'form_class'     => $options['form_class'] ?? $form['design']['form_class'] ?? '',
            'success_message'=> $options['success_message'] ?? $form['success_message'] ?? 'Форма успешно отправлена!',
            'source_table'   => $form['source_table'],
            'hidden_fields'  => $options['hidden_fields'] ?? [],
            'form_attrs'       => $options['form_attrs'] ?? '',
            'field_overrides' => $options['field_overrides'] ?? [],
            'field_defaults' => $options['field_defaults'] ?? [],
            'form_ts'       => time(),
        ];

        try {
            $html = $this->twig->render('form/' . $templateName . '.html.twig', $data);
        } catch (\Twig\Error\LoaderError $e) {
            // Если шаблон не найден — используем default
            $html = $this->twig->render('form/default.html.twig', $data);
        }

        return $html;
    }

    /**
     * Обработка отправки формы
     *
     * @return array ['success' => bool, 'message' => string, 'errors' => array, 'id' => int|null]
     */
    public function processSubmission(): array {
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            return ['success' => false, 'message' => 'Метод не поддерживается'];
        }

        $formName = $_POST['form_name'] ?? '';
        if (empty($formName)) {
            return ['success' => false, 'message' => 'Имя формы не указано'];
        }

        $form = $this->formManager->getForm($formName);
        if (!$form) {
            return ['success' => false, 'message' => 'Форма не найдена'];
        }

        // Anti-spam: honeypot check (hidden field bots fill but humans don't see)
        if (!empty($_POST['_hp_email'])) {
            return ['success' => false, 'message' => 'Form submission error'];
        }

        // Anti-spam: time-based check (form must not be submitted faster than 3 seconds)
        $formTs = isset($_POST['_form_ts']) ? intval($_POST['_form_ts']) : 0;
        if ($formTs > 0 && (time() - $formTs) < 3) {
            return ['success' => false, 'message' => 'Form submission error'];
        }

        // Проверка CSRF
        $enableCsrf = $form['enable_csrf'] ?? 1;
        if ($enableCsrf && !$this->validateCsrfToken()) {
            return ['success' => false, 'message' => 'Недействительный CSRF токен'];
        }

        // Валидация полей
        $errors = $this->formManager->validateFormData($formName, $_POST);
        if (!empty($errors)) {
            return ['success' => false, 'message' => 'Проверьте правильность заполнения формы', 'errors' => $errors];
        }

        // Подготавливаем данные только для полей, которые есть в таблице
        $savableFields = $this->formManager->getSavableFields($formName);
        $formData = [];

        foreach ($savableFields as $fieldName => $fieldConfig) {
            if ($fieldName === 'pd_consent') {
                $formData[$fieldName] = !empty($_POST[$fieldName]) ? 1 : 0;
            } elseif (isset($_POST[$fieldName])) {
                $formData[$fieldName] = trim($_POST[$fieldName]);
            }
        }

        // Если в таблице есть read_status — устанавливаем "unread"
        if (in_array('read_status', $form['table_columns']) && empty($formData['read_status'])) {
            $formData['read_status'] = 'unread';
        }

        // Сохраняем form_name для аналитики
        if (in_array('form_name', $form['table_columns'])) {
            $formData['form_name'] = $formName;
        }

        // Вставляем данные
        try {
            $newId = $this->database->insert($form['source_table'], $formData);

            // Логируем согласие на ПД
            if (!empty($_POST['pd_consent'])) {
                $version = isset($_POST['consent_version'])
                    ? preg_replace('/[^a-zA-Z0-9._-]/', '', (string) $_POST['consent_version'])
                    : '';
                if ($version === '' || $version === null) {
                    $version = 'unknown';
                }
                $this->logPdConsent($form['source_table'], $newId, $formName, $version);
            }

            // Отправляем уведомления
            $this->sendNotifications($form, $formData, $newId);

            return [
                'success' => true,
                'message' => $form['success_message'] ?? 'Форма успешно отправлена!',
                'id' => $newId
            ];

        } catch (\Exception $e) {
            return ['success' => false, 'message' => 'Ошибка сохранения: ' . $e->getMessage()];
        }
    }

    /**
     * Отправка уведомлений (админу + автоответ)
     */
    private function sendNotifications(array $form, array $formData, int $recordId): void {
        $notifications = $form['notifications'] ?? [];

        if (empty($notifications)) {
            return;
        }

        try {
            $settings = new \Core\Settings($this->database);
            $emailConfig = $settings->getEmailConfig();
            $emailNotifier = new EmailNotifier($emailConfig);

            $formTitle = $form['display_name'] ?? $form['name'];

            // Уведомление админу
            if (!empty($notifications['admin_notify'])) {
                $emailNotifier->sendAdminNotification($formData, $notifications, $formTitle);
            }

            // Автоответ пользователю
            if (!empty($notifications['auto_reply'])) {
                $emailNotifier->sendAutoReply($formData, $notifications, $formTitle);
            }
        } catch (\Exception $e) {
            error_log("Form notification error: " . $e->getMessage());
        }
    }

    /**
     * Логирование согласия на обработку ПД
     *
     * Лог — это данные, а не код: он живёт в storage проекта и никогда внутри
     * core/ (копия ядра перезаписывается раскаткой, а сам каталог core в git
     * не попадает). Раньше писалось в core/src/Admin/storage/logs — файл
     * оставался только на одном сайте и терялся при следующей раскатке.
     */
    private function logPdConsent(string $tableName, int $recordId, string $formName = '', string $consentVersion = 'unknown'): void {
        $base = defined('STORAGE_PATH')
            ? STORAGE_PATH
            : (defined('PROJECT_ROOT') ? PROJECT_ROOT . '/storage' : dirname(__DIR__, 4) . '/storage');
        $logDir = $base . '/logs';
        if (!is_dir($logDir)) {
            @mkdir($logDir, 0755, true);
        }
        $logFile = $logDir . '/pd_consent.log';
        $line = date('Y-m-d H:i:s') . ' | ' . ($_SERVER['REMOTE_ADDR'] ?? '-') . ' | '
              . $tableName . ' | id=' . $recordId . ' | form=' . $formName
              . ' | consent_version=' . $consentVersion . ' | '
              . substr(($_SERVER['HTTP_USER_AGENT'] ?? '-'), 0, 100) . PHP_EOL;
        @file_put_contents($logFile, $line, FILE_APPEND | LOCK_EX);
    }

    /**
     * Генерация CSRF токена
     */
    private function generateCsrfToken(): string {
        if (empty($_SESSION['csrf_token'])) {
            $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
        }
        return $_SESSION['csrf_token'];
    }

    /**
     * Валидация CSRF токена
     */
    private function validateCsrfToken(): bool {
        $token = $_POST['csrf_token'] ?? '';
        $sessionToken = $_SESSION['csrf_token'] ?? '';
        if (empty($token) || empty($sessionToken)) {
            return false;
        }
        if (!hash_equals($sessionToken, $token)) {
            return false;
        }
        // Токен можно использовать повторно в рамках сессии (удобно для AJAX)
        return true;
    }
}
