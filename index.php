<?php
// Включаем отображение всех ошибок для диагностики
error_reporting(E_ALL);
ini_set('display_errors', 1);

// config.php - Конфигурация базы данных
define('DB_HOST', 'localhost');
define('DB_USER', 'admin');
define('DB_PASS', 'admin');
define('DB_NAME', 'bank_system');

// Функция для логирования ошибок
function logError($message) {
    error_log(date('Y-m-d H:i:s') . " - " . $message . "\n", 3, 'bank_errors.log');
}

// Создание соединения без выбора БД
function getDB() {
    try {
        $conn = new mysqli(DB_HOST, DB_USER, DB_PASS);
        if ($conn->connect_error) {
            throw new Exception("Connection failed: " . $conn->connect_error);
        }
        return $conn;
    } catch (Exception $e) {
        logError($e->getMessage());
        die("Ошибка подключения к базе данных. Проверьте логи.");
    }
}

// Скрипт создания БД и таблиц
function setupDatabase() {
    try {
        $conn = getDB();
        
        // Создание базы данных
        $sql = "CREATE DATABASE IF NOT EXISTS " . DB_NAME;
        if ($conn->query($sql) === TRUE) {
            echo "Database created successfully<br>";
        }
        
        $conn->select_db(DB_NAME);
        
        // Таблица счетов
        $sql = "CREATE TABLE IF NOT EXISTS accounts (
            id INT AUTO_INCREMENT PRIMARY KEY,
            account_number VARCHAR(20) UNIQUE NOT NULL,
            account_holder VARCHAR(100) NOT NULL,
            balance DECIMAL(15,2) DEFAULT 0.00,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            status ENUM('active', 'blocked', 'closed') DEFAULT 'active'
        )";
        
        if ($conn->query($sql) === TRUE) {
            echo "Table 'accounts' created successfully<br>";
        }
        
        // Таблица транзакций
        $sql = "CREATE TABLE IF NOT EXISTS transactions (
            id INT AUTO_INCREMENT PRIMARY KEY,
            from_account VARCHAR(20),
            to_account VARCHAR(20),
            amount DECIMAL(15,2) NOT NULL,
            type ENUM('transfer', 'deposit', 'withdrawal') NOT NULL,
            description TEXT,
            transaction_date TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            status ENUM('pending', 'completed', 'failed') DEFAULT 'completed'
        )";
        
        if ($conn->query($sql) === TRUE) {
            echo "Table 'transactions' created successfully<br>";
        }
        
        // Заполнение тестовыми данными
        insertTestData($conn);
        
        $conn->close();
        return true;
    } catch (Exception $e) {
        logError($e->getMessage());
        echo "Ошибка при создании БД: " . $e->getMessage() . "<br>";
        return false;
    }
}

function insertTestData($conn) {
    try {
        // Проверяем, есть ли уже данные
        $result = $conn->query("SELECT COUNT(*) as count FROM accounts");
        if (!$result) {
            return;
        }
        
        $row = $result->fetch_assoc();
        if ($row['count'] > 0) {
            echo "Test data already exists<br>";
            return;
        }
        
        // Вставляем тестовые счета
        $accounts = [
            ['1000000001', 'Иван Петров', 15000.00],
            ['1000000002', 'Мария Сидорова', 8500.50],
            ['1000000003', 'Алексей Смирнов', 23000.00],
            ['1000000004', 'Елена Козлова', 4200.75],
            ['1000000005', 'Дмитрий Иванов', 120000.00]
        ];
        
        $stmt = $conn->prepare("INSERT INTO accounts (account_number, account_holder, balance) VALUES (?, ?, ?)");
        if ($stmt) {
            foreach ($accounts as $account) {
                $stmt->bind_param("ssd", $account[0], $account[1], $account[2]);
                $stmt->execute();
            }
            $stmt->close();
        }
        
        // Вставляем тестовые транзакции
        $transactions = [
            ['1000000001', '1000000002', 500.00, 'transfer', 'Перевод другу', 'completed'],
            ['1000000003', '1000000001', 1000.00, 'transfer', 'Возврат долга', 'completed'],
            [NULL, '1000000004', 3000.00, 'deposit', 'Пополнение счета', 'completed'],
            ['1000000005', NULL, 2000.00, 'withdrawal', 'Снятие наличных', 'completed'],
            ['1000000002', '1000000003', 250.00, 'transfer', 'Оплата услуг', 'pending']
        ];
        
        $stmt = $conn->prepare("INSERT INTO transactions (from_account, to_account, amount, type, description, status) VALUES (?, ?, ?, ?, ?, ?)");
        if ($stmt) {
            foreach ($transactions as $trans) {
                $stmt->bind_param("ssdsss", $trans[0], $trans[1], $trans[2], $trans[3], $trans[4], $trans[5]);
                $stmt->execute();
            }
            $stmt->close();
        }
        
        echo "Test data inserted successfully<br>";
    } catch (Exception $e) {
        logError($e->getMessage());
        echo "Ошибка при вставке данных: " . $e->getMessage() . "<br>";
    }
}

// Основной интерфейс
session_start();

// Обработка действий
if ($_SERVER['REQUEST_METHOD'] == 'POST') {
    try {
        $conn = new mysqli(DB_HOST, DB_USER, DB_PASS, DB_NAME);
        if ($conn->connect_error) {
            throw new Exception("Connection failed: " . $conn->connect_error);
        }
        
        $action = $_POST['action'] ?? '';
        
        if ($action == 'transfer') {
            $from = $conn->real_escape_string($_POST['from_account']);
            $to = $conn->real_escape_string($_POST['to_account']);
            $amount = floatval($_POST['amount']);
            $description = $conn->real_escape_string($_POST['description']);
            
            $conn->begin_transaction();
            
            try {
                // Проверка достаточности средств
                $result = $conn->query("SELECT balance FROM accounts WHERE account_number = '$from' FOR UPDATE");
                if ($result && $result->num_rows > 0) {
                    $from_balance = $result->fetch_assoc()['balance'];
                    
                    if ($from_balance >= $amount) {
                        // Списание
                        $conn->query("UPDATE accounts SET balance = balance - $amount WHERE account_number = '$from'");
                        // Зачисление
                        $conn->query("UPDATE accounts SET balance = balance + $amount WHERE account_number = '$to'");
                        // Запись транзакции
                        $conn->query("INSERT INTO transactions (from_account, to_account, amount, type, description, status) 
                                     VALUES ('$from', '$to', $amount, 'transfer', '$description', 'completed')");
                        
                        $conn->commit();
                        $_SESSION['message'] = "Перевод {$amount}₽ успешно выполнен!";
                    } else {
                        throw new Exception("Недостаточно средств на счете!");
                    }
                } else {
                    throw new Exception("Счет списания не найден!");
                }
            } catch (Exception $e) {
                $conn->rollback();
                $_SESSION['error'] = $e->getMessage();
            }
        }
        
        elseif ($action == 'deposit') {
            $account = $conn->real_escape_string($_POST['account']);
            $amount = floatval($_POST['amount']);
            
            $conn->query("UPDATE accounts SET balance = balance + $amount WHERE account_number = '$account'");
            $conn->query("INSERT INTO transactions (to_account, amount, type, description, status) 
                         VALUES ('$account', $amount, 'deposit', 'Пополнение счета', 'completed')");
            
            $_SESSION['message'] = "Счет пополнен на {$amount}₽";
        }
        
        elseif ($action == 'withdraw') {
            $account = $conn->real_escape_string($_POST['account']);
            $amount = floatval($_POST['amount']);
            
            $result = $conn->query("SELECT balance FROM accounts WHERE account_number = '$account'");
            if ($result && $result->num_rows > 0) {
                $balance = $result->fetch_assoc()['balance'];
                
                if ($balance >= $amount) {
                    $conn->query("UPDATE accounts SET balance = balance - $amount WHERE account_number = '$account'");
                    $conn->query("INSERT INTO transactions (from_account, amount, type, description, status) 
                                 VALUES ('$account', $amount, 'withdrawal', 'Снятие наличных', 'completed')");
                    $_SESSION['message'] = "Снято {$amount}₽ со счета";
                } else {
                    $_SESSION['error'] = "Недостаточно средств!";
                }
            } else {
                $_SESSION['error'] = "Счет не найден!";
            }
        }
        
        elseif ($action == 'create_account') {
            $number = $conn->real_escape_string($_POST['account_number']);
            $holder = $conn->real_escape_string($_POST['account_holder']);
            $balance = floatval($_POST['initial_balance']);
            
            $check = $conn->query("SELECT id FROM accounts WHERE account_number = '$number'");
            if ($check && $check->num_rows == 0) {
                $conn->query("INSERT INTO accounts (account_number, account_holder, balance) VALUES ('$number', '$holder', $balance)");
                $_SESSION['message'] = "Счет успешно создан!";
            } else {
                $_SESSION['error'] = "Счет с таким номером уже существует!";
            }
        }
        
        $conn->close();
        header("Location: " . $_SERVER['PHP_SELF']);
        exit();
    } catch (Exception $e) {
        logError($e->getMessage());
        $_SESSION['error'] = "Ошибка при выполнении операции: " . $e->getMessage();
        header("Location: " . $_SERVER['PHP_SELF']);
        exit();
    }
}

// Проверка подключения к БД и установка при необходимости
$db_installed = false;
$connection_error = null;

try {
    $conn = new mysqli(DB_HOST, DB_USER, DB_PASS);
    if ($conn->connect_error) {
        throw new Exception("Не удалось подключиться к MySQL: " . $conn->connect_error);
    }
    
    // Проверяем существует ли БД
    $result = $conn->query("SELECT SCHEMA_NAME FROM INFORMATION_SCHEMA.SCHEMATA WHERE SCHEMA_NAME = '" . DB_NAME . "'");
    if (!$result || $result->num_rows == 0) {
        // БД не существует, создаем
        if (!file_exists('db_installed.lock')) {
            echo "<div style='background: #d4edda; padding: 10px; margin: 10px; border-radius: 5px;'>";
            setupDatabase();
            file_put_contents('db_installed.lock', 'installed');
            echo "</div>";
        }
    }
    $conn->close();
    
    // Подключаемся к БД для работы
    $conn = new mysqli(DB_HOST, DB_USER, DB_PASS, DB_NAME);
    if ($conn->connect_error) {
        throw new Exception("Не удалось подключиться к базе данных: " . $conn->connect_error);
    }
    
    $accounts = $conn->query("SELECT * FROM accounts ORDER BY id");
    $transactions = $conn->query("SELECT * FROM transactions ORDER BY transaction_date DESC LIMIT 20");
    $db_installed = true;
    
} catch (Exception $e) {
    $connection_error = $e->getMessage();
    logError($connection_error);
}

// Если нет подключения к БД, показываем сообщение об ошибке
if (!$db_installed) {
    ?>
    <!DOCTYPE html>
    <html lang="ru">
    <head>
        <meta charset="UTF-8">
        <meta name="viewport" content="width=device-width, initial-scale=1.0">
        <title>Ошибка подключения к БД</title>
        <style>
            body {
                font-family: Arial, sans-serif;
                display: flex;
                justify-content: center;
                align-items: center;
                height: 100vh;
                margin: 0;
                background: linear-gradient(135deg, #667eea 0%, #764ba2 100%);
            }
            .error-container {
                background: white;
                padding: 30px;
                border-radius: 10px;
                box-shadow: 0 2px 10px rgba(0,0,0,0.1);
                max-width: 500px;
                text-align: center;
            }
            .error-container h1 {
                color: #dc3545;
                margin-bottom: 20px;
            }
            .error-container p {
                color: #333;
                margin-bottom: 10px;
            }
            .error-details {
                background: #f8d7da;
                padding: 10px;
                border-radius: 5px;
                margin-top: 20px;
                color: #721c24;
            }
        </style>
    </head>
    <body>
        <div class="error-container">
            <h1>⚠️ Ошибка подключения к базе данных</h1>
            <p>Проверьте следующие настройки:</p>
            <ul style="text-align: left;">
                <li>MySQL сервер запущен</li>
                <li>Пользователь <strong>admin</strong> с паролем <strong>admin</strong> существует</li>
                <li>У пользователя есть права на создание баз данных</li>
            </ul>
            <div class="error-details">
                <strong>Детали ошибки:</strong><br>
                <?= htmlspecialchars($connection_error) ?>
            </div>
            <p style="margin-top: 20px;">
                <small>Для исправления выполните в phpMyAdmin или MySQL:</small><br>
                <code style="background: #f4f4f4; padding: 5px; display: inline-block; margin-top: 10px;">
                    CREATE USER IF NOT EXISTS 'admin'@'localhost' IDENTIFIED BY 'admin';<br>
                    GRANT ALL PRIVILEGES ON *.* TO 'admin'@'localhost' WITH GRANT OPTION;<br>
                    FLUSH PRIVILEGES;
                </code>
            </p>
        </div>
    </body>
    </html>
    <?php
    exit();
}
?>

<!DOCTYPE html>
<html lang="ru">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Банковская информационная система</title>
    <style>
        * {
            margin: 0;
            padding: 0;
            box-sizing: border-box;
        }
        
        body {
            font-family: 'Segoe UI', Tahoma, Geneva, Verdana, sans-serif;
            background: linear-gradient(135deg, #667eea 0%, #764ba2 100%);
            min-height: 100vh;
            padding: 20px;
        }
        
        .container {
            max-width: 1400px;
            margin: 0 auto;
        }
        
        .header {
            background: white;
            border-radius: 10px;
            padding: 20px;
            margin-bottom: 20px;
            box-shadow: 0 2px 10px rgba(0,0,0,0.1);
        }
        
        .header h1 {
            color: #333;
            margin-bottom: 10px;
        }
        
        .alert {
            padding: 15px;
            border-radius: 5px;
            margin-bottom: 20px;
        }
        
        .alert-success {
            background: #d4edda;
            color: #155724;
            border: 1px solid #c3e6cb;
        }
        
        .alert-error {
            background: #f8d7da;
            color: #721c24;
            border: 1px solid #f5c6cb;
        }
        
        .grid {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(400px, 1fr));
            gap: 20px;
            margin-bottom: 20px;
        }
        
        .card {
            background: white;
            border-radius: 10px;
            padding: 20px;
            box-shadow: 0 2px 10px rgba(0,0,0,0.1);
        }
        
        .card h2 {
            color: #667eea;
            margin-bottom: 20px;
            padding-bottom: 10px;
            border-bottom: 2px solid #667eea;
        }
        
        .form-group {
            margin-bottom: 15px;
        }
        
        .form-group label {
            display: block;
            margin-bottom: 5px;
            color: #555;
            font-weight: 500;
        }
        
        .form-group input, .form-group select, .form-group textarea {
            width: 100%;
            padding: 10px;
            border: 1px solid #ddd;
            border-radius: 5px;
            font-size: 14px;
        }
        
        button {
            background: #667eea;
            color: white;
            border: none;
            padding: 10px 20px;
            border-radius: 5px;
            cursor: pointer;
            font-size: 16px;
            transition: background 0.3s;
        }
        
        button:hover {
            background: #5a67d8;
        }
        
        table {
            width: 100%;
            border-collapse: collapse;
        }
        
        table th, table td {
            padding: 12px;
            text-align: left;
            border-bottom: 1px solid #eee;
        }
        
        table th {
            background: #f8f9fa;
            color: #555;
            font-weight: 600;
        }
        
        table tr:hover {
            background: #f8f9fa;
        }
        
        .balance-positive {
            color: #28a745;
            font-weight: bold;
        }
        
        .balance-negative {
            color: #dc3545;
            font-weight: bold;
        }
        
        .status-active {
            color: #28a745;
        }
        
        .status-blocked {
            color: #dc3545;
        }
        
        @media (max-width: 768px) {
            .grid {
                grid-template-columns: 1fr;
            }
            
            table {
                font-size: 12px;
            }
            
            table th, table td {
                padding: 8px;
            }
        }
    </style>
</head>
<body>
    <div class="container">
        <div class="header">
            <h1>🏦 Банковская информационная система</h1>
            <p>Управление счетами и транзакциями</p>
        </div>
        
        <?php if (isset($_SESSION['message'])): ?>
            <div class="alert alert-success">
                <?php 
                echo $_SESSION['message'];
                unset($_SESSION['message']);
                ?>
            </div>
        <?php endif; ?>
        
        <?php if (isset($_SESSION['error'])): ?>
            <div class="alert alert-error">
                <?php 
                echo $_SESSION['error'];
                unset($_SESSION['error']);
                ?>
            </div>
        <?php endif; ?>
        
        <div class="grid">
            <!-- Форма перевода -->
            <div class="card">
                <h2>💸 Перевод средств</h2>
                <form method="POST">
                    <input type="hidden" name="action" value="transfer">
                    <div class="form-group">
                        <label>Счет списания:</label>
                        <select name="from_account" required>
                            <option value="">Выберите счет</option>
                            <?php 
                            if ($accounts && $accounts->num_rows > 0) {
                                $accounts->data_seek(0);
                                while($acc = $accounts->fetch_assoc()): 
                                    if($acc['status'] == 'active'):
                            ?>
                                <option value="<?= $acc['account_number'] ?>">
                                    <?= $acc['account_number'] ?> - <?= $acc['account_holder'] ?> (<?= number_format($acc['balance'], 2) ?>₽)
                                </option>
                            <?php 
                                    endif;
                                endwhile;
                                $accounts->data_seek(0);
                            }
                            ?>
                        </select>
                    </div>
                    <div class="form-group">
                        <label>Счет зачисления:</label>
                        <select name="to_account" required>
                            <option value="">Выберите счет</option>
                            <?php if ($accounts): while($acc = $accounts->fetch_assoc()): ?>
                                <option value="<?= $acc['account_number'] ?>">
                                    <?= $acc['account_number'] ?> - <?= $acc['account_holder'] ?>
                                </option>
                            <?php endwhile; endif; ?>
                        </select>
                    </div>
                    <div class="form-group">
                        <label>Сумма (₽):</label>
                        <input type="number" name="amount" step="0.01" min="0.01" required>
                    </div>
                    <div class="form-group">
                        <label>Описание:</label>
                        <textarea name="description" rows="2"></textarea>
                    </div>
                    <button type="submit">Выполнить перевод</button>
                </form>
            </div>
            
            <!-- Форма пополнения/снятия -->
            <div class="card">
                <h2>💰 Операции со счетом</h2>
                <form method="POST" style="margin-bottom: 20px;">
                    <input type="hidden" name="action" value="deposit">
                    <div class="form-group">
                        <label>Номер счета:</label>
                        <select name="account" required>
                            <option value="">Выберите счет</option>
                            <?php 
                            if ($accounts) {
                                $accounts->data_seek(0);
                                while($acc = $accounts->fetch_assoc()): 
                            ?>
                                <option value="<?= $acc['account_number'] ?>">
                                    <?= $acc['account_number'] ?> - <?= $acc['account_holder'] ?>
                                </option>
                            <?php endwhile; } ?>
                        </select>
                    </div>
                    <div class="form-group">
                        <label>Сумма пополнения (₽):</label>
                        <input type="number" name="amount" step="0.01" min="0.01" required>
                    </div>
                    <button type="submit">Пополнить счет</button>
                </form>
                
                <form method="POST">
                    <input type="hidden" name="action" value="withdraw">
                    <div class="form-group">
                        <label>Номер счета:</label>
                        <select name="account" required>
                            <option value="">Выберите счет</option>
                            <?php 
                            if ($accounts) {
                                $accounts->data_seek(0);
                                while($acc = $accounts->fetch_assoc()): 
                            ?>
                                <option value="<?= $acc['account_number'] ?>">
                                    <?= $acc['account_number'] ?> - <?= $acc['account_holder'] ?>
                                </option>
                            <?php endwhile; } ?>
                        </select>
                    </div>
                    <div class="form-group">
                        <label>Сумма снятия (₽):</label>
                        <input type="number" name="amount" step="0.01" min="0.01" required>
                    </div>
                    <button type="submit">Снять со счета</button>
                </form>
            </div>
            
            <!-- Форма создания счета -->
            <div class="card">
                <h2>➕ Создать новый счет</h2>
                <form method="POST">
                    <input type="hidden" name="action" value="create_account">
                    <div class="form-group">
                        <label>Номер счета (10 цифр):</label>
                        <input type="text" name="account_number" pattern="\d{10}" maxlength="10" required>
                    </div>
                    <div class="form-group">
                        <label>Владелец счета:</label>
                        <input type="text" name="account_holder" required>
                    </div>
                    <div class="form-group">
                        <label>Начальный баланс (₽):</label>
                        <input type="number" name="initial_balance" step="0.01" value="0.00">
                    </div>
                    <button type="submit">Создать счет</button>
                </form>
            </div>
        </div>
        
        <!-- Список счетов -->
        <div class="card">
            <h2>📊 Список счетов</h2>
            <table>
                <thead>
                    <tr>
                        <th>Номер счета</th>
                        <th>Владелец</th>
                        <th>Баланс (₽)</th>
                        <th>Статус</th>
                        <th>Дата создания</th>
                    </tr>
                </thead>
                <tbody>
                    <?php 
                    if ($accounts && $accounts->num_rows > 0) {
                        $accounts->data_seek(0);
                        while($acc = $accounts->fetch_assoc()): 
                    ?>
                    <tr>
                        <td><?= $acc['account_number'] ?></td>
                        <td><?= htmlspecialchars($acc['account_holder']) ?></td>
                        <td class="<?= $acc['balance'] >= 0 ? 'balance-positive' : 'balance-negative' ?>">
                            <?= number_format($acc['balance'], 2) ?> ₽
                         </td>
                        <td class="status-<?= $acc['status'] ?>">
                            <?php 
                            $statuses = ['active' => 'Активен', 'blocked' => 'Заблокирован', 'closed' => 'Закрыт'];
                            echo $statuses[$acc['status']];
                            ?>
                         </td>
                        <td><?= date('d.m.Y H:i', strtotime($acc['created_at'])) ?></td>
                    </tr>
                    <?php 
                        endwhile;
                    } else {
                        echo "<tr><td colspan='5' style='text-align: center;'>Нет данных</td></tr>";
                    }
                    ?>
                </tbody>
            </table>
        </div>
        
        <!-- История транзакций -->
        <div class="card">
            <h2>📜 История транзакций</h2>
            <table>
                <thead>
                    <tr>
                        <th>Дата</th>
                        <th>Тип</th>
                        <th>Со счета</th>
                        <th>На счет</th>
                        <th>Сумма (₽)</th>
                        <th>Описание</th>
                        <th>Статус</th>
                    </tr>
                </thead>
                <tbody>
                    <?php 
                    if ($transactions && $transactions->num_rows > 0) {
                        while($trans = $transactions->fetch_assoc()): 
                    ?>
                    <tr>
                        <td><?= date('d.m.Y H:i', strtotime($trans['transaction_date'])) ?></td>
                        <td>
                            <?php 
                            $types = ['transfer' => 'Перевод', 'deposit' => 'Пополнение', 'withdrawal' => 'Снятие'];
                            echo $types[$trans['type']];
                            ?>
                        </td>
                        <td><?= $trans['from_account'] ?? '—' ?></td>
                        <td><?= $trans['to_account'] ?? '—' ?></td>
                        <td class="<?= $trans['type'] == 'deposit' ? 'balance-positive' : 'balance-negative' ?>">
                            <?= number_format($trans['amount'], 2) ?> ₽
                        </td>
                        <td><?= htmlspecialchars($trans['description'] ?? '—') ?></td>
                        <td><?= $trans['status'] == 'completed' ? '✓ Выполнен' : ($trans['status'] == 'pending' ? '⏳ Ожидает' : '✗ Ошибка') ?></td>
                    </tr>
                    <?php 
                        endwhile;
                    } else {
                        echo "<tr><td colspan='7' style='text-align: center;'>Нет транзакций</td></tr>";
                    }
                    ?>
                </tbody>
            </table>
        </div>
    </div>
</body>
</html>

<?php 
if (isset($conn) && $conn) {
    $conn->close();
}
?>