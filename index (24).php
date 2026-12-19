<?php
declare(strict_types=1);

session_start();

/*
|--------------------------------------------------------------------------
| SOLAR - GESTÃO ESCOLAR
| PHP + JSON
|--------------------------------------------------------------------------
| Requisitos: PHP 8.2+, extensão fileinfo e HTTPS em produção.
| Bibliotecas visuais de QR Code: carregadas via CDN.
|--------------------------------------------------------------------------
*/

error_reporting(E_ALL);
ini_set('display_errors', '0');

const APP_NAME = 'Solar';
const APP_VERSION = '1.0.0';

$publicDir = __DIR__;
$storageDir = __DIR__; // dados.json e usuarios.json ficam na pasta solar

if (!is_dir($storageDir)) {
    if (!mkdir($storageDir, 0750, true) && !is_dir($storageDir)) {
        http_response_code(500);
        exit('Não foi possível criar o armazenamento privado.');
    }
}

define('DATA_FILE', $storageDir . '/dados.json');
define('USERS_FILE', $storageDir . '/usuarios.json');
define('BACKUP_DIR', $storageDir . '/backups');

if (!is_dir(BACKUP_DIR)) {
    mkdir(BACKUP_DIR, 0750, true);
}

foreach ([DATA_FILE, USERS_FILE] as $file) {
    if (!file_exists($file)) {
        file_put_contents($file, $file === DATA_FILE ? json_encode(initialData(), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) : json_encode(['usuarios' => []], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
        chmod($file, 0600);
    }
}

function initialData(): array {
    return [
        'alunos' => [],
        'responsaveis' => [],
        'vinculos' => [],
        'turmas' => [],
        'matriculas' => [],
        'mensalidades' => [],
        'pagamentos' => [],
        'qrcodes' => [],
        'registros_acesso' => [],
        'historico' => [],
        'configuracoes' => [
            'nome' => 'Solar',
            'escola' => 'Solar Escola Infantil',
            'ano_letivo' => (int)date('Y'),
            'telefone' => '',
            'email' => ''
        ]
    ];
}

function readJson(string $file, array $fallback = []): array {
    if (!is_file($file)) return $fallback;

    $fp = fopen($file, 'c+');
    if (!$fp) return $fallback;

    flock($fp, LOCK_SH);
    rewind($fp);
    $content = stream_get_contents($fp);
    flock($fp, LOCK_UN);
    fclose($fp);

    $decoded = json_decode($content ?: '', true);

    return is_array($decoded) ? $decoded : $fallback;
}

function writeJson(string $file, array $data): bool {
    $fp = fopen($file, 'c+');
    if (!$fp) return false;

    if (!flock($fp, LOCK_EX)) {
        fclose($fp);
        return false;
    }

    $json = json_encode(
        $data,
        JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
    );

    if ($json === false) {
        flock($fp, LOCK_UN);
        fclose($fp);
        return false;
    }

    rewind($fp);
    ftruncate($fp, 0);
    $success = fwrite($fp, $json) !== false && fflush($fp);

    if (function_exists('fsync')) {
        fsync($fp);
    }

    flock($fp, LOCK_UN);
    fclose($fp);

    return $success;
}

function data(): array {
    $d = readJson(DATA_FILE, []);
    return array_replace_recursive(initialData(), $d);
}

function saveData(array $d): bool {
    return writeJson(DATA_FILE, $d);
}

function users(): array {
    return readJson(USERS_FILE, ['usuarios' => []]);
}

function saveUsers(array $u): bool {
    return writeJson(USERS_FILE, $u);
}

// Inicializa automaticamente arquivos JSON vazios, sem sobrescrever dados existentes.
if (filesize(DATA_FILE) === 0) {
    saveData(initialData());
}
if (filesize(USERS_FILE) === 0) {
    saveUsers(['usuarios' => []]);
}

function id(string $prefix): string {
    return $prefix . '-' . strtoupper(bin2hex(random_bytes(5)));
}

function token(): string {
    return bin2hex(random_bytes(32));
}

function h($value): string {
    return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
}

function money($value): string {
    return 'R$ ' . number_format((float)$value, 2, ',', '.');
}

function logged(): bool {
    return isset($_SESSION['user']['id']);
}

function userRole(): string {
    return $_SESSION['user']['perfil'] ?? '';
}

function requireLogin(): void {
    if (!logged()) {
        header('Location: index.php?pagina=login');
        exit;
    }
}

function requireRole(array $roles): void {
    requireLogin();

    if (!in_array(userRole(), $roles, true)) {
        http_response_code(403);
        exit('Você não tem permissão para realizar esta operação.');
    }
}

function csrf(): string {
    if (empty($_SESSION['csrf'])) {
        $_SESSION['csrf'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf'];
}

function verifyCsrf(): void {
    $received = $_POST['csrf'] ?? '';

    if (!is_string($received) || !hash_equals(csrf(), $received)) {
        http_response_code(419);
        exit('Sessão expirada. Atualize a página e tente novamente.');
    }
}

function logAction(array &$d, string $action, string $description): void {
    $d['historico'][] = [
        'id' => id('HIS'),
        'usuario' => $_SESSION['user']['nome'] ?? 'Sistema',
        'acao' => $action,
        'descricao' => $description,
        'data' => date('Y-m-d H:i:s')
    ];
}

function findRecord(array $records, string $recordId): ?array {
    foreach ($records as $record) {
        if (($record['id'] ?? '') === $recordId) return $record;
    }
    return null;
}

function generateQr(array &$d, string $type, string $ownerId): string {
    $rawToken = token();

    $d['qrcodes'][] = [
        'id' => id('QR'),
        'tipo' => $type,
        'titular_id' => $ownerId,
        'token' => $rawToken,
        'status' => 'ativo',
        'criado_em' => date('Y-m-d H:i:s')
    ];

    return $rawToken;
}

function getQr(array $d, string $ownerId, string $type): ?array {
    foreach ($d['qrcodes'] as $qr) {
        if (
            ($qr['titular_id'] ?? '') === $ownerId &&
            ($qr['tipo'] ?? '') === $type &&
            ($qr['status'] ?? '') === 'ativo'
        ) return $qr;
    }
    return null;
}

function studentName(array $d, string $studentId): string {
    $student = findRecord($d['alunos'], $studentId);
    return $student['nome'] ?? 'Aluno não encontrado';
}

function canManage(): bool {
    return in_array(userRole(), ['admin', 'secretaria'], true);
}

function nextMatricula(array $d): string {
    $max = 0;
    foreach ($d['alunos'] as $s) {
        $n = (int)($s['matricula'] ?? 0);
        if ($n > $max) $max = $n;
    }
    return str_pad((string)($max + 1), 4, '0', STR_PAD_LEFT);
}

function onlyDigits(string $v): string {
    return preg_replace('/\D+/', '', $v) ?? '';
}

$d = data();
$u = users();

// Matrícula para alunos já cadastrados antes desta atualização (ordem de cadastro).
$backfillMatricula = false;
foreach ($d['alunos'] as $i => $s) {
    if (empty($s['matricula'])) {
        $d['alunos'][$i]['matricula'] = nextMatricula($d);
        $backfillMatricula = true;
    }
}
if ($backfillMatricula) saveData($d);

/* PRIMEIRO ACESSO: criação do administrador */

if (count($u['usuarios']) === 0 && isset($_POST['setup_admin'])) {
    verifyCsrf();

    $name = trim($_POST['nome'] ?? '');
    $email = filter_var($_POST['email'] ?? '', FILTER_VALIDATE_EMAIL);
    $password = $_POST['senha'] ?? '';

    if (!$name || !$email || strlen($password) < 10) {
        $error = 'Informe nome, e-mail válido e senha com pelo menos 10 caracteres.';
    } else {
        $u['usuarios'][] = [
            'id' => id('USR'),
            'nome' => $name,
            'email' => $email,
            'senha' => password_hash($password, PASSWORD_DEFAULT),
            'perfil' => 'admin',
            'ativo' => true
        ];

        if (saveUsers($u)) {
            header('Location: index.php?pagina=login&criado=1');
            exit;
        }

        $error = 'Não foi possível criar o administrador.';
    }
}

/* AUTENTICAÇÃO */

if (isset($_POST['login'])) {
    verifyCsrf();

    $email = trim($_POST['email'] ?? '');
    $password = $_POST['senha'] ?? '';

    foreach ($u['usuarios'] as $user) {
        if (
            strtolower($user['email']) === strtolower($email) &&
            !empty($user['ativo']) &&
            password_verify($password, $user['senha'])
        ) {
            session_regenerate_id(true);

            $_SESSION['user'] = [
                'id' => $user['id'],
                'nome' => $user['nome'],
                'email' => $user['email'],
                'perfil' => $user['perfil']
            ];

            header('Location: index.php');
            exit;
        }
    }

    $error = 'E-mail ou senha incorretos.';
}

if (isset($_GET['sair'])) {
    $_SESSION = [];
    session_destroy();
    header('Location: index.php?pagina=login');
    exit;
}

/* ENDPOINTS INTERNOS PARA O LEITOR QR */

if (isset($_GET['validar_qr']) || isset($_GET['registrar_qr'])) {
    requireLogin();

    header('Content-Type: application/json; charset=utf-8');

    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        http_response_code(405);
        echo json_encode(['success'=>false,'message'=>'Método inválido.']);
        exit;
    }

    verifyCsrf();

    $currentData = data();
    $rawToken = trim($_POST['token'] ?? '');
    $foundQR = null;

    foreach ($currentData['qrcodes'] as $qr) {
        if (
            ($qr['status'] ?? '') === 'ativo' &&
            hash_equals($qr['token'], $rawToken)
        ) {
            $foundQR = $qr;
            break;
        }
    }

    if (!$foundQR) {
        echo json_encode([
            'success'=>false,
            'message'=>'QR Code inválido ou revogado.'
        ]);
        exit;
    }

    if (isset($_GET['validar_qr'])) {
        if ($foundQR['tipo'] === 'aluno') {
            $student = findRecord($currentData['alunos'], $foundQR['titular_id']);

            if (!$student || $student['status'] !== 'ativo') {
                echo json_encode(['success'=>false,'message'=>'Aluno inativo ou não encontrado.']);
                exit;
            }

            echo json_encode([
                'success'=>true,
                'tipo'=>'aluno',
                'nome'=>$student['nome'],
                'aluno_id'=>$student['id']
            ]);
            exit;
        }

        if ($foundQR['tipo'] === 'responsavel') {
            $responsible = findRecord(
                $currentData['responsaveis'],
                $foundQR['titular_id']
            );

            if (!$responsible || empty($responsible['ativo'])) {
                echo json_encode(['success'=>false,'message'=>'Responsável inativo.']);
                exit;
            }

            $children = [];

            foreach ($currentData['vinculos'] as $link) {
                if (
                    $link['responsavel_id'] === $responsible['id'] &&
                    !empty($link['ativo']) &&
                    !empty($link['autorizado'])
                ) {
                    $child = findRecord($currentData['alunos'], $link['aluno_id']);

                    if ($child && $child['status'] === 'ativo') {
                        $children[] = [
                            'id'=>$child['id'],
                            'nome'=>$child['nome']
                        ];
                    }
                }
            }

            if (!$children) {
                echo json_encode(['success'=>false,'message'=>'Não existem crianças autorizadas vinculadas.']);
                exit;
            }

            echo json_encode([
                'success'=>true,
                'tipo'=>'responsavel',
                'nome'=>$responsible['nome'],
                'alunos'=>$children
            ]);
            exit;
        }

        echo json_encode(['success'=>false,'message'=>'Tipo de QR inválido.']);
        exit;
    }

    if (isset($_GET['registrar_qr'])) {
        requireRole(['admin','secretaria','portaria']);

        $studentId = '';

        if ($foundQR['tipo'] === 'aluno') {
            $studentId = $foundQR['titular_id'];
        } else {
            $studentId = $_POST['aluno_id'] ?? '';

            $authorized = false;

            foreach ($currentData['vinculos'] as $link) {
                if (
                    $link['responsavel_id'] === $foundQR['titular_id'] &&
                    $link['aluno_id'] === $studentId &&
                    !empty($link['ativo']) &&
                    !empty($link['autorizado'])
                ) {
                    $authorized = true;
                    break;
                }
            }

            if (!$authorized) {
                echo json_encode(['success'=>false,'message'=>'Responsável não autorizado para esta criança.']);
                exit;
            }
        }

        $student = findRecord($currentData['alunos'], $studentId);

        if (!$student || $student['status'] !== 'ativo') {
            echo json_encode(['success'=>false,'message'=>'Criança inativa ou não encontrada.']);
            exit;
        }

        $type = $_POST['tipo'] ?? '';

        if (!in_array($type, ['entrada','saida'], true)) {
            echo json_encode(['success'=>false,'message'=>'Movimentação inválida.']);
            exit;
        }

        $last = null;

        foreach (array_reverse($currentData['registros_acesso']) as $entry) {
            if ($entry['aluno_id'] === $studentId) {
                $last = $entry;
                break;
            }
        }

        if ($last && $last['tipo'] === $type) {
            echo json_encode(['success'=>false,'message'=>'Esta movimentação já foi registrada.']);
            exit;
        }

        $currentData['registros_acesso'][] = [
            'id'=>id('ACE'),
            'aluno_id'=>$studentId,
            'qrcode_id'=>$foundQR['id'],
            'tipo'=>$type,
            'usuario'=>$_SESSION['user']['nome'],
            'data'=>date('Y-m-d H:i:s')
        ];

        logAction($currentData, 'Acesso', 'Movimentação de '.$student['nome'].': '.$type);

        if (!saveData($currentData)) {
            echo json_encode(['success'=>false,'message'=>'Erro ao salvar movimentação.']);
            exit;
        }

        echo json_encode([
            'success'=>true,
            'message'=>'Movimentação registrada com sucesso!'
        ]);
        exit;
    }
}

/* PROCESSAMENTO DAS OPERAÇÕES */

if ($_SERVER['REQUEST_METHOD'] === 'POST' &&
    !isset($_POST['login']) &&
    !isset($_POST['setup_admin'])) {

    verifyCsrf();

    $action = $_POST['acao'] ?? '';

    if (!logged()) {
        http_response_code(401);
        exit('Acesso não autorizado.');
    }

    try {
        switch ($action) {

            case 'salvar_ficha':
                requireRole(['admin', 'secretaria']);

                $studentId = trim($_POST['id'] ?? '');
                $isNew = ($studentId === '');
                $nome = trim($_POST['nome'] ?? '');
                $nascimento = $_POST['nascimento'] ?? '';
                $cpfAluno = onlyDigits($_POST['cpf'] ?? '');
                $turma = trim($_POST['turma'] ?? '');
                $status = in_array($_POST['status'] ?? '', ['ativo', 'inativo'], true) ? $_POST['status'] : 'ativo';

                if (!$nome || !$nascimento) throw new Exception('Preencha nome e data de nascimento do aluno.');
                if ($nascimento > date('Y-m-d')) throw new Exception('Data de nascimento inválida.');

                if ($turma !== '') {
                    $turmaOk = false;
                    foreach ($d['turmas'] as $t) {
                        if ($t['nome'] === $turma) $turmaOk = true;
                    }
                    if (!$turmaOk) throw new Exception('Turma inválida.');
                }

                // Duplicidade de aluno
                foreach ($d['alunos'] as $s) {
                    if ($s['id'] === $studentId) continue;
                    if ($cpfAluno !== '' && onlyDigits($s['cpf'] ?? '') === $cpfAluno) {
                        throw new Exception('Já existe um aluno com este CPF.');
                    }
                    if (mb_strtolower(trim($s['nome'])) === mb_strtolower($nome) && ($s['nascimento'] ?? '') === $nascimento) {
                        throw new Exception('Já existe um aluno com o mesmo nome e data de nascimento.');
                    }
                }

                // Responsáveis enviados no formulário
                $rawResp = $_POST['resp'] ?? [];
                if (!is_array($rawResp)) $rawResp = [];

                $respList = [];
                $cpfsNoForm = [];
                foreach ($rawResp as $r) {
                    if (!is_array($r)) continue;
                    $item = [
                        'id' => trim($r['id'] ?? ''),
                        'nome' => trim($r['nome'] ?? ''),
                        'cpf' => trim($r['cpf'] ?? ''),
                        'telefone' => trim($r['telefone'] ?? ''),
                        'email' => trim($r['email'] ?? ''),
                        'parentesco' => trim($r['parentesco'] ?? ''),
                        'autorizado' => isset($r['autorizado']),
                        'financeiro' => isset($r['financeiro'])
                    ];
                    if ($item['nome'] !== '') {
                        if ($item['telefone'] === '') {
                            throw new Exception('Informe o telefone de ' . $item['nome'] . '.');
                        }
                        $digits = onlyDigits($item['cpf']);
                        if ($digits !== '') {
                            if (in_array($digits, $cpfsNoForm, true)) {
                                throw new Exception('O mesmo CPF foi informado para dois responsáveis.');
                            }
                            $cpfsNoForm[] = $digits;
                        }
                    }
                    $respList[] = $item;
                }

                if ($isNew) {
                    $temResp = false;
                    foreach ($respList as $r) if ($r['nome'] !== '') $temResp = true;
                    if (!$temResp) throw new Exception('Informe pelo menos um responsável.');
                }

                // Aluno
                $studentIdx = null;
                if (!$isNew) {
                    foreach ($d['alunos'] as $i => $s) {
                        if ($s['id'] === $studentId) $studentIdx = $i;
                    }
                    if ($studentIdx === null) throw new Exception('Aluno não encontrado.');
                }

                $newData = [
                    'nome' => $nome,
                    'nascimento' => $nascimento,
                    'cpf' => trim($_POST['cpf'] ?? ''),
                    'endereco' => trim($_POST['endereco'] ?? ''),
                    'turma' => $turma,
                    'status' => $status
                ];

                if ($isNew) {
                    $studentId = id('ALU');
                    $matricula = nextMatricula($d);
                    foreach ($d['alunos'] as $s) {
                        if (($s['matricula'] ?? '') === $matricula) {
                            throw new Exception('Conflito de matrícula. Tente novamente.');
                        }
                    }
                    $d['alunos'][] = array_merge($newData, [
                        'id' => $studentId,
                        'codigo' => id('SOL'),
                        'matricula' => $matricula,
                        'criado_em' => date('Y-m-d H:i:s')
                    ]);
                } else {
                    $d['alunos'][$studentIdx] = array_merge($d['alunos'][$studentIdx], $newData);
                }

                if (!getQr($d, $studentId, 'aluno')) {
                    generateQr($d, 'aluno', $studentId);
                }

                // Responsáveis e vínculos
                foreach ($respList as $r) {
                    if ($r['nome'] === '') {
                        if ($r['id'] !== '') {
                            foreach ($d['vinculos'] as $vi => $v) {
                                if ($v['aluno_id'] === $studentId && $v['responsavel_id'] === $r['id']) {
                                    $d['vinculos'][$vi]['ativo'] = false;
                                }
                            }
                        }
                        continue;
                    }

                    $cpfDigits = onlyDigits($r['cpf']);
                    $respIdx = null;

                    if ($r['id'] !== '') {
                        foreach ($d['responsaveis'] as $i => $x) {
                            if ($x['id'] === $r['id']) $respIdx = $i;
                        }
                    }

                    if ($cpfDigits !== '') {
                        foreach ($d['responsaveis'] as $i => $x) {
                            if (onlyDigits($x['cpf'] ?? '') === $cpfDigits) {
                                if ($respIdx !== null && $i !== $respIdx) {
                                    throw new Exception('O CPF de ' . $r['nome'] . ' já pertence a outro responsável.');
                                }
                                if ($respIdx === null) $respIdx = $i;
                            }
                        }
                    } elseif ($respIdx === null) {
                        foreach ($d['responsaveis'] as $i => $x) {
                            if (mb_strtolower(trim($x['nome'])) === mb_strtolower($r['nome'])
                                && onlyDigits($x['telefone'] ?? '') === onlyDigits($r['telefone'])) {
                                $respIdx = $i;
                            }
                        }
                    }

                    if ($respIdx !== null) {
                        $d['responsaveis'][$respIdx] = array_merge($d['responsaveis'][$respIdx], [
                            'nome' => $r['nome'],
                            'cpf' => $r['cpf'],
                            'telefone' => $r['telefone'],
                            'email' => $r['email'],
                            'ativo' => true
                        ]);
                        $respId = $d['responsaveis'][$respIdx]['id'];
                    } else {
                        $respId = id('RES');
                        $d['responsaveis'][] = [
                            'id' => $respId,
                            'nome' => $r['nome'],
                            'cpf' => $r['cpf'],
                            'telefone' => $r['telefone'],
                            'email' => $r['email'],
                            'ativo' => true
                        ];
                    }

                    if (!getQr($d, $respId, 'responsavel')) {
                        generateQr($d, 'responsavel', $respId);
                    }

                    $linked = false;
                    foreach ($d['vinculos'] as $vi => $v) {
                        if ($v['aluno_id'] === $studentId && $v['responsavel_id'] === $respId) {
                            $d['vinculos'][$vi]['parentesco'] = $r['parentesco'];
                            $d['vinculos'][$vi]['autorizado'] = $r['autorizado'];
                            $d['vinculos'][$vi]['financeiro'] = $r['financeiro'];
                            $d['vinculos'][$vi]['ativo'] = true;
                            $linked = true;
                        }
                    }
                    if (!$linked) {
                        $d['vinculos'][] = [
                            'id' => id('VIN'),
                            'aluno_id' => $studentId,
                            'responsavel_id' => $respId,
                            'parentesco' => $r['parentesco'],
                            'autorizado' => $r['autorizado'],
                            'financeiro' => $r['financeiro'],
                            'ativo' => true
                        ];
                    }
                }

                logAction($d, 'Aluno', ($isNew ? 'Ficha cadastrada: ' : 'Ficha atualizada: ') . $nome);
                break;

            case 'salvar_aluno':
                requireRole(['admin', 'secretaria']);

                $studentId = trim($_POST['id'] ?? '');

                $record = [
                    'id' => $studentId ?: id('ALU'),
                    'nome' => trim($_POST['nome'] ?? ''),
                    'nascimento' => $_POST['nascimento'] ?? '',
                    'cpf' => trim($_POST['cpf'] ?? ''),
                    'endereco' => trim($_POST['endereco'] ?? ''),
                    'turma' => trim($_POST['turma'] ?? ''),
                    'status' => $_POST['status'] ?? 'ativo',
                    'criado_em' => date('Y-m-d H:i:s')
                ];

                if (!$record['nome'] || !$record['nascimento']) {
                    throw new Exception('Preencha nome e data de nascimento.');
                }

                if ($record['nascimento'] > date('Y-m-d')) {
                    throw new Exception('Data de nascimento inválida.');
                }

                $existing = false;

                foreach ($d['alunos'] as $i => $student) {
                    if ($student['id'] === $studentId && $studentId) {
                        $record['criado_em'] = $student['criado_em'] ?? date('Y-m-d H:i:s');
                        $d['alunos'][$i] = $record;
                        $existing = true;
                        break;
                    }
                }

                if (!$existing) {
                    $record['codigo'] = id('SOL');
                    $d['alunos'][] = $record;
                    generateQr($d, 'aluno', $record['id']);
                }

                logAction($d, 'Aluno', 'Cadastro atualizado: ' . $record['nome']);
                break;

            case 'salvar_responsavel':
                requireRole(['admin', 'secretaria']);

                $responsibleId = trim($_POST['id'] ?? '');
                $record = [
                    'id' => $responsibleId ?: id('RES'),
                    'nome' => trim($_POST['nome'] ?? ''),
                    'cpf' => trim($_POST['cpf'] ?? ''),
                    'telefone' => trim($_POST['telefone'] ?? ''),
                    'email' => trim($_POST['email'] ?? ''),
                    'ativo' => true
                ];

                if (!$record['nome'] || !$record['telefone']) {
                    throw new Exception('Nome e telefone são obrigatórios.');
                }

                foreach ($d['responsaveis'] as $i => $r) {
                    if ($r['id'] === $responsibleId && $responsibleId) {
                        $d['responsaveis'][$i] = $record;
                        $existing = true;
                        break;
                    }
                }

                if (empty($existing)) {
                    $d['responsaveis'][] = $record;
                    generateQr($d, 'responsavel', $record['id']);
                }

                unset($existing);
                logAction($d, 'Responsável', 'Cadastro: ' . $record['nome']);
                break;

            case 'vincular':
                requireRole(['admin', 'secretaria']);

                $studentId = $_POST['aluno_id'] ?? '';
                $responsibleId = $_POST['responsavel_id'] ?? '';

                if (
                    !findRecord($d['alunos'], $studentId) ||
                    !findRecord($d['responsaveis'], $responsibleId)
                ) throw new Exception('Aluno ou responsável inválido.');

                $exists = false;
                foreach ($d['vinculos'] as $v) {
                    if ($v['aluno_id'] === $studentId &&
                        $v['responsavel_id'] === $responsibleId) {
                        $exists = true;
                    }
                }

                if (!$exists) {
                    $d['vinculos'][] = [
                        'id' => id('VIN'),
                        'aluno_id' => $studentId,
                        'responsavel_id' => $responsibleId,
                        'parentesco' => trim($_POST['parentesco'] ?? ''),
                        'autorizado' => isset($_POST['autorizado']),
                        'financeiro' => isset($_POST['financeiro']),
                        'ativo' => true
                    ];
                }
                break;

            case 'salvar_turma':
                requireRole(['admin', 'secretaria']);

                $name = trim($_POST['nome'] ?? '');
                if (!$name) throw new Exception('Informe o nome da turma.');

                foreach ($d['turmas'] as $t) {
                    if (mb_strtolower($t['nome']) === mb_strtolower($name)) {
                        throw new Exception('Já existe uma turma com este nome.');
                    }
                }

                $d['turmas'][] = [
                    'id' => id('TUR'),
                    'nome' => $name,
                    'faixa' => trim($_POST['faixa'] ?? ''),
                    'ano' => (int)date('Y'),
                    'ativo' => true
                ];
                break;

            case 'editar_turma':
                requireRole(['admin', 'secretaria']);

                $turmaId = $_POST['id'] ?? '';
                $name = trim($_POST['nome'] ?? '');
                if (!$name) throw new Exception('Informe o nome da turma.');

                $idx = null;
                foreach ($d['turmas'] as $i => $t) {
                    if ($t['id'] === $turmaId) $idx = $i;
                }
                if ($idx === null) throw new Exception('Turma não encontrada.');

                foreach ($d['turmas'] as $t) {
                    if ($t['id'] !== $turmaId && mb_strtolower($t['nome']) === mb_strtolower($name)) {
                        throw new Exception('Já existe uma turma com este nome.');
                    }
                }

                $oldName = $d['turmas'][$idx]['nome'];
                $d['turmas'][$idx]['nome'] = $name;
                $d['turmas'][$idx]['faixa'] = trim($_POST['faixa'] ?? '');

                if ($oldName !== $name) {
                    foreach ($d['alunos'] as $i => $s) {
                        if (($s['turma'] ?? '') === $oldName) $d['alunos'][$i]['turma'] = $name;
                    }
                }

                logAction($d, 'Turma', 'Turma editada: ' . $oldName . ' → ' . $name);
                break;

            case 'remover_turma':
                requireRole(['admin', 'secretaria']);

                $turmaId = $_POST['id'] ?? '';
                $turma = findRecord($d['turmas'], $turmaId);
                if (!$turma) throw new Exception('Turma não encontrada.');

                $inUse = 0;
                foreach ($d['alunos'] as $s) {
                    if (($s['turma'] ?? '') === $turma['nome']) $inUse++;
                }
                if ($inUse > 0) {
                    throw new Exception('Não é possível remover: há ' . $inUse . ' aluno(s) nesta turma. Mude os alunos de turma antes.');
                }

                $d['turmas'] = array_values(array_filter($d['turmas'], fn($t) => $t['id'] !== $turmaId));
                logAction($d, 'Turma', 'Turma removida: ' . $turma['nome']);
                break;

            case 'salvar_mensalidade':
                requireRole(['admin', 'secretaria']);

                $studentId = $_POST['aluno_id'] ?? '';
                $value = (float)str_replace(',', '.', $_POST['valor'] ?? '0');
                $due = $_POST['vencimento'] ?? '';

                if (!findRecord($d['alunos'], $studentId) || $value <= 0) {
                    throw new Exception('Aluno ou valor inválido.');
                }

                if (!preg_match('/^\d{4}-\d{2}$/', $_POST['referencia'] ?? '')) {
                    throw new Exception('Referência inválida.');
                }

                $month = $_POST['referencia'];

                foreach ($d['mensalidades'] as $m) {
                    if ($m['aluno_id'] === $studentId && $m['referencia'] === $month) {
                        throw new Exception('Já existe uma mensalidade para este aluno e referência.');
                    }
                }

                $d['mensalidades'][] = [
                    'id' => id('MEN'),
                    'aluno_id' => $studentId,
                    'referencia' => $month,
                    'valor' => round($value, 2),
                    'vencimento' => $due,
                    'status' => 'pendente',
                    'criado_em' => date('Y-m-d H:i:s')
                ];
                break;

            case 'registrar_pagamento':
                requireRole(['admin', 'secretaria']);

                $monthlyId = $_POST['mensalidade_id'] ?? '';
                $value = (float)str_replace(',', '.', $_POST['valor'] ?? '0');
                $found = false;

                foreach ($d['mensalidades'] as &$m) {
                    if ($m['id'] === $monthlyId) {
                        $found = true;
                        $alreadyPaid = 0;

                        foreach ($d['pagamentos'] as $p) {
                            if ($p['mensalidade_id'] === $monthlyId) {
                                $alreadyPaid += (float)$p['valor'];
                            }
                        }

                        if ($value <= 0 || $value > $m['valor'] - $alreadyPaid + 0.001) {
                            throw new Exception('Valor de pagamento inválido.');
                        }

                        $d['pagamentos'][] = [
                            'id' => id('PAG'),
                            'mensalidade_id' => $monthlyId,
                            'valor' => round($value, 2),
                            'forma' => $_POST['forma'] ?? 'pix',
                            'data' => date('Y-m-d H:i:s'),
                            'usuario' => $_SESSION['user']['id']
                        ];

                        $total = $alreadyPaid + $value;
                        $m['status'] = $total >= $m['valor'] - 0.001
                            ? 'pago' : 'parcial';
                        break;
                    }
                }
                unset($m);

                if (!$found) throw new Exception('Mensalidade não encontrada.');
                break;

            case 'revogar_qr':
                requireRole(['admin', 'secretaria']);

                foreach ($d['qrcodes'] as &$qr) {
                    if ($qr['id'] === ($_POST['qr_id'] ?? '')) {
                        $qr['status'] = 'revogado';
                        $qr['revogado_em'] = date('Y-m-d H:i:s');
                    }
                }
                unset($qr);
                break;

            case 'registrar_acesso':
                requireRole(['admin', 'secretaria', 'portaria']);

                $rawToken = trim($_POST['token'] ?? '');
                $qr = null;

                foreach ($d['qrcodes'] as $item) {
                    if (
                        hash_equals($item['token'], $rawToken) &&
                        $item['status'] === 'ativo'
                    ) {
                        $qr = $item;
                        break;
                    }
                }

                if (!$qr) throw new Exception('QR Code inválido ou revogado.');

                if ($qr['tipo'] === 'aluno') {
                    $studentId = $qr['titular_id'];
                } else {
                    $links = array_filter($d['vinculos'], function($v) use ($qr) {
                        return $v['responsavel_id'] === $qr['titular_id']
                            && !empty($v['ativo'])
                            && !empty($v['autorizado']);
                    });

                    if (!$links) {
                        throw new Exception('Responsável sem crianças autorizadas.');
                    }

                    $studentId = $_POST['aluno_id'] ?? '';

                    $allowed = false;
                    foreach ($links as $link) {
                        if ($link['aluno_id'] === $studentId) $allowed = true;
                    }

                    if (!$allowed) {
                        throw new Exception('Este responsável não está autorizado a retirar esta criança.');
                    }
                }

                if (!findRecord($d['alunos'], $studentId)) {
                    throw new Exception('Aluno não encontrado.');
                }

                $type = $_POST['tipo'] ?? '';

                if (!in_array($type, ['entrada', 'saida'], true)) {
                    throw new Exception('Tipo de movimentação inválido.');
                }

                $last = null;
                foreach (array_reverse($d['registros_acesso']) as $entry) {
                    if ($entry['aluno_id'] === $studentId) {
                        $last = $entry;
                        break;
                    }
                }

                if ($last && $last['tipo'] === $type) {
                    throw new Exception('A última movimentação registrada já foi ' . $type . '.');
                }

                $d['registros_acesso'][] = [
                    'id' => id('ACE'),
                    'aluno_id' => $studentId,
                    'qrcode_id' => $qr['id'],
                    'tipo' => $type,
                    'usuario' => $_SESSION['user']['nome'],
                    'data' => date('Y-m-d H:i:s')
                ];
                break;

            case 'salvar_configuracoes':
                requireRole(['admin']);

                $d['configuracoes']['escola'] = trim($_POST['escola'] ?? 'Solar Escola Infantil');
                $d['configuracoes']['telefone'] = trim($_POST['telefone'] ?? '');
                $d['configuracoes']['email'] = trim($_POST['email'] ?? '');
                break;

case 'novo_usuario':
    requireRole(['admin']);

    $name = trim($_POST['nome'] ?? '');
    $email = filter_var($_POST['email'] ?? '', FILTER_VALIDATE_EMAIL);
    $password = $_POST['senha'] ?? '';
    $profile = $_POST['perfil'] ?? '';

    if (!$name || !$email || strlen($password) < 10) {
        throw new Exception('Confira os dados e utilize uma senha com pelo menos 10 caracteres.');
    }

    if (!in_array($profile, ['admin','secretaria','portaria'], true)) {
        throw new Exception('Perfil inválido.');
    }

    foreach ($u['usuarios'] as $existingUser) {
        if (strtolower($existingUser['email']) === strtolower($email)) {
            throw new Exception('Este e-mail já está cadastrado.');
        }
    }

    $u['usuarios'][] = [
        'id' => id('USR'),
        'nome' => $name,
        'email' => $email,
        'senha' => password_hash($password, PASSWORD_DEFAULT),
        'perfil' => $profile,
        'ativo' => true
    ];

    if (!saveUsers($u)) {
        throw new Exception('Não foi possível salvar o usuário.');
    }

    logAction($d, 'Usuário', 'Novo usuário cadastrado: '.$name);
    break;

            default:
                throw new Exception('Operação não reconhecida.');
        }

        if (!saveData($d)) {
            throw new Exception('Erro ao salvar os dados.');
        }

        $_SESSION['flash'] = ['tipo' => 'success', 'mensagem' => 'Operação realizada com sucesso!'];

    } catch (Throwable $e) {
        $_SESSION['flash'] = ['tipo' => 'error', 'mensagem' => $e->getMessage()];
    }

    $redirect = $_POST['retorno'] ?? 'dashboard';
    header('Location: index.php?pagina=' . urlencode($redirect));
    exit;
}

/* CRIAÇÃO DO PRIMEIRO ADMINISTRADOR */

$u = users();

if (count($u['usuarios']) === 0):
?>
<!DOCTYPE html>
<html lang="pt-BR">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Configuração inicial | Solar</title>
<link href="https://fonts.googleapis.com/css2?family=Nunito+Sans:wght@400;500;600;700;800;900&display=swap" rel="stylesheet">
<style>
*{box-sizing:border-box}body{margin:0;background:#f7f6f2;font-family:'Nunito Sans',sans-serif;display:grid;place-items:center;min-height:100vh;padding:20px}.setup{background:white;padding:38px;border-radius:24px;width:100%;max-width:430px;box-shadow:0 15px 50px #30204412}.brand{color:#55258a;font-size:35px;font-weight:900}.brand span{color:#e66b2e}input{width:100%;padding:13px;border:1px solid #e9e5ed;border-radius:11px;margin:7px 0 17px;font:inherit}label{font-size:13px;font-weight:800;color:#554b60}button{background:#55258a;color:white;border:0;border-radius:11px;padding:14px;width:100%;font-weight:800;cursor:pointer}.error{color:#b52e38;background:#fff0f0;padding:12px;border-radius:10px}
</style>
</head>
<body>
<div class="setup">
<div class="brand">solar<span>.</span></div>
<p>Vamos preparar sua escola! Crie o primeiro usuário administrador.</p>
<?php if (!empty($error)): ?><p class="error"><?=h($error)?></p><?php endif; ?>
<form method="post">
<input type="hidden" name="csrf" value="<?=h(csrf())?>">
<label>Nome do administrador</label>
<input name="nome" required>
<label>E-mail</label>
<input type="email" name="email" required>
<label>Senha (mínimo 10 caracteres)</label>
<input type="password" name="senha" minlength="10" required>
<button name="setup_admin" value="1">Criar administrador</button>
</form>
</div>
</body>
</html>
<?php
exit;
endif;

/* TELA DE LOGIN */

$page = $_GET['pagina'] ?? 'dashboard';

if (!logged() || $page === 'login'):
?>
<!DOCTYPE html>
<html lang="pt-BR">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Entrar | Solar</title>
<link href="https://fonts.googleapis.com/css2?family=Nunito+Sans:wght@400;500;600;700;800;900&display=swap" rel="stylesheet">
<style>
*{box-sizing:border-box}body{margin:0;font-family:'Nunito Sans',sans-serif;background:#f7f6f2;min-height:100vh;display:grid;place-items:center;padding:20px}.login{display:grid;grid-template-columns:1fr 1fr;max-width:900px;width:100%;background:white;border-radius:28px;overflow:hidden;box-shadow:0 20px 70px #30204412}.visual{background:#55258a;padding:55px 40px;color:white;display:flex;flex-direction:column;justify-content:space-between;min-height:510px;position:relative;overflow:hidden}.visual:after{content:"";position:absolute;width:270px;height:270px;border:55px solid #ffffff15;border-radius:50%;right:-100px;bottom:-90px}.visual h1{font-size:49px;line-height:1.05;margin:35px 0 15px}.visual p{color:#eee2fa;line-height:1.7}.sun{font-size:45px;color:#f4c94d}.form{padding:55px 45px;display:flex;flex-direction:column;justify-content:center}.brand{font-size:32px;color:#55258a;font-weight:900}.brand span{color:#e66b2e}.form h2{font-size:26px;color:#30243d;margin:35px 0 5px}.form p{color:#898292;font-size:14px;margin-bottom:28px}label{font-size:13px;font-weight:800;color:#554b60}input{width:100%;padding:14px;border:1px solid #e9e5ed;border-radius:11px;margin:8px 0 20px;font:inherit;outline:none}input:focus{border-color:#8b62b5;box-shadow:0 0 0 3px #55258a12}button{background:#55258a;color:white;border:0;border-radius:11px;padding:15px;font:inherit;font-weight:800;cursor:pointer}button:hover{background:#43206e}.error{background:#fff0f0;color:#b52e38;padding:12px;border-radius:10px;font-size:13px}.success{background:#e5f6ed;color:#21845c;padding:12px;border-radius:10px;font-size:13px}@media(max-width:650px){.login{grid-template-columns:1fr}.visual{min-height:200px;padding:30px}.visual h1{font-size:32px;margin:15px 0}.form{padding:35px 25px}}
</style>
</head>
<body>
<div class="login">
<div class="visual">
<div><div class="sun">☀</div><h1>Um lugar para crescer, aprender e florescer.</h1><p>Solar Escola Infantil<br>Gestão escolar com cuidado em cada detalhe.</p></div>
<div style="font-size:12px;color:#e5d9f1">SOLAR · GESTÃO ESCOLAR</div>
</div>
<div class="form">
<div class="brand">solar<span>.</span></div>
<h2>Bem-vindo de volta!</h2>
<p>Acesse sua área administrativa.</p>
<?php if (!empty($error)): ?><div class="error"><?=h($error)?></div><?php endif; ?>
<?php if (isset($_GET['criado'])): ?><div class="success">Administrador criado. Faça seu primeiro acesso.</div><?php endif; ?>
<form method="post">
<input type="hidden" name="csrf" value="<?=h(csrf())?>">
<label>E-mail</label>
<input type="email" name="email" placeholder="seu@email.com" required>
<label>Senha</label>
<input type="password" name="senha" placeholder="Digite sua senha" required>
<button name="login" value="1">Entrar no Solar →</button>
</form>
</div>
</div>
</body>
</html>
<?php
exit;
endif;

requireLogin();

// A portaria só pode acessar o módulo de controle de entrada e saída.
if (userRole() === 'portaria' && $page !== 'acessos') {
    header('Location: index.php?pagina=acessos');
    exit;
}

/* ATUALIZA ESTADOS DE MENSALIDADES */

foreach ($d['mensalidades'] as &$m) {
    if (
        $m['status'] === 'pendente' &&
        !empty($m['vencimento']) &&
        $m['vencimento'] < date('Y-m-d')
    ) $m['status'] = 'atrasado';
}
unset($m);

/* DADOS DO PAINEL */

$students = $d['alunos'];
$activeStudents = count(array_filter($students, fn($s) => $s['status'] === 'ativo'));
$paid = 0;
$pending = 0;
$overdue = 0;

foreach ($d['mensalidades'] as $m) {
    if ($m['status'] === 'pago') $paid += $m['valor'];
    if ($m['status'] === 'pendente' || $m['status'] === 'parcial') $pending += $m['valor'];
    if ($m['status'] === 'atrasado') $overdue += $m['valor'];
}

$flash = $_SESSION['flash'] ?? null;
unset($_SESSION['flash']);

function activePage(string $current, string $target): string {
    return $current === $target ? 'active' : '';
}

function statusBadge(string $status): string {
    $classes = [
        'ativo' => 'green',
        'pago' => 'green',
        'pendente' => 'yellow',
        'parcial' => 'blue',
        'atrasado' => 'red',
        'inativo' => 'gray',
        'revogado' => 'red'
    ];

    return '<span class="badge ' . ($classes[$status] ?? 'gray') . '">' .
        h(ucfirst($status)) . '</span>';
}

?>
<!DOCTYPE html>
<html lang="pt-BR">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Solar | Gestão Escolar</title>
<link href="https://fonts.googleapis.com/css2?family=Nunito+Sans:wght@400;500;600;700;800;900&display=swap" rel="stylesheet">
<script src="https://cdnjs.cloudflare.com/ajax/libs/qrcodejs/1.0.0/qrcode.min.js"></script>
<script src="https://unpkg.com/html5-qrcode@2.3.8/html5-qrcode.min.js"></script>

<style>
:root{
--purple:#55258A;--purple2:#6F42A5;--orange:#E66B2E;
--green:#26966F;--yellow:#F4C94D;--bg:#F7F6F2;
--text:#30243D;--muted:#898292;--border:#EEEAF0;
--white:#fff;--sidebar:252px;
}
*{box-sizing:border-box}
body{margin:0;background:var(--bg);font-family:'Nunito Sans',sans-serif;color:var(--text)}
a{text-decoration:none;color:inherit}
button,input,select,textarea{font:inherit}
.sidebar{position:fixed;inset:0 auto 0 0;width:var(--sidebar);background:#fff;border-right:1px solid var(--border);padding:25px 17px;display:flex;flex-direction:column;z-index:20}
.logo{display:flex;align-items:center;gap:10px;padding:4px 10px 32px}
.logo img{width:42px;height:42px;object-fit:contain}
.logo strong{font-size:29px;color:var(--purple);font-weight:900;letter-spacing:-1.5px}
.logo strong span{color:var(--orange)}
.logo small{display:block;font-size:10px;color:var(--green);font-weight:800;letter-spacing:.7px}
.nav-label{font-size:10px;color:#a39aa9;font-weight:900;letter-spacing:1.2px;padding:12px 12px 8px}
.nav{display:flex;align-items:center;gap:12px;padding:12px 13px;border-radius:11px;margin:2px 0;color:#726b7c;font-size:13px;font-weight:700;transition:.2s}
.nav:hover{background:#f7f3fa;color:var(--purple)}
.nav.active{background:#f1e9f8;color:var(--purple)}
.nav .ico{font-size:17px;width:20px;text-align:center}
.sidebar-bottom{margin-top:auto;border-top:1px solid var(--border);padding-top:15px}
.profile{display:flex;align-items:center;gap:10px;padding:12px}
.avatar{width:38px;height:38px;background:#f1e8fa;border-radius:13px;display:grid;place-items:center;color:var(--purple);font-weight:900}
.profile strong{display:block;font-size:12px}
.profile small{color:var(--muted);font-size:10px}
.main{margin-left:var(--sidebar);min-height:100vh}
.topbar{height:76px;background:#fff;border-bottom:1px solid var(--border);display:flex;align-items:center;justify-content:space-between;padding:0 35px;position:sticky;top:0;z-index:10}
.top-title{font-weight:800;font-size:14px}
.top-right{display:flex;align-items:center;gap:12px;font-size:12px;color:var(--muted)}
.content{padding:32px 35px;max-width:1600px;margin:auto}
.welcome{display:flex;justify-content:space-between;align-items:center;margin-bottom:26px}
h1{font-size:27px;margin:0 0 5px;font-weight:900;letter-spacing:-.7px}
.subtitle{font-size:13px;color:var(--muted)}
.button{border:0;background:var(--purple);color:white;padding:11px 17px;border-radius:10px;font-size:12px;font-weight:800;cursor:pointer;display:inline-flex;align-items:center;justify-content:center;gap:7px}
.button:hover{background:#43206e}
.button.orange{background:var(--orange)}
.button.green{background:var(--green)}
.button.light{background:#f1e9f8;color:var(--purple)}
.button.gray{background:#f1eff3;color:#62596b}
.button.danger{background:#fff0f0;color:#b52e38}
.stats{display:grid;grid-template-columns:repeat(4,1fr);gap:16px;margin-bottom:23px}
.stat{background:#fff;border:1px solid var(--border);border-radius:17px;padding:20px;position:relative;overflow:hidden}
.stat-icon{width:39px;height:39px;display:grid;place-items:center;border-radius:12px;font-size:18px;margin-bottom:17px}
.stat .number{font-size:27px;font-weight:900;letter-spacing:-1px}
.stat .label{font-size:12px;color:var(--muted);font-weight:700;margin-top:3px}
.stat.purple .stat-icon{background:#f1e8fa;color:var(--purple)}
.stat.green .stat-icon{background:#e3f4eb;color:var(--green)}
.stat.orange .stat-icon{background:#fff0e5;color:var(--orange)}
.stat.yellow .stat-icon{background:#fff7dc;color:#b18a1e}
.grid-main{display:grid;grid-template-columns:1.4fr 1fr;gap:17px}
.panel{background:white;border:1px solid var(--border);border-radius:17px;padding:21px;margin-bottom:17px;min-width:0}
.panel-head{display:flex;justify-content:space-between;align-items:center;margin-bottom:17px;gap:10px}
.panel-head h3{font-size:15px;margin:0;font-weight:900}
.panel-head small{font-size:11px;color:var(--muted)}
.quick{display:grid;grid-template-columns:repeat(3,1fr);gap:10px}
.quick a{border:1px solid var(--border);border-radius:13px;padding:15px 10px;text-align:center;font-size:11px;font-weight:800;transition:.2s}
.quick a:hover{border-color:#cbb6dc;background:#faf7fc}
.quick span{font-size:21px;display:block;margin-bottom:8px}
table{width:100%;border-collapse:collapse;font-size:12px}
th{text-align:left;color:#9a929f;font-size:10px;text-transform:uppercase;letter-spacing:.6px;padding:12px 10px;border-bottom:1px solid var(--border)}
td{padding:14px 10px;border-bottom:1px solid #f2eff3}
tr:last-child td{border-bottom:0}
.badge{font-size:10px;font-weight:900;padding:5px 9px;border-radius:20px;display:inline-block}
.badge.green{background:#e4f5eb;color:#21845c}
.badge.yellow{background:#fff5d8;color:#a77d14}
.badge.red{background:#fff0f0;color:#bb4048}
.badge.blue{background:#eaf0ff;color:#5267a7}
.badge.gray{background:#f0eef2;color:#777}
.search{width:100%;padding:12px 14px;border:1px solid var(--border);border-radius:10px;background:white;font-size:12px;outline:none}
.search:focus,.field:focus{border-color:#9874b7;box-shadow:0 0 0 3px #55258a10}
.toolbar{display:flex;gap:10px;margin-bottom:17px;align-items:center;flex-wrap:wrap}
.toolbar .search{max-width:330px}
.field{width:100%;padding:11px 12px;border:1px solid var(--border);border-radius:9px;background:white;outline:none;font-size:12px}
.form-grid{display:grid;grid-template-columns:repeat(2,1fr);gap:15px}
.form-group{margin-bottom:13px}
.form-group label{display:block;font-size:11px;font-weight:900;color:#655b6d;margin-bottom:7px}
.form-group.full{grid-column:1/-1}
.form-group textarea{min-height:80px;resize:vertical}
.form-actions{display:flex;gap:9px;justify-content:flex-end;margin-top:12px}
.empty{text-align:center;padding:35px 15px;color:var(--muted);font-size:12px}
.empty strong{display:block;color:var(--text);font-size:14px;margin-bottom:5px}
.alert{padding:13px 16px;border-radius:11px;margin-bottom:17px;font-size:12px;font-weight:700}
.alert.success{background:#e5f6ed;color:#21845c}
.alert.error{background:#fff0f0;color:#b52e38}
.modal{display:none;position:fixed;inset:0;background:#21152d77;z-index:50;align-items:center;justify-content:center;padding:15px}
.modal.open{display:flex}
.modal-card{background:white;border-radius:19px;width:100%;max-width:600px;max-height:90vh;overflow:auto;padding:25px}
.modal-head{display:flex;justify-content:space-between;align-items:center;margin-bottom:20px}
.modal-head h3{margin:0;font-size:18px}
.close{border:0;background:#f3f0f5;border-radius:8px;width:32px;height:32px;cursor:pointer}
.qr-card{border:1px solid var(--border);border-radius:15px;padding:20px;text-align:center;background:white;width:260px;max-width:100%;margin:10px auto}
.qr-card .school{color:var(--purple);font-weight:900;font-size:20px}
.qr-card .qr-name{font-weight:900;margin:12px 0 4px}
.qr-card small{color:var(--muted);font-size:10px}
#reader{width:100%;max-width:480px;margin:0 auto}
.scanner-area{background:#f7f6f2;border-radius:13px;padding:15px}
.menu-mobile{display:none;background:none;border:0;font-size:22px;color:var(--purple)}
.toast{position:fixed;right:20px;bottom:20px;background:#30243d;color:white;padding:13px 19px;border-radius:12px;z-index:100;font-size:12px}
.footer-note{font-size:10px;color:#aaa2ad;text-align:center;padding:20px}
@media(max-width:1050px){.stats{grid-template-columns:repeat(2,1fr)}.grid-main{grid-template-columns:1fr}}
@media(max-width:760px){:root{--sidebar:0px}.sidebar{transform:translateX(-260px);width:250px;transition:.25s}.sidebar.open{transform:translateX(0)}.main{margin-left:0}.topbar{padding:0 18px}.menu-mobile{display:block}.content{padding:23px 16px}.welcome{align-items:flex-start;gap:12px;flex-direction:column}.stats{gap:10px}.stat{padding:14px}.stat .number{font-size:23px}.quick{grid-template-columns:repeat(2,1fr)}table{min-width:650px}.panel.table-panel{overflow-x:auto}.form-grid{grid-template-columns:1fr}.form-group.full{grid-column:auto}}
</style>
</head>
<body>

<aside class="sidebar" id="sidebar">
    <div class="logo">
        <div style="font-size:35px;color:#f4c94d">☀</div>
        <div><strong>solar<span>.</span></strong><small>ESCOLA INFANTIL</small></div>
    </div>

    <div class="nav-label">MENU PRINCIPAL</div>

    <a class="nav <?=activePage($page,'dashboard')?>" href="index.php">
        <span class="ico">▦</span> Visão geral
    </a>
    <a class="nav <?=activePage($page,'alunos')?>" href="?pagina=alunos">
        <span class="ico">♧</span> Alunos
    </a>
    <a class="nav <?=activePage($page,'responsaveis')?>" href="?pagina=responsaveis">
        <span class="ico">♙</span> Responsáveis
    </a>
    <a class="nav <?=activePage($page,'turmas')?>" href="?pagina=turmas">
        <span class="ico">▤</span> Turmas
    </a>

    <div class="nav-label">GESTÃO DA ESCOLA</div>

    <a class="nav <?=activePage($page,'financeiro')?>" href="?pagina=financeiro">
        <span class="ico">◈</span> Financeiro
    </a>
    <a class="nav <?=activePage($page,'crachas')?>" href="?pagina=crachas">
        <span class="ico">▦</span> Crachás QR
    </a>
    <a class="nav <?=activePage($page,'acessos')?>" href="?pagina=acessos">
        <span class="ico">⇄</span> Controle de entrada
    </a>
    <a class="nav <?=activePage($page,'relatorios')?>" href="?pagina=relatorios">
        <span class="ico">▧</span> Relatórios
    </a>

    <?php if (userRole() === 'admin'): ?>
    <div class="nav-label">ADMINISTRAÇÃO</div>
    <a class="nav <?=activePage($page,'usuarios')?>" href="?pagina=usuarios">
        <span class="ico">♙</span> Equipe
    </a>
    <a class="nav <?=activePage($page,'configuracoes')?>" href="?pagina=configuracoes">
        <span class="ico">⚙</span> Configurações
    </a>
    <?php endif; ?>

    <div class="sidebar-bottom">
        <div class="profile">
            <div class="avatar"><?=h(mb_substr($_SESSION['user']['nome'],0,1))?></div>
            <div><strong><?=h($_SESSION['user']['nome'])?></strong><small><?=h(userRole())?></small></div>
        </div>
        <a class="nav" href="?sair=1"><span class="ico">↪</span> Sair do sistema</a>
    </div>
</aside>

<main class="main">
<header class="topbar">
    <div style="display:flex;align-items:center;gap:12px">
        <button class="menu-mobile" onclick="document.getElementById('sidebar').classList.toggle('open')">☰</button>
        <div class="top-title">Solar <span style="color:#b5acba">/</span> <?=h(ucfirst(str_replace('-',' ',$page)))?></div>
    </div>
    <div class="top-right">
        <span>☀ <?=date('d/m/Y')?></span>
        <div class="avatar"><?=h(mb_substr($_SESSION['user']['nome'],0,1))?></div>
    </div>
</header>

<section class="content">

<?php if ($flash): ?>
<div class="alert <?=h($flash['tipo'])?>"><?=h($flash['mensagem'])?></div>
<?php endif; ?>

<?php if ($page === 'dashboard'): ?>

<div class="welcome">
    <div>
        <h1>Olá, <?=h(explode(' ',$_SESSION['user']['nome'])[0])?>! ☀</h1>
        <div class="subtitle">Veja o que está acontecendo na sua escola hoje.</div>
    </div>
    <?php if (canManage()): ?>
    <a class="button" href="?pagina=alunos">＋ Novo aluno</a>
    <?php endif; ?>
</div>

<div class="stats">
    <div class="stat purple"><div class="stat-icon">♧</div><div class="number"><?=number_format($activeStudents,0,',','.')?></div><div class="label">Alunos ativos</div></div>
    <div class="stat green"><div class="stat-icon">✓</div><div class="number"><?=money($paid)?></div><div class="label">Pagamentos registrados</div></div>
    <div class="stat orange"><div class="stat-icon">◷</div><div class="number"><?=money($pending)?></div><div class="label">Mensalidades pendentes</div></div>
    <div class="stat yellow"><div class="stat-icon">!</div><div class="number"><?=money($overdue)?></div><div class="label">Mensalidades atrasadas</div></div>
</div>

<div class="panel">
    <div class="panel-head"><h3>Acessos rápidos</h3><small>Atalhos da secretaria</small></div>
    <div class="quick">
        <a href="?pagina=alunos"><span>♧</span>Alunos</a>
        <a href="?pagina=responsaveis"><span>♙</span>Responsáveis</a>
        <a href="?pagina=financeiro"><span>◈</span>Financeiro</a>
        <a href="?pagina=crachas"><span>▦</span>Crachás QR</a>
        <a href="?pagina=acessos"><span>⇄</span>Controle de entrada</a>
        <a href="?pagina=relatorios"><span>▧</span>Relatórios</a>
    </div>
</div>

<div class="grid-main">
    <div class="panel table-panel">
        <div class="panel-head"><h3>Últimos alunos cadastrados</h3><a href="?pagina=alunos" style="font-size:11px;color:var(--purple)">Ver todos →</a></div>
        <table>
            <thead><tr><th>Aluno</th><th>Turma</th><th>Situação</th></tr></thead>
            <tbody>
            <?php foreach (array_slice(array_reverse($students),0,6) as $s): ?>
            <tr><td><strong><?=h($s['nome'])?></strong><br><small style="color:#999"><?=h($s['codigo'] ?? '')?></small></td><td><?=h($s['turma'] ?: 'Não definida')?></td><td><?=statusBadge($s['status'])?></td></tr>
            <?php endforeach; ?>
            <?php if (!$students): ?><tr><td colspan="3" class="empty">Nenhum aluno cadastrado ainda.</td></tr><?php endif; ?>
            </tbody>
        </table>
    </div>
    <div class="panel">
        <div class="panel-head"><h3>Resumo financeiro</h3></div>
        <div style="padding:9px 0">
            <div style="font-size:12px;color:var(--muted)">Total recebido</div>
            <div style="font-size:25px;font-weight:900;color:var(--green);margin:4px 0 20px"><?=money($paid)?></div>
            <div style="height:8px;border-radius:10px;background:#f0edf2;overflow:hidden"><div style="height:100%;background:var(--green);width:<?=($paid+$pending+$overdue)>0?min(100,($paid/($paid+$pending+$overdue))*100):0?>%"></div></div>
            <div style="display:flex;justify-content:space-between;margin-top:15px;font-size:11px"><span>Em aberto</span><strong><?=money($pending+$overdue)?></strong></div>
            <div style="display:flex;justify-content:space-between;margin-top:10px;font-size:11px"><span>Atrasado</span><strong style="color:#c34d55"><?=money($overdue)?></strong></div>
        </div>
    </div>
</div>

<?php elseif ($page === 'alunos'): ?>

<?php
$fichas = [];
foreach ($students as $s) {
    $rs = [];
    foreach ($d['vinculos'] as $v) {
        if ($v['aluno_id'] !== $s['id'] || empty($v['ativo'])) continue;
        $r = findRecord($d['responsaveis'], $v['responsavel_id']);
        if (!$r) continue;
        $rs[] = [
            'id' => $r['id'],
            'nome' => $r['nome'],
            'cpf' => $r['cpf'] ?? '',
            'telefone' => $r['telefone'] ?? '',
            'email' => $r['email'] ?? '',
            'parentesco' => $v['parentesco'] ?? '',
            'autorizado' => !empty($v['autorizado']),
            'financeiro' => !empty($v['financeiro'])
        ];
    }
    $fichas[$s['id']] = ['aluno' => $s, 'responsaveis' => $rs];
}
?>
<script>const fichas = <?=json_encode($fichas, JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT)?>;</script>

<div class="welcome">
    <div><h1>Alunos</h1><div class="subtitle">Ficha completa: aluno, responsáveis, turma e QR Codes.</div></div>
    <?php if (canManage()): ?><button class="button" onclick="novaFicha()">＋ Cadastrar aluno</button><?php endif; ?>
</div>

<div class="panel">
    <div class="toolbar">
        <input class="search" id="searchStudents" placeholder="⌕ Buscar por nome ou matrícula..." oninput="filterTable(this,'studentsTable')">
        <span class="subtitle"><?=count($students)?> cadastro(s)</span>
    </div>
    <div style="overflow-x:auto">
    <table id="studentsTable">
    <thead><tr><th>Matrícula</th><th>Nome</th><th>Código</th><th>Nascimento</th><th>Turma</th><th>Situação</th><th>Ação</th></tr></thead>
    <tbody>
    <?php foreach ($students as $s): ?>
    <tr>
        <td><strong><?=h($s['matricula'] ?? '-')?></strong></td>
        <td><strong><?=h($s['nome'])?></strong></td>
        <td><?=h($s['codigo'] ?? '')?></td>
        <td><?=!empty($s['nascimento'])?date('d/m/Y',strtotime($s['nascimento'])):'-'?></td>
        <td><?=h($s['turma'] ?: '-')?></td>
        <td><?=statusBadge($s['status'])?></td>
        <td style="white-space:nowrap">
            <button class="button light" onclick='showStudent(<?=json_encode($s,JSON_HEX_APOS|JSON_HEX_QUOT|JSON_HEX_TAG|JSON_HEX_AMP)?>)'>Visualizar</button>
            <?php if (canManage()): ?><button class="button" onclick="editFicha('<?=h($s['id'])?>')">Editar</button><?php endif; ?>
        </td>
    </tr>
    <?php endforeach; ?>
    </tbody>
    </table>
    <?php if (!$students): ?><div class="empty"><strong>Sua escola está começando!</strong>Cadastre o primeiro aluno para preencher esta lista.</div><?php endif; ?>
    </div>
</div>

<?php elseif ($page === 'responsaveis'): ?>

<div class="welcome">
    <div><h1>Responsáveis</h1><div class="subtitle">Cadastros e vínculos familiares.</div></div>
    <?php if (canManage()): ?><button class="button" onclick="openModal('responsavelModal')">＋ Novo responsável</button><?php endif; ?>
</div>
<div class="panel table-panel">
<table>
<thead><tr><th>Nome</th><th>CPF</th><th>Telefone</th><th>Filhos vinculados</th><th>QR</th></tr></thead>
<tbody>
<?php foreach ($d['responsaveis'] as $r):
$links = array_filter($d['vinculos'],fn($v)=>$v['responsavel_id']===$r['id'] && !empty($v['ativo']));
$qr = getQr($d,$r['id'],'responsavel');
?>
<tr>
<td><strong><?=h($r['nome'])?></strong></td><td><?=h($r['cpf'])?></td><td><?=h($r['telefone'])?></td>
<td><?=count($links)?></td>
<td><?= $qr ? '<span class="badge green">Ativo</span>' : '<span class="badge gray">Sem QR</span>' ?></td>
</tr>
<?php endforeach; ?>
</tbody>
</table>
<?php if (!$d['responsaveis']): ?><div class="empty">Nenhum responsável cadastrado.</div><?php endif; ?>
</div>

<div class="panel">
<div class="panel-head"><h3>Vincular responsável a uma criança</h3></div>
<?php if (canManage()): ?>
<form method="post">
<input type="hidden" name="csrf" value="<?=h(csrf())?>">
<input type="hidden" name="acao" value="vincular">
<input type="hidden" name="retorno" value="responsaveis">
<div class="form-grid">
<div class="form-group"><label>Criança</label><select class="field" name="aluno_id" required><option value="">Selecione</option><?php foreach ($students as $s): ?><option value="<?=h($s['id'])?>"><?=h($s['nome'])?></option><?php endforeach; ?></select></div>
<div class="form-group"><label>Responsável</label><select class="field" name="responsavel_id" required><option value="">Selecione</option><?php foreach ($d['responsaveis'] as $r): ?><option value="<?=h($r['id'])?>"><?=h($r['nome'])?></option><?php endforeach; ?></select></div>
<div class="form-group"><label>Parentesco</label><input class="field" name="parentesco" placeholder="Mãe, pai, avó..."></div>
<div class="form-group" style="display:flex;gap:18px;align-items:center;padding-top:20px"><label><input type="checkbox" name="autorizado" style="width:auto"> Autorizado a retirar</label><label><input type="checkbox" name="financeiro" style="width:auto"> Responsável financeiro</label></div>
</div>
<div class="form-actions"><button class="button">Salvar vínculo</button></div>
</form>
<?php endif; ?>
</div>

<?php elseif ($page === 'turmas'): ?>

<div class="welcome"><div><h1>Turmas</h1><div class="subtitle">Organize as turmas da escola.</div></div></div>
<div class="panel">
<?php if (canManage()): ?>
<form method="post" class="toolbar">
<input type="hidden" name="csrf" value="<?=h(csrf())?>">
<input type="hidden" name="acao" value="salvar_turma">
<input type="hidden" name="retorno" value="turmas">
<input class="field" name="nome" placeholder="Nome da turma" required style="max-width:230px">
<input class="field" name="faixa" placeholder="Faixa etária" style="max-width:180px">
<button class="button">＋ Criar turma</button>
</form>
<?php endif; ?>
<table><thead><tr><th>Turma</th><th>Faixa etária</th><th>Ano</th><th>Alunos</th><?php if (canManage()): ?><th>Ações</th><?php endif; ?></tr></thead><tbody>
<?php foreach ($d['turmas'] as $t):
$qtdAlunos = count(array_filter($students, fn($s) => ($s['turma'] ?? '') === $t['nome']));
?>
<tr>
<td><strong><?=h($t['nome'])?></strong></td>
<td><?=h($t['faixa'])?></td>
<td><?=h($t['ano'])?></td>
<td><?=$qtdAlunos?></td>
<?php if (canManage()): ?>
<td style="white-space:nowrap">
<button type="button" class="button light" data-id="<?=h($t['id'])?>" data-nome="<?=h($t['nome'])?>" data-faixa="<?=h($t['faixa'])?>" onclick="editTurma(this)">Editar</button>
<form method="post" style="display:inline" onsubmit="return confirm('Remover a turma «<?=h($t['nome'])?>»?')">
<input type="hidden" name="csrf" value="<?=h(csrf())?>">
<input type="hidden" name="acao" value="remover_turma">
<input type="hidden" name="retorno" value="turmas">
<input type="hidden" name="id" value="<?=h($t['id'])?>">
<button class="button danger">Remover</button>
</form>
</td>
<?php endif; ?>
</tr>
<?php endforeach; ?>
</tbody></table>
<?php if (!$d['turmas']): ?><div class="empty">Nenhuma turma criada.</div><?php endif; ?>
</div>

<?php if (canManage()): ?>
<div class="modal" id="turmaModal">
<div class="modal-card">
<div class="modal-head"><h3>Editar turma</h3><button class="close" onclick="closeModal('turmaModal')">×</button></div>
<form method="post">
<input type="hidden" name="csrf" value="<?=h(csrf())?>">
<input type="hidden" name="acao" value="editar_turma">
<input type="hidden" name="retorno" value="turmas">
<input type="hidden" name="id" id="turmaEditId">
<div class="form-group"><label>Nome da turma</label><input class="field" name="nome" id="turmaEditNome" required></div>
<div class="form-group"><label>Faixa etária</label><input class="field" name="faixa" id="turmaEditFaixa"></div>
<div class="form-actions"><button type="button" class="button gray" onclick="closeModal('turmaModal')">Cancelar</button><button class="button">Salvar turma</button></div>
</form>
</div>
</div>
<script>
function editTurma(btn){
    document.getElementById('turmaEditId').value=btn.dataset.id;
    document.getElementById('turmaEditNome').value=btn.dataset.nome;
    document.getElementById('turmaEditFaixa').value=btn.dataset.faixa;
    openModal('turmaModal');
}
</script>
<?php endif; ?>

<?php elseif ($page === 'financeiro'): ?>

<div class="welcome">
<div><h1>Financeiro</h1><div class="subtitle">Controle manual das mensalidades escolares.</div></div>
<?php if (canManage()): ?><button class="button" onclick="openModal('mensalidadeModal')">＋ Nova mensalidade</button><?php endif; ?>
</div>
<div class="stats">
<div class="stat green"><div class="stat-icon">✓</div><div class="number"><?=money($paid)?></div><div class="label">Recebido</div></div>
<div class="stat yellow"><div class="stat-icon">◷</div><div class="number"><?=money($pending)?></div><div class="label">Pendente</div></div>
<div class="stat orange"><div class="stat-icon">!</div><div class="number"><?=money($overdue)?></div><div class="label">Atrasado</div></div>
<div class="stat purple"><div class="stat-icon">▤</div><div class="number"><?=count($d['mensalidades'])?></div><div class="label">Lançamentos</div></div>
</div>
<div class="panel table-panel">
<table>
<thead><tr><th>Aluno</th><th>Referência</th><th>Vencimento</th><th>Valor</th><th>Situação</th><th>Operação</th></tr></thead>
<tbody>
<?php foreach ($d['mensalidades'] as $m):
$received = 0;
foreach ($d['pagamentos'] as $p) if ($p['mensalidade_id']===$m['id']) $received += $p['valor'];
$status = $m['status'];
if ($status !== 'pago' && $status !== 'cancelado' && $m['vencimento'] < date('Y-m-d')) $status = 'atrasado';
?>
<tr>
<td><strong><?=h(studentName($d,$m['aluno_id']))?></strong></td>
<td><?=h($m['referencia'])?></td>
<td><?=date('d/m/Y',strtotime($m['vencimento']))?></td>
<td><?=money($m['valor'])?><br><small style="color:#999">Pago: <?=money($received)?></small></td>
<td><?=statusBadge($status)?></td>
<td>
<?php if (canManage() && $status !== 'pago' && $status !== 'cancelado'): ?>
<button class="button green" onclick="payModal('<?=h($m['id'])?>',<?=max(0,$m['valor']-$received)?>)">Registrar</button>
<?php endif; ?>
</td>
</tr>
<?php endforeach; ?>
</tbody>
</table>
<?php if (!$d['mensalidades']): ?><div class="empty">Nenhuma mensalidade lançada.</div><?php endif; ?>
</div>

<?php elseif ($page === 'crachas'): ?>

<div class="welcome"><div><h1>Crachás QR</h1><div class="subtitle">Identificação individual de crianças e responsáveis.</div></div></div>
<div class="panel">
<div class="panel-head"><h3>Crachás das crianças</h3><small><?=count($students)?> aluno(s)</small></div>
<div style="display:grid;grid-template-columns:repeat(auto-fill,minmax(210px,1fr));gap:13px">
<?php foreach ($students as $s):
$qr = getQr($d,$s['id'],'aluno');
?>
<div style="border:1px solid var(--border);border-radius:14px;padding:15px;text-align:center">
<strong><?=h($s['nome'])?></strong>
<div id="qr-<?=h($s['id'])?>" style="display:flex;justify-content:center;margin:12px"></div>
<small style="color:var(--muted)"><?=h($s['codigo'] ?? '')?></small><br>
<?php if ($qr): ?>
<button class="button light" style="margin-top:10px" onclick="printBadge('<?=h($s['id'])?>','<?=h($s['nome'])?>','<?=h($qr['token'])?>','CRIANÇA')">Imprimir crachá</button>
<?php else: ?><span class="badge gray">QR indisponível</span><?php endif; ?>
</div>
<?php endforeach; ?>
</div>
</div>

<div class="panel">
<div class="panel-head"><h3>Crachás dos responsáveis</h3></div>
<div style="display:grid;grid-template-columns:repeat(auto-fill,minmax(210px,1fr));gap:13px">
<?php foreach ($d['responsaveis'] as $r):
$qr = getQr($d,$r['id'],'responsavel');
?>
<div style="border:1px solid var(--border);border-radius:14px;padding:15px;text-align:center">
<strong><?=h($r['nome'])?></strong>
<div id="qr-<?=h($r['id'])?>" style="display:flex;justify-content:center;margin:12px"></div>
<small style="color:var(--muted)"><?=h($r['telefone'])?></small><br>
<?php if ($qr): ?>
<button class="button light" style="margin-top:10px" onclick="printBadge('<?=h($r['id'])?>','<?=h($r['nome'])?>','<?=h($qr['token'])?>','RESPONSÁVEL')">Imprimir crachá</button>
<?php endif; ?>
</div>
<?php endforeach; ?>
</div>
</div>

<?php
/* Os QR Codes são desenhados no navegador usando os tokens emitidos pelo servidor. */
?>

<?php elseif ($page === 'acessos'): ?>

<div class="welcome"><div><h1>Controle de entrada</h1><div class="subtitle">Registre entradas e saídas com leitura de QR Code.</div></div></div>
<div class="panel">
<div class="panel-head"><h3>Leitor de QR Code</h3><span class="badge green">Câmera</span></div>
<div class="scanner-area">
<div id="reader"></div>
<p class="subtitle" style="text-align:center">Permita o acesso à câmera para iniciar a leitura.</p>
</div>
<div id="scanResult" style="margin-top:15px"></div>
</div>

<div class="panel">
<div class="panel-head"><h3>Últimas movimentações</h3></div>
<table>
<thead><tr><th>Aluno</th><th>Tipo</th><th>Data e hora</th><th>Funcionário</th></tr></thead>
<tbody>
<?php foreach (array_slice(array_reverse($d['registros_acesso']),0,15) as $a): ?>
<tr><td><strong><?=h(studentName($d,$a['aluno_id']))?></strong></td><td><?=statusBadge($a['tipo']==='entrada'?'ativo':'blue')?></td><td><?=date('d/m/Y H:i',strtotime($a['data']))?></td><td><?=h($a['usuario'])?></td></tr>
<?php endforeach; ?>
</tbody>
</table>
</div>

<?php elseif ($page === 'relatorios'): ?>

<div class="welcome"><div><h1>Relatórios</h1><div class="subtitle">Resumo administrativo da escola.</div></div><button class="button light" onclick="window.print()">Imprimir página</button></div>
<div class="stats">
<div class="stat purple"><div class="stat-icon">♧</div><div class="number"><?=count($d['alunos'])?></div><div class="label">Total de alunos</div></div>
<div class="stat green"><div class="stat-icon">♙</div><div class="number"><?=count($d['responsaveis'])?></div><div class="label">Responsáveis</div></div>
<div class="stat orange"><div class="stat-icon">◈</div><div class="number"><?=count($d['mensalidades'])?></div><div class="label">Mensalidades</div></div>
<div class="stat yellow"><div class="stat-icon">⇄</div><div class="number"><?=count($d['registros_acesso'])?></div><div class="label">Movimentações</div></div>
</div>
<div class="panel">
<div class="panel-head"><h3>Histórico de operações</h3></div>
<table><thead><tr><th>Data</th><th>Usuário</th><th>Ação</th><th>Descrição</th></tr></thead><tbody>
<?php foreach (array_slice(array_reverse($d['historico']),0,50) as $item): ?>
<tr><td><?=h($item['data'])?></td><td><?=h($item['usuario'])?></td><td><?=h($item['acao'])?></td><td><?=h($item['descricao'])?></td></tr>
<?php endforeach; ?>
</tbody></table>
</div>

<?php elseif ($page === 'configuracoes' && userRole() === 'admin'): ?>

<div class="welcome"><div><h1>Configurações</h1><div class="subtitle">Informações institucionais.</div></div></div>
<div class="panel">
<form method="post">
<input type="hidden" name="csrf" value="<?=h(csrf())?>">
<input type="hidden" name="acao" value="salvar_configuracoes">
<input type="hidden" name="retorno" value="configuracoes">
<div class="form-grid">
<div class="form-group full"><label>Nome da escola</label><input class="field" name="escola" value="<?=h($d['configuracoes']['escola'])?>" required></div>
<div class="form-group"><label>Telefone</label><input class="field" name="telefone" value="<?=h($d['configuracoes']['telefone'])?>"></div>
<div class="form-group"><label>E-mail</label><input class="field" type="email" name="email" value="<?=h($d['configuracoes']['email'])?>"></div>
</div>
<button class="button">Salvar configurações</button>
</form>
</div>

<?php elseif ($page === 'usuarios' && userRole() === 'admin'): ?>

<div class="welcome"><div><h1>Equipe</h1><div class="subtitle">Gerencie quem pode acessar o Solar.</div></div></div>
<div class="panel">
<div class="panel-head"><h3>Usuários cadastrados</h3></div>
<table><thead><tr><th>Nome</th><th>E-mail</th><th>Perfil</th><th>Status</th></tr></thead><tbody>
<?php foreach ($u['usuarios'] as $usr): ?>
<tr><td><strong><?=h($usr['nome'])?></strong></td><td><?=h($usr['email'])?></td><td><?=h($usr['perfil'])?></td><td><?=!empty($usr['ativo'])?statusBadge('ativo'):statusBadge('inativo')?></td></tr>
<?php endforeach; ?>
</tbody></table>
</div>
<div class="panel">
<div class="panel-head"><h3>Novo usuário</h3></div>
<form method="post">
<input type="hidden" name="csrf" value="<?=h(csrf())?>">
<input type="hidden" name="acao" value="novo_usuario">
<input type="hidden" name="retorno" value="usuarios">
<div class="form-grid">
<div class="form-group"><label>Nome</label><input class="field" name="nome" required></div>
<div class="form-group"><label>E-mail</label><input class="field" type="email" name="email" required></div>
<div class="form-group"><label>Senha</label><input class="field" type="password" name="senha" minlength="10" required></div>
<div class="form-group"><label>Perfil</label><select class="field" name="perfil"><option value="secretaria">Secretaria</option><option value="portaria">Portaria</option><option value="admin">Administrador</option></select></div>
</div>
<button class="button">Criar usuário</button>
</form>
</div>

<?php else: ?>

<div class="panel">
<h2>Página não encontrada</h2>
<p class="subtitle">A página solicitada não existe ou você não tem permissão para acessá-la.</p>
<a class="button" href="index.php">Voltar ao início</a>
</div>

<?php endif; ?>

<div class="footer-note">SOLAR · Gestão Escolar · Versão <?=APP_VERSION?></div>
</section>
</main>

<!-- MODAL FICHA DO ALUNO (cadastro e edição) -->
<div class="modal" id="alunoModal">
<div class="modal-card" style="max-width:780px">
<div class="modal-head"><h3 id="fichaTitulo">Novo aluno</h3><button class="close" onclick="closeModal('alunoModal')">×</button></div>
<form method="post" id="fichaForm">
<input type="hidden" name="csrf" value="<?=h(csrf())?>">
<input type="hidden" name="acao" value="salvar_ficha">
<input type="hidden" name="retorno" value="alunos">
<input type="hidden" name="id" value="">

<div style="font-size:11px;font-weight:900;color:var(--purple);letter-spacing:.8px;margin-bottom:12px">DADOS DO ALUNO</div>
<div class="form-grid">
<div class="form-group"><label>Matrícula</label><input class="field" id="fichaMatricula" value="Gerada automaticamente" readonly style="background:#f7f6f2"></div>
<div class="form-group"><label>Situação</label><select class="field" name="status"><option value="ativo">Ativo</option><option value="inativo">Inativo</option></select></div>
<div class="form-group full"><label>Nome completo *</label><input class="field" name="nome" required></div>
<div class="form-group"><label>Data de nascimento *</label><input class="field" type="date" name="nascimento" required></div>
<div class="form-group"><label>CPF (opcional)</label><input class="field" name="cpf"></div>
<div class="form-group"><label>Turma</label><select class="field" name="turma"><option value="">Não definida</option><?php foreach ($d['turmas'] as $t): ?><option value="<?=h($t['nome'])?>"><?=h($t['nome'])?></option><?php endforeach; ?></select></div>
<div class="form-group"><label>Endereço</label><input class="field" name="endereco"></div>
</div>

<?php for ($i = 0; $i < 2; $i++): ?>
<div style="border:1px solid var(--border);border-radius:13px;padding:15px;margin:6px 0 14px">
<div style="font-size:11px;font-weight:900;color:var(--purple);letter-spacing:.8px;margin-bottom:12px">RESPONSÁVEL <?=$i+1?><?=$i===0?' *':' (opcional)'?></div>
<input type="hidden" name="resp[<?=$i?>][id]" value="">
<div class="form-grid">
<div class="form-group full"><label>Nome completo<?=$i===0?' *':''?></label><input class="field" name="resp[<?=$i?>][nome]"></div>
<div class="form-group"><label>CPF</label><input class="field" name="resp[<?=$i?>][cpf]"></div>
<div class="form-group"><label>Telefone</label><input class="field" name="resp[<?=$i?>][telefone]"></div>
<div class="form-group"><label>E-mail</label><input class="field" type="email" name="resp[<?=$i?>][email]"></div>
<div class="form-group"><label>Parentesco</label><input class="field" name="resp[<?=$i?>][parentesco]" placeholder="Mãe, pai, avó..."></div>
<div class="form-group full" style="display:flex;gap:18px;flex-wrap:wrap">
<label style="display:flex;align-items:center;gap:6px"><input type="checkbox" name="resp[<?=$i?>][autorizado]" style="width:auto"> Autorizado a retirar</label>
<label style="display:flex;align-items:center;gap:6px"><input type="checkbox" name="resp[<?=$i?>][financeiro]" style="width:auto"> Responsável financeiro</label>
</div>
</div>
</div>
<?php endfor; ?>

<div class="subtitle" style="margin-bottom:6px">Os QR Codes do aluno e dos responsáveis são gerados automaticamente ao salvar (veja em Crachás QR).</div>
<div class="form-actions"><button type="button" class="button gray" onclick="closeModal('alunoModal')">Cancelar</button><button class="button">Salvar ficha</button></div>
</form>
</div>
</div>

<!-- MODAL RESPONSAVEL -->
<div class="modal" id="responsavelModal">
<div class="modal-card">
<div class="modal-head"><h3>Novo responsável</h3><button class="close" onclick="closeModal('responsavelModal')">×</button></div>
<form method="post">
<input type="hidden" name="csrf" value="<?=h(csrf())?>">
<input type="hidden" name="acao" value="salvar_responsavel">
<input type="hidden" name="retorno" value="responsaveis">
<div class="form-grid">
<div class="form-group full"><label>Nome completo *</label><input class="field" name="nome" required></div>
<div class="form-group"><label>CPF</label><input class="field" name="cpf"></div>
<div class="form-group"><label>Telefone *</label><input class="field" name="telefone" required></div>
<div class="form-group full"><label>E-mail</label><input class="field" name="email" type="email"></div>
</div>
<div class="form-actions"><button type="button" class="button gray" onclick="closeModal('responsavelModal')">Cancelar</button><button class="button">Salvar responsável</button></div>
</form>
</div>
</div>

<!-- MODAL MENSALIDADE -->
<div class="modal" id="mensalidadeModal">
<div class="modal-card">
<div class="modal-head"><h3>Nova mensalidade</h3><button class="close" onclick="closeModal('mensalidadeModal')">×</button></div>
<form method="post">
<input type="hidden" name="csrf" value="<?=h(csrf())?>">
<input type="hidden" name="acao" value="salvar_mensalidade">
<input type="hidden" name="retorno" value="financeiro">
<div class="form-grid">
<div class="form-group full"><label>Aluno</label><select class="field" name="aluno_id" required><option value="">Selecione</option><?php foreach ($students as $s): ?><option value="<?=h($s['id'])?>"><?=h($s['nome'])?></option><?php endforeach; ?></select></div>
<div class="form-group"><label>Referência</label><input class="field" type="month" name="referencia" value="<?=date('Y-m')?>" required></div>
<div class="form-group"><label>Vencimento</label><input class="field" type="date" name="vencimento" required></div>
<div class="form-group full"><label>Valor (R$)</label><input class="field" type="number" name="valor" min="0.01" step="0.01" required></div>
</div>
<div class="form-actions"><button type="button" class="button gray" onclick="closeModal('mensalidadeModal')">Cancelar</button><button class="button">Lançar mensalidade</button></div>
</form>
</div>
</div>

<!-- MODAL PAGAMENTO -->
<div class="modal" id="paymentModal">
<div class="modal-card">
<div class="modal-head"><h3>Registrar pagamento</h3><button class="close" onclick="closeModal('paymentModal')">×</button></div>
<form method="post">
<input type="hidden" name="csrf" value="<?=h(csrf())?>">
<input type="hidden" name="acao" value="registrar_pagamento">
<input type="hidden" name="retorno" value="financeiro">
<input type="hidden" name="mensalidade_id" id="paymentId">
<div class="form-group"><label>Valor recebido</label><input class="field" type="number" min="0.01" step="0.01" name="valor" id="paymentValue" required></div>
<div class="form-group"><label>Forma de pagamento</label><select class="field" name="forma"><option value="pix">Pix</option><option value="dinheiro">Dinheiro</option><option value="cartao">Cartão</option><option value="transferencia">Transferência</option><option value="outro">Outro</option></select></div>
<div class="form-actions"><button class="button green">Confirmar pagamento</button></div>
</form>
</div>
</div>

<!-- MODAL VISUALIZAR ALUNO -->
<div class="modal" id="studentView">
<div class="modal-card">
<div class="modal-head"><h3>Ficha do aluno</h3><button class="close" onclick="closeModal('studentView')">×</button></div>
<div id="studentDetails"></div>
</div>
</div>

<script>
const csrfToken = <?=json_encode(csrf())?>;

function openModal(id){document.getElementById(id).classList.add('open')}
function closeModal(id){document.getElementById(id).classList.remove('open')}

document.querySelectorAll('.modal').forEach(modal=>{
    modal.addEventListener('click',e=>{
        if(e.target===modal)modal.classList.remove('open');
    });
});

function filterTable(input,tableId){
    const query=input.value.toLowerCase();
    document.querySelectorAll('#'+tableId+' tbody tr').forEach(row=>{
        row.style.display=row.innerText.toLowerCase().includes(query)?'':'none';
    });
}

function payModal(id,remaining){
    document.getElementById('paymentId').value=id;
    document.getElementById('paymentValue').value=remaining.toFixed(2);
    document.getElementById('paymentValue').max=remaining.toFixed(2);
    openModal('paymentModal');
}

function showStudent(student){
    const box=document.getElementById('studentDetails');
    const date=student.nascimento?student.nascimento.split('-').reverse().join('/'):'-';
    box.innerHTML=`
    <div style="background:#f7f2fb;padding:18px;border-radius:13px">
      <div style="font-size:23px;font-weight:900;color:#55258a">${escapeHtml(student.nome)}</div>
      <div style="font-size:12px;color:#888;margin-top:5px">Matrícula ${escapeHtml(student.matricula||'-')} · ${escapeHtml(student.codigo||'')}</div>
    </div>
    <div style="padding:18px 5px;line-height:2;font-size:13px">
      <b>Nascimento:</b> ${escapeHtml(date)}<br>
      <b>CPF:</b> ${escapeHtml(student.cpf||'-')}<br>
      <b>Turma:</b> ${escapeHtml(student.turma||'-')}<br>
      <b>Endereço:</b> ${escapeHtml(student.endereco||'-')}<br>
      <b>Situação:</b> ${escapeHtml(student.status)}
    </div>`;
    openModal('studentView');
}

function escapeHtml(value){
    return String(value).replace(/[&<>"']/g,c=>({
        '&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#039;'
    })[c]);
}

/* FICHA COMPLETA DO ALUNO (cadastro e edição) */

function fillFicha(ficha){
    const f=document.getElementById('fichaForm');
    if(!f)return;
    const set=(name,value)=>{
        const el=f.elements[name];
        if(!el)return;
        if(el.type==='checkbox')el.checked=!!value;
        else el.value=(value===undefined||value===null)?'':value;
    };
    const a=ficha?ficha.aluno:{};
    set('id',a.id);
    set('nome',a.nome);
    set('nascimento',a.nascimento);
    set('cpf',a.cpf);
    set('turma',a.turma);
    set('status',a.status||'ativo');
    set('endereco',a.endereco);
    document.getElementById('fichaMatricula').value=a.matricula||'Gerada automaticamente';

    for(let i=0;i<2;i++){
        const r=(ficha&&ficha.responsaveis[i])||null;
        const p='resp['+i+']';
        set(p+'[id]',r?r.id:'');
        set(p+'[nome]',r?r.nome:'');
        set(p+'[cpf]',r?r.cpf:'');
        set(p+'[telefone]',r?r.telefone:'');
        set(p+'[email]',r?r.email:'');
        set(p+'[parentesco]',r?r.parentesco:'');
        set(p+'[autorizado]',r?r.autorizado:(!ficha&&i===0));
        set(p+'[financeiro]',r?r.financeiro:(!ficha&&i===0));
    }
}

function novaFicha(){
    fillFicha(null);
    document.getElementById('fichaTitulo').textContent='Novo aluno';
    openModal('alunoModal');
}

function editFicha(id){
    if(typeof fichas==='undefined'||!fichas[id])return;
    fillFicha(fichas[id]);
    document.getElementById('fichaTitulo').textContent='Editar aluno';
    openModal('alunoModal');
}

/* QR CODE */

function drawQR(elementId,value){
    const element=document.getElementById(elementId);
    if(!element || !window.QRCode)return;
    new QRCode(element,{
        text:value,
        width:130,
        height:130,
        colorDark:'#30243d',
        colorLight:'#ffffff',
        correctLevel:QRCode.CorrectLevel.H
    });
}

function printBadge(id,name,token,type){
    const qr=document.createElement('div');
    new QRCode(qr,{text:token,width:180,height:180,correctLevel:QRCode.CorrectLevel.H});
    setTimeout(()=>{
        const data=qr.querySelector('canvas')?.toDataURL('image/png')
            || qr.querySelector('img')?.src;

        if(!data){alert('Não foi possível gerar o QR Code.');return;}

        const win=window.open('','_blank');
        if(!win){alert('Permita janelas pop-up para imprimir o crachá.');return;}

        win.document.write(`
        <!DOCTYPE html><html><head><title>Crachá Solar</title>
        <style>
        body{font-family:Arial,sans-serif;display:grid;place-items:center;min-height:95vh}
        .card{width:330px;border:2px solid #55258a;border-radius:20px;text-align:center;padding:25px}
        .logo{font-size:30px;font-weight:900;color:#55258a}
        .logo span{color:#e66b2e}
        img{display:block;margin:20px auto}
        h2{font-size:19px;margin-bottom:4px}
        small{color:#666}
        </style></head><body>
        <div class="card">
        <div class="logo">solar<span>.</span></div>
        <small>ESCOLA INFANTIL · ${escapeHtml(type)}</small>
        <h2>${escapeHtml(name)}</h2>
        <img src="${data}" width="180" height="180">
        <small>Identificação individual</small>
        </div>
        <script>window.onload=()=>window.print();<\/script>
        </body></html>`);
        win.document.close();
    },300);
}

/* CÓDIGOS DE ALUNOS E RESPONSÁVEIS */

<?php foreach ($students as $s):
$qr = getQr($d,$s['id'],'aluno');
if ($qr): ?>
drawQR(<?=json_encode('qr-'.$s['id'])?>,<?=json_encode($qr['token'])?>);
<?php endif; endforeach; ?>

<?php foreach ($d['responsaveis'] as $r):
$qr = getQr($d,$r['id'],'responsavel');
if ($qr): ?>
drawQR(<?=json_encode('qr-'.$r['id'])?>,<?=json_encode($qr['token'])?>);
<?php endif; endforeach; ?>

/* LEITOR DE CÂMERA */

<?php if ($page === 'acessos'): ?>
let scanner;

async function startScanner(){
    const result=document.getElementById('scanResult');

    if(!window.Html5Qrcode){
        result.innerHTML='<div class="alert error">Biblioteca de leitura indisponível.</div>';
        return;
    }

    scanner=new Html5Qrcode('reader');

    try{
        await scanner.start(
            {facingMode:'environment'},
            {fps:10,qrbox:{width:230,height:230}},
            async decodedText=>{
                await scanner.stop();
                await processToken(decodedText);
            },
            ()=>{}
        );
    }catch(e){
        result.innerHTML='<div class="alert error">Não foi possível acessar a câmera. Verifique a permissão e o HTTPS.</div>';
    }
}

async function processToken(rawToken){
    const result=document.getElementById('scanResult');

    // Os tokens são opacos. A validação e a autorização final são feitas no PHP.
    result.innerHTML='<div class="alert success">QR identificado. Validando...</div>';

    try{
        const response=await fetch('index.php?pagina=acessos&validar_qr=1',{
            method:'POST',
            headers:{'Content-Type':'application/x-www-form-urlencoded'},
            body:new URLSearchParams({csrf:csrfToken,token:rawToken})
        });
        const data=await response.json();

        if(!data.success){
            result.innerHTML='<div class="alert error">'+escapeHtml(data.message)+'</div>';
            setTimeout(startScanner,1800);
            return;
        }

        let options='';

        if(data.tipo==='responsavel'){
            options=`<label style="font-size:12px">Criança autorizada</label>
            <select class="field" id="scanStudent">
            ${data.alunos.map(a=>`<option value="${escapeHtml(a.id)}">${escapeHtml(a.nome)}</option>`).join('')}
            </select>`;
        }

        result.innerHTML=`
        <div class="panel">
        <h3>${escapeHtml(data.nome)}</h3>
        <p class="subtitle">${data.tipo==='aluno'?'Crachá de criança':'Crachá de responsável'}</p>
        ${options}
        <label style="font-size:12px">Movimentação</label>
        <select class="field" id="scanType">
        <option value="entrada">Entrada</option>
        <option value="saida">Saída</option>
        </select>
        <button class="button green" style="width:100%;margin-top:12px" onclick="saveAccess('${escapeHtml(rawToken)}','${escapeHtml(data.tipo)}')">Confirmar movimentação</button>
        </div>`;
    }catch(e){
        result.innerHTML='<div class="alert error">Erro ao validar o QR Code.</div>';
        setTimeout(startScanner,1800);
    }
}

async function saveAccess(rawToken,type){
    const student=document.getElementById('scanStudent');
    const studentId=student?student.value:'';
    const movement=document.getElementById('scanType').value;

    const form=new URLSearchParams({
        csrf:csrfToken,
        token:rawToken,
        tipo:movement,
        aluno_id:studentId
    });

    try{
        const response=await fetch('index.php?pagina=acessos&registrar_qr=1',{
            method:'POST',
            headers:{'Content-Type':'application/x-www-form-urlencoded'},
            body:form
        });
        const data=await response.json();

        document.getElementById('scanResult').innerHTML=
        '<div class="alert '+(data.success?'success':'error')+'">'+escapeHtml(data.message)+'</div>';

        if(data.success)setTimeout(()=>location.reload(),1400);
        else setTimeout(startScanner,1800);
    }catch(e){
        alert('Não foi possível registrar a movimentação.');
    }
}

startScanner();
<?php endif; ?>

</script>

</body>
</html>
