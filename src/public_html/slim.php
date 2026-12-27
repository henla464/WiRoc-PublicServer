<?php
// Login sessions: 8h idle timeout instead of the host default 24 min; cookie stays session-scoped and HttpOnly.
ini_set('session.gc_maxlifetime', 8 * 3600);
session_set_cookie_params(['lifetime' => 0, 'httponly' => true, 'samesite' => 'Lax']);
session_start();

use DI\Container;
use Slim\Routing\RouteContext;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use PHPMailer\PHPMailer\PHPMailer;
use PHPMailer\PHPMailer\SMTP;
use PHPMailer\PHPMailer\Exception;
use Slim\Factory\AppFactory;
require 'PHPMailer/PHPMailer-master/src/Exception.php';
require 'PHPMailer/PHPMailer-master/src/PHPMailer.php';
require 'PHPMailer/PHPMailer-master/src/SMTP.php';


/**
 * Point a PHPMailer instance at an SMTP host, preferring IPv4.
 *
 * Loopia publishes IPv6 (AAAA) records for mailcluster.loopia.se. PHP's
 * stream_socket_client() then chooses the IPv6 address first; on a host with
 * no working IPv6 route that connect hangs/fails and PHPMailer only reports
 * the generic "SMTP connect() failed". Resolve to the IPv4 addresses instead,
 * but keep the hostname as the TLS peer name so certificate verification and
 * SNI still match.
 */
function wirocSetSmtpHost($mail, $host)
{
    $mail->Host = $host;
    $ipv4 = gethostbynamel($host);
    if (is_array($ipv4) && count($ipv4) > 0) {
        $mail->Host = implode(';', $ipv4);
        $mail->SMTPOptions = array_merge($mail->SMTPOptions, [
            'ssl' => ['peer_name' => $host],
        ]);
    }
    return $mail;
}


require '../vendor/autoload.php';
//require __DIR__ . '/../vendor/autoload.php';

if (PHP_SAPI == 'cli-server') {

    $url  = parse_url($_SERVER['REQUEST_URI']);

    $file = __DIR__ . $url['path'];
    // check the file types, only serve standard files
    if (preg_match('/\.(?:png|js|jpg|jpeg|gif|css|html|css|js|htm|xz)$/', $file)) {
        // does the file exist? If so, return it
        if (is_file($file)) {
            return false;
        }

        // file does not exist. return a 404
        header($_SERVER['SERVER_PROTOCOL'].' 404 Not Found');
        printf('"%s" does not exist', $_SERVER['REQUEST_URI']);
        return false;
    }
}




$container = new DI\Container();
AppFactory::setContainer($container);
$app = AppFactory::create();

$container->set('config', function () {
    $config['displayErrorDetails'] = true;
    $config['addContentLengthHeader'] = false;
    $ini_array = parse_ini_file("../config/config.ini", true);
    $config['db']['host']   = $ini_array['database']['database_hostname'];
    $config['db']['user']   = $ini_array['database']['database_username'];
    $config['db']['pass']   = $ini_array['database']['database_password'];
    $config['db']['dbname'] = $ini_array['database']['database_name'];
    $config['upload']['log_archive_upload_directory'] = $ini_array['upload']['log_archive_upload_directory'];
    $config['upload']['map_upload_directory'] = $ini_array['upload']['map_upload_directory'] ?? '../uploads/Maps/';
    $config['pepper'] = $ini_array['user']['pepper'];
    $config['api_key'] = $ini_array['api']['api_key'];
    $config['smtp']['username'] = $ini_array['smtp']['username'];
    $config['smtp']['password'] = $ini_array['smtp']['password'];
    $config['smtp']['from'] = $ini_array['smtp']['from'];
    $config['smtp']['replyto'] = $ini_array['smtp']['replyto'];

    return $config;
});

$authMap = new AuthorizationMap($app);
$authMiddleware = new AuthorizationMiddleware($authMap);


$app->add($authMiddleware);
$app->addRoutingMiddleware();
$app->addErrorMiddleware(true, true, true);



$container->set('logger', function($container) {
    $logger = new \Monolog\Logger('my_logger');
    $file_handler = new \Monolog\Handler\StreamHandler("../logs/app.log");
    $logger->pushHandler($file_handler);
    return $logger;
});

$container->set('db', function ($c) {
    $db = $c->get('config')['db'];
    $pdo = new PDO("mysql:host=" . $db['host'] . ";dbname=" . $db['dbname'] .";charset=utf8mb4",
        $db['user'], $db['pass']);
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
    return $pdo;
});

$container->set('helper', function ($container) {
    return new Helper($container);
});



/**
 * @SWG\Info(title="WiRoc Monitor API", version="1")
 * @SWG\Swagger(
 *   @SWG\SecurityScheme(
 *     securityDefinition="api_key",
 *     type="apiKey",
 *     in="header",
 *     name="X-Authorization"
 *   )
 * )
 */

/**
 * @SWG\Get(
 *     path="/api/v1",
 *     @SWG\Response(response="200", description="V1 of the api")
 * )
 */
$app->get('/api/v1', function($request, $response, $args) use ($app) {
    $swagger = \Swagger\scan(['.', '../data_classes']);
    //header('Content-Type: application/json');
    $response->getBody()->write(json_encode($swagger));
    return $response;
})->setName("ApiV1");


/**
 * @SWG\Get(
 *     path="/swagger/docs",
 *     @SWG\Response(response="200", description="Redirects to the swagger for the latest API version")
 * )
 */
$app->redirect('/swagger/docs', '/api/v1', 301)->setName("getDocs");

/**
 * @SWG\Get(
 *     path="/api/v1/ping",
 * 	   description="Ping to check that server is up and replies",
 *     @SWG\Response(
 *         response="200", 
 *         description="CommandResponse code=0 is success",
 *         @SWG\Schema(
 *             ref="#/definitions/CommandResponse"
 *         )
 *     )
 * )
 */
$app->get('/api/v1/ping', function($request, $response, $args) use ($app) {
    $res = new CommandResponse();
	$res->code = 0;
	$res->message = "Server up";
    $response->getBody()->write(json_encode($res));
    return $response;
})->setName("getPing");


/**
 * @SWG\Get(
 *     path="/api/v1/login",
 * 	   description="Login method",
 *     @SWG\Response(
 *         response="200", 
 *         description="CommandResponse code=0 is success",
 *         @SWG\Schema(
 *             ref="#/definitions/LoginResponse"
 *         )
 *     )
 * )
 */
$app->get('/api/v1/login', function($request, $response, $args) use ($app) {
    $res = new LoginResponse();
    if (!isset($_SESSION['userId'])) {
        $res->code = 1;
        $res->message = "Not logged in";
        $res->isLoggedIn = false;
        $res->isAdmin = false;
    } else {
        $res->code = 0;
	    $res->message = "Login OK";
        $res->isLoggedIn = true;
        $res->isAdmin = $_SESSION['userIsAdmin'];
            $res->userId = $_SESSION['userId'];
    }
	$response->getBody()->write(json_encode($res));
    return $response;
})->setName("getLogin");


/**
 * @SWG\Post(
 *     path="/api/v1/login",
 * 	   description="Login method",
 *     produces={"application/json"},
 *     @SWG\Parameter(
 *         name="user",
 *         in="body",
 *         description="User to login",
 *         required=true,
 *         @SWG\Schema(ref="#/definitions/NewNewUser"),
 *     ),
 *     @SWG\Response(
 *         response="200", 
 *         description="CommandResponse code=0 is success",
 *         @SWG\Schema(
 *             ref="#/definitions/LoginResponse"
 *         )
 *     )
 * )
 */
$app->post('/api/v1/login', function($request, $response, $args) use ($app) {
	$objectArray = json_decode($request->getBody(), true);
	
	$pepper = $this->get('config')['pepper'];
	$pwd_peppered = hash_hmac("sha256", $objectArray['password'], $pepper);
	
	$cls = User::class;
	$sql = "SELECT * FROM {$cls::$tableName} WHERE Email = :Email";
	$user = $this->get('helper')->GetBySql($cls, $sql, ['Email'=>$objectArray['email']]);
	
	if ($user != null && password_verify($pwd_peppered, $user->hashedPassword)) {
		$_SESSION['userId'] = $user->id;
        $_SESSION['userEmail'] = $user->email;
        $_SESSION['userIsAdmin'] = $user->isAdmin == null ? false : ($user->isAdmin == 1);
     	$res = new LoginResponse();
		$res->code = 0;
		$res->message = "Login OK";
        $res->isLoggedIn = true;
        $res->isAdmin = $user->isAdmin == null ? false : $user->isAdmin;
			$res->userId = $_SESSION['userId'];
  		$response->getBody()->write(json_encode($res));
		return $response;
	}
	else {
		$res = new LoginResponse();
		$res->code = 1;
		$res->message = "Login failed";
        $res->isLoggedIn = false;
        $res->isAdmin = false;
 		$response->getBody()->write(json_encode($res));
		return $response;
	}
})->setName("postLogin");


/**
 * @SWG\Get(
 *     path="/api/v1/logout",
 * 	   description="Logout method",
 *     @SWG\Response(
 *         response="200", 
 *         description="CommandResponse code=0 is success",
 *         @SWG\Schema(
 *             ref="#/definitions/CommandResponse"
 *         )
 *     )
 * )
 */
$app->get('/api/v1/logout', function($request, $response, $args) use ($app) {
    $_SESSION['userId'] = null;
    $_SESSION['userEmail'] = null;
    $res = new CommandResponse();
    $res->code = 0;
    $res->message = "Logout OK";
    $response->getBody()->write(json_encode($res));
    return $response;
})->setName("getLogout");


/**
     * @SWG\Post(
     *     path="/api/v1/CreateTables",
     *     description="Create the tables in the database if they don't exist",
     *     operationId="postCreateTables",
     *     produces={"application/json"},
     *     @SWG\Response(
     *         response=200,
     *         description="command response",
     *         @SWG\Schema(
     *             ref="#/definitions/CommandResponse"
     *         ),
     *     ),
     *     @SWG\Response(
     *         response="default",
     *         description="unexpected error",
     *         @SWG\Schema(
     *             ref="#/definitions/ErrorModel"
     *         )
     *     ),
     *     security={
     *       {"api_key": {}}
     *     }
     * )
     */
$app->post('/api/v1/CreateTables', function (Request $request, Response $response) {
	$response->getBody()->write(json_encode($this->get('helper')->CreateTables()));
	return $response;
})->setName("postCreateTables");

/**
     * @SWG\Post(
     *     path="/api/v1/UpdateDatabaseSchema",
     *     description="Update tables, add columns if they don't exist",
     *     operationId="postUpdateDatabaseSchema",
     *     produces={"application/json"},
     *     @SWG\Response(
     *         response=200,
     *         description="command response",
     *         @SWG\Schema(
     *             ref="#/definitions/CommandResponse"
     *         ),
     *     ),
     *     @SWG\Response(
     *         response="default",
     *         description="unexpected error",
     *         @SWG\Schema(
     *             ref="#/definitions/ErrorModel"
     *         )
     *     ),
     *     security={
     *       {"api_key": {}}
     *     }
     * )
     */
$app->post('/api/v1/UpdateDatabaseSchema', function (Request $request, Response $response) {
	$response->getBody()->write(json_encode($this->get('helper')->UpdateDatabaseSchema()));
	return $response;
})->setName("postUpdateDatabaseSchema");



# USERS
/**
     * @SWG\Get(
     *     path="/api/v1/Users?sort={sort}",
     *     description="Returns all users",
     *     operationId="getUsers",
     *     @SWG\Parameter(
     *         description="columns to sort on",
     *         in="path",
     *         name="sort",
     *         required=false,
     *         type="string"
     *     ),
     *     produces={"application/json"},
     *     @SWG\Response(
     *         response=200,
     *         description="device response",
     *         @SWG\Schema(
     *             type="array",
     *             @SWG\Items(ref="#/definitions/User")
     *         ),
     *     ),
     *     @SWG\Response(
     *         response="default",
     *         description="unexpected error",
     *         @SWG\Schema(
     *             ref="#/definitions/ErrorModel"
     *         )
     *     ),
     *     security={
     *       {"api_key": {}}
     *     }
     * )
     */
$app->get('/api/v1/Users', function (Request $request, Response $response) {
	$cls = User::class;
    $response->getBody()->write(json_encode($this->get('helper')->GetAll($cls, $cls::$tableName, $request)));
    return $response;
})->setName("getUsers");

/**
     * @SWG\Post(
     *     path="/api/v1/User",
     *     description="Adds a new user",
     *     operationId="postUser",
     *     @SWG\Parameter(
     *         name="user",
     *         in="body",
     *         description="User to add",
     *         required=true,
     *         @SWG\Schema(ref="#/definitions/NewNewUser"),
     *     ),
     *     produces={"application/json"},
     *     @SWG\Response(
     *         response=200,
     *         description="User response",
     *         @SWG\Schema(
     *             ref="#/definitions/CommandResponse"
     *         ),
     *     ),
     *     @SWG\Response(
     *         response="default",
     *         description="unexpected error",
     *         @SWG\Schema(
     *             ref="#/definitions/ErrorModel"
     *         )
     *     ),
     *     security={
     *       {"api_key": {}}
     *     }
     * )
     */
$app->post('/api/v1/User', function (Request $request, Response $response) {
	$objectArray = json_decode($request->getBody(), true);
	
	$pepper = $this->get('config')['pepper'];
	$pwd_peppered = hash_hmac("sha256", $objectArray['password'], $pepper);
	$pwd_hashed = password_hash($pwd_peppered, PASSWORD_ARGON2ID);
	
	$user = [];
	$user['email'] = $objectArray['email'];
    $user['hashedPassword'] = $pwd_hashed;
	
	$cls = User::class;
	try {
		$id = $this->get('helper')->Insert($cls, $user, $cls::$tableName);
	} catch (PDOException $e) {
		if ($e->getCode() == "23000")
		{
			$res = new CommandResponse();
			$res->code = 1;
			$res->message = $e->getMessage();
			$response->getBody()->write(json_encode($res));
			return $response;
		}
		throw $e;
	}

   
	$res = new CommandResponse();
	$res->code = 0;
	$res->message = "Created user";
	$response->getBody()->write(json_encode($res));
    return $response;
})->setName("postUser");

/**
     * @SWG\Patch(
     *     path="/api/v1/User",
     *     description="Updates a user",
     *     operationId="patchUser",
     *     @SWG\Parameter(
     *         name="user",
     *         in="body",
     *         description="User to add",
     *         required=true,
     *         @SWG\Schema(ref="#/definitions/NewUser"),
     *     ),
     *     produces={"application/json"},
     *     @SWG\Response(
     *         response=200,
     *         description="User response",
     *         @SWG\Schema(
     *             ref="#/definitions/CommandResponse"
     *         ),
     *     ),
     *     @SWG\Response(
     *         response="default",
     *         description="unexpected error",
     *         @SWG\Schema(
     *             ref="#/definitions/ErrorModel"
     *         )
     *     ),
     *     security={
     *       {"api_key": {}}
     *     }
     * )
     */
    $app->patch('/api/v1/User', function (Request $request, Response $response) {
        $objectArray = json_decode($request->getBody(), true);
          
        $user = [];
       // $user['email'] = $objectArray['email'];
        $user['isAdmin'] = $objectArray['isAdmin'];
        
        $cls = User::class;
        try {
            $selecValues = [];
            $selecValues['email'] = $objectArray['email'];
            $selectSql = 'SELECT * FROM Users WHERE email = :email';
            $userObj = $this->get('helper')->GetBySql($cls, $selectSql, $selecValues);
            $this->get('helper')->Update($cls, $user, $cls::$tableName, $userObj->id);
        } catch (PDOException $e) {
            if ($e->getCode() == "23000")
            {
                $res = new CommandResponse();
                $res->code = 1;
                $res->message = $e->getMessage();
                $response->getBody()->write(json_encode($res));
                return $response;
            }
            throw $e;
        }
    
       
        $res = new CommandResponse();
        $res->code = 0;
        $res->message = $userObj; //"User updated";
        $response->getBody()->write(json_encode($res));
        return $response;
    })->setName("patchUser");

/**
 * @SWG\Delete(
 *     path="/api/v1/Users/{userId}",
 *     description="Deletes any user account. Admin only.",
 *     operationId="deleteUser",
 *     @SWG\Parameter(
 *         description="ID of the user to delete",
 *         format="int64",
 *         in="path",
 *         name="userId",
 *         required=true,
 *         type="integer"
 *     ),
 *     produces={"application/json"},
 *     @SWG\Response(
 *         response=200,
 *         description="command response",
 *         @SWG\Schema(
 *             ref="#/definitions/CommandResponse"
 *         ),
 *     ),
 *     @SWG\Response(
 *         response="default",
 *         description="unexpected error",
 *         @SWG\Schema(
 *             ref="#/definitions/ErrorModel"
 *         )
 *     ),
 *     security={
 *       {"api_key": {}}
 *     }
 * )
 */
$app->delete('/api/v1/Users/{userId}', function (Request $request, Response $response) {
    $cls = User::class;
    $userId = $request->getAttribute('userId');

    if (!ctype_digit((string)$userId)) {
        $res = new CommandResponse();
        $res->code = 3;
        $res->message = "Invalid user id";
        $response->getBody()->write(json_encode($res));
        return $response;
    }

    $user = $this->get('helper')->Get($cls, $cls::$tableName, $userId);
    if (!$user) {
        $res = new CommandResponse();
        $res->code = 2;
        $res->message = "User not found";
        $response->getBody()->write(json_encode($res));
        return $response;
    }

    // An admin must not delete their own account here. This keeps the email
    // confirmed self service flow in charge of your own account, and guarantees
    // that at least the acting admin (and thus one admin) always remains.
    if ((int)$user->id === (int)$_SESSION['userId']) {
        $res = new CommandResponse();
        $res->code = 4;
        $res->message = "You cannot delete your own account here, use the Delete account page";
        $response->getBody()->write(json_encode($res));
        return $response;
    }

    // Remove the user's own access grants so no orphaned access remains.
    $this->get('helper')->DeleteBySql("DELETE FROM DeviceAccesses WHERE UserId = :id", ['id' => $user->id]);
    $this->get('helper')->DeleteBySql("DELETE FROM CompetitionAccesses WHERE UserId = :id", ['id' => $user->id]);
    $this->get('helper')->DeleteBySql("DELETE FROM McpTokens WHERE UserId = :id", ['id' => $user->id]);

    // Delete the account.
    $this->get('helper')->Delete($user->id, $cls::$tableName);

    $res = new CommandResponse();
    $res->code = 0;
    $res->message = "User deleted";
    $response->getBody()->write(json_encode($res));
    return $response;
})->setName("deleteUser");


# DEVICES
/**
     * @SWG\Get(
     *     path="/api/v1/Devices?sort={sort}&limit={limit}",
     *     description="Returns all devices",
     *     operationId="getDevices",
     *     @SWG\Parameter(
     *         description="columns to sort on",
     *         in="path",
     *         name="sort",
     *         required=false,
     *         type="string"
     *     ),
     *     @SWG\Parameter(
     *         description="limit number of results returned",
     *         in="path",
     *         name="limit",
     *         required=false,
     *         type="string"
     *     ),
     *     produces={"application/json"},
     *     @SWG\Response(
     *         response=200,
     *         description="device response",
     *         @SWG\Schema(
     *             type="array",
     *             @SWG\Items(ref="#/definitions/Device")
     *         ),
     *     ),
     *     @SWG\Response(
     *         response="default",
     *         description="unexpected error",
     *         @SWG\Schema(
     *             ref="#/definitions/ErrorModel"
     *         )
     *     ),
     *     security={
     *       {"api_key": {}}
     *     }
     * )
     */
$app->get('/api/v1/Devices', function ($request, $response) use ($app) {
	$cls = Device::class;
    $response->getBody()->write(json_encode($this->get('helper')->GetAll($cls, $cls::$tableName, $request)));
    return $response;

})->setName("getDevices");


/**
     * @SWG\Get(
     *     path="/api/v1/DevicesView?sort={sort}&limit={limit}&limitToHeadBTAddress={limitToHeadBTAddress}&limitToCompetitionId={limitToCompetitionId}",
     *     description="Returns all devices",
     *     operationId="getDevicesView",
     *     @SWG\Parameter(
     *         description="columns to sort on",
     *         in="path",
     *         name="sort",
     *         required=false,
     *         type="string"
     *     ),
     *     @SWG\Parameter(
     *         description="limit number of results returned",
     *         in="path",
     *         name="limit",
     *         required=false,
     *         type="string"
     *     ),
     *     @SWG\Parameter(
     *         description="limit to headBTAddress",
     *         in="path",
     *         name="limitToHeadBTAddress",
     *         required=false,
     *         type="string"
     *     ),
     *      @SWG\Parameter(
     *         description="limit to CompetitionId",
     *         in="path",
     *         name="limitToCompetitionId",
     *         required=false,
     *         type="string"
     *     ),
     *     produces={"application/json"},
     *     @SWG\Response(
     *         response=200,
     *         description="device response",
     *         @SWG\Schema(
     *             type="array",
     *             @SWG\Items(ref="#/definitions/DeviceView")
     *         ),
     *     ),
     *     @SWG\Response(
     *         response="default",
     *         description="unexpected error",
     *         @SWG\Schema(
     *             ref="#/definitions/ErrorModel"
     *         )
     *     ),
     *     security={
     *       {"api_key": {}}
     *     }
     * )
     */
$app->get('/api/v1/DevicesView', function ($request, $response) use ($app) {
	$cls = DeviceView::class;
    $sort = $this->get('helper')->getSort($cls, $request);
    $limit = $this->get('helper')->getLimit($request);
    $queryParams = $request->getQueryParams();
    $headBTAddress = $queryParams['limitToHeadBTAddress'] ?? '';
    $headBTAddress = $headBTAddress == 'undefined' ? '': $headBTAddress;
    $competitionId = $queryParams['limitToCompetitionId'] ?? '';
    $competitionId = $competitionId == 'undefined' ? '': $competitionId;

    $rows = $this->get('helper')->GetDevicesViewRows($headBTAddress, $competitionId, $sort, $limit);
    $response->getBody()->write(json_encode($rows));
    return $response;

})->setName("getDevicesView");

/**
     * @SWG\get(
     *     path="/api/v1/Devices/{BTAddress}",
     *     description="Gets device by BT Address",
     *     operationId="getDevice",
     *     @SWG\Parameter(
     *         description="BT Address of the Device",
     *         in="path",
     *         name="BTAddress",
     *         required=true,
     *         type="string"
     *     ), 
     *     produces={"application/json"},
     *     @SWG\Response(
     *         response=200,
     *         description="device response",
     *         @SWG\Schema(
     *             ref="#/definitions/Device"
     *         ),
     *     ),
     *     @SWG\Response(
     *         response="default",
     *         description="unexpected error",
     *         @SWG\Schema(
     *             ref="#/definitions/ErrorModel"
     *         )
     *     ),
     *     security={
     *       {"api_key": {}}
     *     }
     * )
     */
$app->get('/api/v1/Devices/{BTAddress}', function ($request, $response) {
    $BTAddress = $request->getAttribute('BTAddress');
    $cls = Device::class;
    $sql = "SELECT * FROM {$cls::$tableName} WHERE BTAddress = :BTAddress";
    $device = $this->get('helper')->GetBySql($cls, $sql, ['BTAddress'=>$BTAddress]);
    $response->getBody()->write(json_encode($device));
	return $response;
})->setName('getDevice');


/**
     * @SWG\Get(
     *     path="/api/v1/Devices/{BTAddress}/UpdateDeviceName/{deviceName}",
     *     description="Update deviceName, returns the device",
     *     operationId="getDeviceUpdateDeviceName",
     *     @SWG\Parameter(
     *         description="BT Address of device to update",
     *         in="path",
     *         name="BTAddress",
     *         required=true,
     *         type="string"
     *     ),
     *     @SWG\Parameter(
     *         description="Name",
     *         in="path",
     *         name="deviceName",
     *         required=true,
     *         type="string"
     *     ), 
     *     produces={"application/json"},
     *     @SWG\Response(
     *         response=200,
     *         description="device response",
     *         @SWG\Schema(
     *             ref="#/definitions/Device"
     *         ),
     *     ),
     *     @SWG\Response(
     *         response="default",
     *         description="unexpected error",
     *         @SWG\Schema(
     *             ref="#/definitions/ErrorModel"
     *         )
     *     ),
     *     security={
     *       {"api_key": {}}
     *     }
     * )
     */
$app->get('/api/v1/Devices/{BTAddress}/UpdateDeviceName/{deviceName}', function (Request $request, Response $response) {
    $BTAddress = $request->getAttribute('BTAddress');
    $name = $request->getAttribute('deviceName');
	$cls = Device::class;
	$objectArray = [];
	$objectArray['name'] = $name;
	$objectArray['BTAddress'] = $BTAddress;
	$sql = "UPDATE {$cls::$tableName} SET `name` = :name, `nameUpdateTime` = NOW(), `updateTime` = NOW() WHERE BTAddress = :BTAddress";
    $this->get('helper')->RunSql($sql, $objectArray);
    
    $routeContext = RouteContext::fromRequest($request);
    $routeParser = $routeContext->getRouteParser();
    $btAddressUrl = str_replace(':','%3A', $objectArray['BTAddress']);
    $url = $routeParser->relativeUrlFor('getDevice', ['BTAddress' => $btAddressUrl]);
	return $response->withStatus(302)->withHeader('Location', $url);
})->setName('getDeviceUpdateDeviceName');



/**
 * @SWG\Get(
 *     path="/api/v1/Devices/{BTAddress}/SetBatteryIsLow",
 *     description="Set batteryIsLow, returns the device",
 *     operationId="getDeviceSetBatteryIsLow",
 *     @SWG\Parameter(
 *         description="BT Address of device to update",
 *         in="path",
 *         name="BTAddress",
 *         required=true,
 *         type="string"
 *     ), 
 *     produces={"application/json"},
 *     @SWG\Response(
 *         response=200,
 *         description="device response",
 *         @SWG\Schema(
 *             ref="#/definitions/Device"
 *         ),
 *     ),
 *     @SWG\Response(
 *         response="default",
 *         description="unexpected error",
 *         @SWG\Schema(
 *             ref="#/definitions/ErrorModel"
 *         )
 *     ),
 *     security={
 *       {"api_key": {}}
 *     }
 * )
 */
$app->get('/api/v1/Devices/{BTAddress}/SetBatteryIsLow', function (Request $request, Response $response) {
    $BTAddress = $request->getAttribute('BTAddress');
    $cls = Device::class;
    $objectArray = [];
    $objectArray['batteryIsLow'] = 1;
    $objectArray['BTAddress'] = $BTAddress;
    $sql = "UPDATE {$cls::$tableName} SET `batteryIsLow` = :batteryIsLow, `batteryIsLowTime` = NOW(), `updateTime` = NOW() WHERE BTAddress = :BTAddress";
    $this->get('helper')->RunSql($sql, $objectArray);
    
    $routeContext = RouteContext::fromRequest($request);
    $routeParser = $routeContext->getRouteParser();
    $btAddressUrl = str_replace(':','%3A', $objectArray['BTAddress']);
    $url = $routeParser->relativeUrlFor('getDevice', ['BTAddress' => $btAddressUrl]);
	return $response->withStatus(302)->withHeader('Location', $url);
    
})->setName('getDeviceSetBatteryIsLow');


/**
 * @SWG\Get(
 *     path="/api/v1/Devices/{BTAddress}/SetBatteryIsNormal",
 *     description="Set batteryIsLow to false, returns the device",
 *     operationId="getDeviceSetBatteryIsNormal",
 *     @SWG\Parameter(
 *         description="BT Address of device to update",
 *         in="path",
 *         name="BTAddress",
 *         required=true,
 *         type="string"
 *     ), 
 *     produces={"application/json"},
 *     @SWG\Response(
 *         response=200,
 *         description="device response",
 *         @SWG\Schema(
 *             ref="#/definitions/Device"
 *         ),
 *     ),
 *     @SWG\Response(
 *         response="default",
 *         description="unexpected error",
 *         @SWG\Schema(
 *             ref="#/definitions/ErrorModel"
 *         )
 *     ),
 *     security={
 *       {"api_key": {}}
 *     }
 * )
 */
$app->get('/api/v1/Devices/{BTAddress}/SetBatteryIsNormal', function (Request $request, Response $response) {
    $BTAddress = $request->getAttribute('BTAddress');
    $cls = Device::class;
    $objectArray = [];
    $objectArray['batteryIsLow'] = 0;
    $objectArray['BTAddress'] = $BTAddress;
    $sql = "UPDATE {$cls::$tableName} SET `batteryIsLow` = :batteryIsLow, `batteryIsLowTime` = NOW(), `updateTime` = NOW() WHERE BTAddress = :BTAddress";
    $this->get('helper')->RunSql($sql, $objectArray);
    
    $routeContext = RouteContext::fromRequest($request);
    $routeParser = $routeContext->getRouteParser();
    $btAddressUrl = str_replace(':','%3A', $objectArray['BTAddress']);
    $url = $routeParser->relativeUrlFor('getDevice', ['BTAddress' => $btAddressUrl]);
	return $response->withStatus(302)->withHeader('Location', $url);
})->setName('getDeviceSetBatteryIsNormal');


/**
 * @SWG\Get(
 *     path="/api/v1/Devices/{BTAddress}/SetBatteryIsLowReceived",
 *     description="Set batteryIsLowReceived, returns the device",
 *     operationId="getDeviceSetBatteryIsLowReceived",
 *     @SWG\Parameter(
 *         description="BT Address of device to update",
 *         in="path",
 *         name="BTAddress",
 *         required=true,
 *         type="string"
 *     ), 
 *     produces={"application/json"},
 *     @SWG\Response(
 *         response=200,
 *         description="device response",
 *         @SWG\Schema(
 *             ref="#/definitions/Device"
 *         ),
 *     ),
 *     @SWG\Response(
 *         response="default",
 *         description="unexpected error",
 *         @SWG\Schema(
 *             ref="#/definitions/ErrorModel"
 *         )
 *     ),
 *     security={
 *       {"api_key": {}}
 *     }
 * )
 */
$app->get('/api/v1/Devices/{BTAddress}/SetBatteryIsLowReceived', function (Request $request, Response $response) {
    $BTAddress = $request->getAttribute('BTAddress');
    $cls = Device::class;
    $objectArray = [];
    $objectArray['batteryIsLowReceived'] = 1;
    $objectArray['BTAddress'] = $BTAddress;
    $sql = "UPDATE {$cls::$tableName} SET `batteryIsLowReceived` = :batteryIsLowReceived, `batteryIsLowReceivedTime` = NOW(), `updateTime` = NOW() WHERE BTAddress = :BTAddress";
    $this->get('helper')->RunSql($sql, $objectArray);
    
    $routeContext = RouteContext::fromRequest($request);
    $routeParser = $routeContext->getRouteParser();
    $btAddressUrl = str_replace(':','%3A', $objectArray['BTAddress']);
    $url = $routeParser->relativeUrlFor('getDevice', ['BTAddress' => $btAddressUrl]);
    return $response->withStatus(302)->withHeader('Location', $url);
})->setName('getDeviceSetBatteryIsLowReceived');


/**
 * @SWG\Get(
 *     path="/api/v1/Devices/{BTAddress}/SetBatteryIsNormalReceived",
 *     description="Set batteryIsNormalReceived, returns the device",
 *     operationId="getDeviceSetBatteryIsNormalReceived",
 *     @SWG\Parameter(
 *         description="BT Address of device to update",
 *         in="path",
 *         name="BTAddress",
 *         required=true,
 *         type="string"
 *     ), 
 *     produces={"application/json"},
 *     @SWG\Response(
 *         response=200,
 *         description="device response",
 *         @SWG\Schema(
 *             ref="#/definitions/Device"
 *         ),
 *     ),
 *     @SWG\Response(
 *         response="default",
 *         description="unexpected error",
 *         @SWG\Schema(
 *             ref="#/definitions/ErrorModel"
 *         )
 *     ),
 *     security={
 *       {"api_key": {}}
 *     }
 * )
 */
$app->get('/api/v1/Devices/{BTAddress}/SetBatteryIsNormalReceived', function (Request $request, Response $response) {
    $BTAddress = $request->getAttribute('BTAddress');
    $cls = Device::class;
    $objectArray = [];
    $objectArray['batteryIsLowReceived'] = 0;
    $objectArray['BTAddress'] = $BTAddress;
    $sql = "UPDATE {$cls::$tableName} SET `batteryIsLowReceived` = :batteryIsLowReceived, `batteryIsLowReceivedTime` = NOW(), `updateTime` = NOW() WHERE BTAddress = :BTAddress";
    $this->get('helper')->RunSql($sql, $objectArray);
    
    $routeContext = RouteContext::fromRequest($request);
    $routeParser = $routeContext->getRouteParser();
    $btAddressUrl = str_replace(':','%3A', $objectArray['BTAddress']);
    $url = $routeParser->relativeUrlFor('getDevice', ['BTAddress' => $btAddressUrl]);
    return $response->withStatus(302)->withHeader('Location', $url);
})->setName('getDeviceSetBatteryIsNormalReceived');

/**
     * @SWG\Delete(
     *     path="/api/v1/Devices/{BTAddress}",
     *     description="Deletes a device",
     *     operationId="deleteDevice",
     *     @SWG\Parameter(
     *         description="BT address of device to delete",
     *         in="path",
     *         name="BTAddress",
     *         required=true,
     *         type="string"
     *     ),
     *     produces={"application/json"},
     *     @SWG\Response(
     *         response=204,
     *         description="delete",
     *     ),
     *     @SWG\Response(
     *         response="default",
     *         description="unexpected error",
     *         @SWG\Schema(
     *             ref="#/definitions/ErrorModel"
     *         )
     *     ),
     *     security={
     *       {"api_key": {}}
     *     }
     * )
     */
$app->delete('/api/v1/Devices/{BTAddress}', function (Request $request, Response $response) {
    $BTAddress = $request->getAttribute('BTAddress');
    $cls = Device::class;
    $objectArray = [];
    $objectArray['BTAddress'] = $BTAddress;
	$this->get('helper')->DeleteBySql("DELETE FROM {$cls::$tableName} WHERE BTAddress = :BTAddress", $objectArray);
    return $response->withStatus(204);
})->setName('deleteDevice');

/**
     * @SWG\Delete(
     *     path="/api/v1/Devices/DeleteById/{Id}",
     *     description="Deletes a device",
     *     operationId="deleteDeviceById",
     *     @SWG\Parameter(
     *         description="Id of device to delete",
     *         in="path",
     *         name="Id",
     *         required=true,
     *         type="string"
     *     ),
     *     produces={"application/json"},
     *     @SWG\Response(
     *         response=204,
     *         description="delete",
     *     ),
     *     @SWG\Response(
     *         response="default",
     *         description="unexpected error",
     *         @SWG\Schema(
     *             ref="#/definitions/ErrorModel"
     *         )
     *     ),
     *     security={
     *       {"api_key": {}}
     *     }
     * )
     */
$app->delete('/api/v1/Devices/DeleteById/{Id}', function (Request $request, Response $response) {
    $Id = $request->getAttribute('Id');
    $cls = Device::class;
    $objectArray = [];
    $objectArray['Id'] = $Id;
	$this->get('helper')->DeleteBySql("DELETE FROM {$cls::$tableName} WHERE id = :Id", $objectArray);
    return $response->withStatus(204);
})->setName('deleteDeviceById');

/**
     * @SWG\Post(
     *     path="/api/v1/Devices",
     *     description="Adds a new device",
     *     operationId="postDevice",
     *     @SWG\Parameter(
     *         name="device",
     *         in="body",
     *         description="Device to add to the store",
     *         required=true,
     *         @SWG\Schema(ref="#/definitions/NewDevice"),
     *     ),
     *     produces={"application/json"},
     *     @SWG\Response(
     *         response=200,
     *         description="device response",
     *         @SWG\Schema(
     *             ref="#/definitions/Device"
     *         ),
     *     ),
     *     @SWG\Response(
     *         response="default",
     *         description="unexpected error",
     *         @SWG\Schema(
     *             ref="#/definitions/ErrorModel"
     *         )
     *     ),
     *     security={
     *       {"api_key": {}}
     *     }
     * )
     */
$app->post('/api/v1/Devices', function (Request $request, Response $response) {
    $objectArray = json_decode($request->getBody(), true);
    $objectArrayForSelect = [];
    if ($objectArray['BTAddress'] == "NoBTAddress") {
        return $response->withStatus(400);
    }

    if (!preg_match('/^([0-9A-Fa-f]{2}:){5}[0-9A-Fa-f]{2}$/', $objectArray['BTAddress'])) {
        $res = new CommandResponse();
        $res->code = 3;
        $res->message = "Invalid BTAddress format. Expected format: 00:00:00:00:00:00";
        $response->getBody()->write(json_encode($res));
        return $response->withStatus(400);
    }

    $objectArrayForSelect['BTAddress'] = $objectArray['BTAddress'];
	$cls = Device::class;
    $id = $this->get('helper')->InsertOrUpdate($cls, $objectArray, $cls::$tableName, "SELECT * FROM {$cls::$tableName} WHERE BTAddress = :BTAddress", $objectArrayForSelect);
    
    $objectArrayForUpdateReportTime = [];
    $objectArrayForUpdateReportTime['BTAddress'] = $objectArray['BTAddress'];
    // removed setting of reportTime here, as it is set in the SetConnectedToInternetTime endpoint and in the postDeviceStatus endpoint
    $sql = "UPDATE {$cls::$tableName} SET `updateTime` = NOW() WHERE BTAddress = :BTAddress";
    $this->get('helper')->RunSql($sql, $objectArrayForUpdateReportTime);
    
    $routeContext = RouteContext::fromRequest($request);
    $routeParser = $routeContext->getRouteParser();
    $btAddressUrl = str_replace(':','%3A', $objectArray['BTAddress']);
    $url = $routeParser->relativeUrlFor('getDevice', ['BTAddress' => $btAddressUrl]);
	return $response->withStatus(303)->withHeader('Location', $url);
})->setName("postDevices");

/**
     * @SWG\Patch(
     *     path="/api/v1/Device",
     *     description="Updates a device",
     *     operationId="patchDevice",
     *     @SWG\Parameter(
     *         name="device",
     *         in="body",
     *         description="Device to update",
     *         required=true,
     *         @SWG\Schema(ref="#/definitions/DeviceUpdate"),
     *     ),
     *     produces={"application/json"},
     *     @SWG\Response(
     *         response=200,
     *         description="Device response",
     *         @SWG\Schema(
     *             ref="#/definitions/CommandResponse"
     *         ),
     *     ),
     *     @SWG\Response(
     *         response="default",
     *         description="unexpected error",
     *         @SWG\Schema(
     *             ref="#/definitions/ErrorModel"
     *         )
     *     ),
     *     security={
     *       {}
     *     }
     * )
     */
    $app->patch('/api/v1/Device', function (Request $request, Response $response) {
        $objectArray = json_decode($request->getBody(), true);

        $BTAddress = $objectArray['BTAddress'] ?? null;
        if (isset($BTAddress) && !preg_match('/^([0-9A-Fa-f]{2}:){5}[0-9A-Fa-f]{2}$/', $BTAddress)) {
            $res = new CommandResponse();
            $res->code = 3;
            $res->message = "Invalid BTAddress format. Expected format: 00:00:00:00:00:00";
            $response->getBody()->write(json_encode($res));
            return $response->withStatus(400);
        }
        $deviceId = $objectArray['id'] ?? null;
        if (isset($deviceId)) {
            unset($objectArray['id']);
        } elseif (isset($BTAddress)) {
            unset($objectArray['BTAddress']);
            $cls = Device::class;
            $sql = "SELECT * FROM {$cls::$tableName} WHERE BTAddress = :BTAddress";
            $device = $this->get('helper')->GetBySql($cls, $sql, ['BTAddress'=>$BTAddress]);
            if (!$device) {
                return $response->withStatus(404);
            }
            $deviceId = $device->id;
        } else {
            $res = new CommandResponse();
            $res->code = 2;
            $res->message = "No device identifier supplied";
            $response->getBody()->write(json_encode($res));
            return $response;
        }

        // Resolve BTAddress if we only have deviceId, then check DeviceAccess
        if (!isset($BTAddress) && isset($deviceId)) {
            $device = $this->get('helper')->Get(Device::class, Device::$tableName, $deviceId);
            $BTAddress = $device ? $device->BTAddress : null;
        }
        if (isset($BTAddress)) {
            $err = $this->get('helper')->requireDeviceAccess($response, $BTAddress);
            if ($err) return $err;
        }

        $cls = Device::class;
        try {
            $this->get('helper')->Update($cls, $objectArray, $cls::$tableName, $deviceId);
        } catch (PDOException $e) {
            if ($e->getCode() == "23000")
            {
                $res = new CommandResponse();
                $res->code = 1;
                $res->message = $e->getMessage();
                $response->getBody()->write(json_encode($res));
                return $response;
            }
            throw $e;
        }

        $res = new CommandResponse();
        $res->code = 0;
        $res->message = "Device updated";
        $response->getBody()->write(json_encode($res));
        return $response;
    })->setName("patchDevice");

/**
     * @SWG\Post(
     *     path="/api/v1/Devices/{BTAddress}/SetConnectedToInternetTime",
     *     description="Set the connectedToInternetTime property to sysdate",
     *     operationId="postDeviceSetConnectedToInternetTime",
     *     produces={"application/json"},
     *     @SWG\Parameter(
     *         description="BT Address of device to update",
     *         in="path",
     *         name="BTAddress",
     *         required=true,
     *         type="string"
     *     ),
     *     @SWG\Response(
     *         response=200,
     *         description="device response",
     *         @SWG\Schema(
     *             ref="#/definitions/Device"
     *         ),
     *     ),
     *     @SWG\Response(
     *         response="default",
     *         description="unexpected error",
     *         @SWG\Schema(
     *             ref="#/definitions/ErrorModel"
     *         )
     *     ),
     *     security={
     *       {"api_key": {}}
     *     }
     * )
     */
$app->post('/api/v1/Devices/{BTAddress}/SetConnectedToInternetTime', function (Request $request, Response $response) {
    $BTAddress = $request->getAttribute('BTAddress');
    $cls = Device::class;

    $body = json_decode($request->getBody(), true);
    $localIPAddress = is_array($body) ? ($body['localIPAddress'] ?? null) : null;
    $localIPAddress = ($localIPAddress && filter_var($localIPAddress, FILTER_VALIDATE_IP)) ? $localIPAddress : null;
    $publicIPAddress = filter_var($_SERVER['REMOTE_ADDR'] ?? '', FILTER_VALIDATE_IP) ?: null;

	$objectArray = [];
	$objectArray['BTAddress'] = $BTAddress;
	$objectArray['publicIPAddress'] = $publicIPAddress;
	$objectArray['localIPAddress'] = $localIPAddress;
	$sql = "UPDATE {$cls::$tableName} SET `connectedToInternetTime` = NOW(), `reportTime` = NOW(), `updateTime` = NOW(),
	        `publicIPAddress` = COALESCE(:publicIPAddress, `publicIPAddress`),
	        `localIPAddress` = COALESCE(:localIPAddress, `localIPAddress`),
	        `ipAddressTime` = NOW() WHERE BTAddress = :BTAddress";
    try {
        $this->get('helper')->RunSql($sql, $objectArray);
    } catch (PDOException $e) {
        // ponytail: IP columns absent (UpdateDatabaseSchema not run yet) must not break device reporting
        $this->get('helper')->RunSql("UPDATE {$cls::$tableName} SET `connectedToInternetTime` = NOW(), `reportTime` = NOW(), `updateTime` = NOW() WHERE BTAddress = :BTAddress",
            ['BTAddress' => $BTAddress]);
    }

    $routeContext = RouteContext::fromRequest($request);
    $routeParser = $routeContext->getRouteParser();
    $btAddressUrl = str_replace(':','%3A', $BTAddress);
    $url = $routeParser->relativeUrlFor('getDevice', ['BTAddress' => $btAddressUrl]);
	return $response->withStatus(303)->withHeader('Location', $url);

})->setName("postDeviceSetConnectedToInternetTime");

/**
 * @SWG\Post(
 *     path="/api/v1/Devices/{BTAddress}/AvailableCommands",
 *     description="Device-reported catalog of its own local-API commands. Monitor stores this verbatim and relays it to callers (e.g. via MCP) - it never hardcodes which commands exist, see Helper::GetCommandCatalog.",
 *     operationId="postDeviceAvailableCommands",
 *     produces={"application/json"},
 *     @SWG\Parameter(
 *         description="BT Address of device reporting its catalog",
 *         in="path",
 *         name="BTAddress",
 *         required=true,
 *         type="string"
 *     ),
 *     @SWG\Parameter(
 *         name="body",
 *         in="body",
 *         required=true,
 *         @SWG\Schema(
 *             type="object",
 *             required={"commands"},
 *             @SWG\Property(property="commands", type="array",
 *                 @SWG\Items(type="object",
 *                     @SWG\Property(property="name", type="string"),
 *                     @SWG\Property(property="path", type="string"),
 *                     @SWG\Property(property="method", type="string"),
 *                     @SWG\Property(property="paramsSchema", type="object"),
 *                     @SWG\Property(property="idempotent", type="boolean"),
 *                     @SWG\Property(property="description", type="string")
 *                 )
 *             )
 *         ),
 *     ),
 *     @SWG\Response(
 *         response=303,
 *         description="redirect to device"
 *     ),
 *     @SWG\Response(
 *         response=400,
 *         description="commands array missing"
 *     ),
 *     @SWG\Response(
 *         response=403,
 *         description="caller's IP does not match this device's recent reports"
 *     ),
 *     security={
 *       {"api_key": {}}
 *     }
 * )
 */
$app->post('/api/v1/Devices/{BTAddress}/AvailableCommands', function (Request $request, Response $response) {
    $BTAddress = $request->getAttribute('BTAddress');
    $remoteAddr = filter_var($_SERVER['REMOTE_ADDR'] ?? '', FILTER_VALIDATE_IP) ?: null;
    if (!$this->get('helper')->CheckDeviceIpCorroboration($BTAddress, $remoteAddr)) {
        error_log("AvailableCommands: IP mismatch for BTAddress=$BTAddress from=$remoteAddr");
        $response->getBody()->write(json_encode(['error' => 'IP address does not match this device\'s recent reports']));
        return $response->withStatus(403);
    }

    $body = json_decode($request->getBody(), true);
    $commands = is_array($body) ? ($body['commands'] ?? null) : null;
    if (!is_array($commands)) {
        $response->getBody()->write(json_encode(['error' => 'commands array required']));
        return $response->withStatus(400);
    }
    error_log("AvailableCommands: BTAddress=$BTAddress from=$remoteAddr commands=" . count($commands));

    $this->get('helper')->RunSql(
        "UPDATE Devices SET availableCommands = :commands, availableCommandsTime = NOW(), updateTime = NOW() WHERE BTAddress = :BTAddress",
        ['commands' => json_encode(['commands' => $commands]), 'BTAddress' => $BTAddress]
    );

    $routeContext = RouteContext::fromRequest($request);
    $routeParser = $routeContext->getRouteParser();
    $btAddressUrl = str_replace(':','%3A', $BTAddress);
    $url = $routeParser->relativeUrlFor('getDevice', ['BTAddress' => $btAddressUrl]);
    return $response->withStatus(303)->withHeader('Location', $url);

})->setName("postDeviceAvailableCommands");

/**
 * @SWG\Get(
 *     path="/api/v1/Devices/{BTAddress}/PendingCommands",
 *     description="Long-poll (up to ~25s) for commands queued for this device: commands addressed to it directly, plus commands for sibling devices in the same competition that this device should relay (when the sibling is not itself currently polling). See Helper::GetPendingCommandsForPoller.",
 *     operationId="getDevicePendingCommands",
 *     produces={"application/json"},
 *     @SWG\Parameter(
 *         description="BT Address of the polling device",
 *         in="path",
 *         name="BTAddress",
 *         required=true,
 *         type="string"
 *     ),
 *     @SWG\Response(
 *         response=200,
 *         description="pending commands (empty array if none within the poll window)",
 *         @SWG\Schema(
 *             type="object",
 *             @SWG\Property(property="commands", type="array",
 *                 @SWG\Items(type="object",
 *                     @SWG\Property(property="commandId", type="integer"),
 *                     @SWG\Property(property="targetBtAddress", type="string"),
 *                     @SWG\Property(property="targetLocalIPAddress", type="string"),
 *                     @SWG\Property(property="path", type="string"),
 *                     @SWG\Property(property="params", type="object")
 *                 )
 *             )
 *         ),
 *     ),
 *     @SWG\Response(
 *         response=403,
 *         description="caller's IP does not match this device's recent reports"
 *     ),
 *     security={
 *       {"api_key": {}}
 *     }
 * )
 */
$app->get('/api/v1/Devices/{BTAddress}/PendingCommands', function (Request $request, Response $response) {
    $BTAddress = $request->getAttribute('BTAddress');
    $helper = $this->get('helper');

    $remoteAddr = filter_var($_SERVER['REMOTE_ADDR'] ?? '', FILTER_VALIDATE_IP) ?: null;
    if (!$helper->CheckDeviceIpCorroboration($BTAddress, $remoteAddr)) {
        error_log("PendingCommands: IP mismatch for BTAddress=$BTAddress from=$remoteAddr");
        $response->getBody()->write(json_encode(['error' => 'IP address does not match this device\'s recent reports']));
        return $response->withStatus(403);
    }

    $helper->CleanupOldDeviceCommands();

    $deadline = time() + 25;
    do {
        $commands = $helper->GetPendingCommandsForPoller($BTAddress);
        if ($commands || time() >= $deadline) break;
        sleep(1);
    } while (true);

    $response->getBody()->write(json_encode(['commands' => $commands]));
    return $response;

})->setName("getDevicePendingCommands");

/**
 * @SWG\Post(
 *     path="/api/v1/Devices/{BTAddress}/CommandResult",
 *     description="Poller's report on a command it was handed (delivered directly or relayed): the local HTTP status the device's own API returned, or -1 if it couldn't reach/identify the target. See Helper::RecordCommandResult.",
 *     operationId="postDeviceCommandResult",
 *     produces={"application/json"},
 *     @SWG\Parameter(
 *         description="BT Address of the poller reporting the result",
 *         in="path",
 *         name="BTAddress",
 *         required=true,
 *         type="string"
 *     ),
 *     @SWG\Parameter(
 *         name="body",
 *         in="body",
 *         required=true,
 *         @SWG\Schema(
 *             type="object",
 *             required={"commandId", "targetBtAddress", "status"},
 *             @SWG\Property(property="commandId", type="integer"),
 *             @SWG\Property(property="targetBtAddress", type="string"),
 *             @SWG\Property(property="status", type="integer", description="local HTTP status, or -1 for unreachable/mismatch/local error"),
 *             @SWG\Property(property="result", type="string", description="human-readable detail, especially for status=-1")
 *         ),
 *     ),
 *     @SWG\Response(
 *         response=204,
 *         description="result recorded"
 *     ),
 *     @SWG\Response(
 *         response=400,
 *         description="missing fields, or command not in-flight for this poller/target"
 *     ),
 *     @SWG\Response(
 *         response=403,
 *         description="caller's IP does not match this device's recent reports"
 *     ),
 *     security={
 *       {"api_key": {}}
 *     }
 * )
 */
$app->post('/api/v1/Devices/{BTAddress}/CommandResult', function (Request $request, Response $response) {
    $BTAddress = $request->getAttribute('BTAddress');
    $remoteAddr = filter_var($_SERVER['REMOTE_ADDR'] ?? '', FILTER_VALIDATE_IP) ?: null;
    if (!$this->get('helper')->CheckDeviceIpCorroboration($BTAddress, $remoteAddr)) {
        error_log("CommandResult: IP mismatch for BTAddress=$BTAddress from=$remoteAddr");
        $response->getBody()->write(json_encode(['error' => 'IP address does not match this device\'s recent reports']));
        return $response->withStatus(403);
    }

    $body = json_decode($request->getBody(), true);
    if (!is_array($body) || !isset($body['commandId']) || !isset($body['targetBtAddress']) || !array_key_exists('status', $body)) {
        $response->getBody()->write(json_encode(['error' => 'commandId, targetBtAddress and status required']));
        return $response->withStatus(400);
    }
    error_log("CommandResult: BTAddress=$BTAddress from=$remoteAddr commandId={$body['commandId']} target={$body['targetBtAddress']} status={$body['status']}");

    try {
        $this->get('helper')->RecordCommandResult($body['commandId'], $BTAddress, $body['targetBtAddress'], $body['status'], $body['result'] ?? null);
    } catch (InvalidArgumentException $e) {
        $response->getBody()->write(json_encode(['error' => $e->getMessage()]));
        return $response->withStatus(400);
    }

    return $response->withStatus(204);

})->setName("postDeviceCommandResult");

/**
 * @SWG\Get(
 *     path="/api/v1/DeviceCommands",
 *     description="Debug/visibility listing of the device command queue: status (pending/in_flight/done) and the result once one has arrived, newest first. Optional filters.",
 *     operationId="getDeviceCommands",
 *     produces={"application/json"},
 *     @SWG\Parameter(
 *         description="Only commands where this BTAddress is the target or the poller",
 *         in="query",
 *         name="btAddress",
 *         required=false,
 *         type="string"
 *     ),
 *     @SWG\Parameter(
 *         description="Only commands with this status (pending/in_flight/done)",
 *         in="query",
 *         name="status",
 *         required=false,
 *         type="string"
 *     ),
 *     @SWG\Parameter(
 *         description="Max rows (default 100, max 500)",
 *         in="query",
 *         name="limit",
 *         required=false,
 *         type="integer"
 *     ),
 *     @SWG\Response(
 *         response=200,
 *         description="DeviceCommands rows, newest first"
 *     ),
 *     security={
 *       {"api_key": {}}
 *     }
 * )
 */
$app->get('/api/v1/DeviceCommands', function (Request $request, Response $response) {
    $query = $request->getQueryParams();
    $conditions = [];
    $sqlParams = [];
    if (!empty($query['btAddress'])) {
        $conditions[] = '(targetBTAddress = :btAddress OR pollerBTAddress = :btAddress2)';
        $sqlParams['btAddress'] = $query['btAddress'];
        $sqlParams['btAddress2'] = $query['btAddress'];
    }
    if (!empty($query['status'])) {
        $conditions[] = 'status = :status';
        $sqlParams['status'] = $query['status'];
    }
    $limit = isset($query['limit']) && is_numeric($query['limit']) ? max(1, min(500, (int)$query['limit'])) : 100;

    $sql = 'SELECT * FROM DeviceCommands';
    if ($conditions) $sql .= ' WHERE ' . implode(' AND ', $conditions);
    $sql .= ' ORDER BY id DESC LIMIT ' . $limit;

    $rows = $this->get('helper')->QueryAll($sql, $sqlParams);
    foreach ($rows as &$row) {
        $row['params'] = $row['params'] === null ? null : json_decode($row['params'], true);
    }
    unset($row);

    $response->getBody()->write(json_encode($rows));
    return $response;
})->setName("getDeviceCommands");

// ponytail: temporary diagnostic for the relay-eligibility bug, see Helper::DebugRelayEligibility. Remove once root-caused.
$app->get('/api/v1/Devices/{BTAddress}/DebugRelayEligibility', function (Request $request, Response $response) {
    $BTAddress = $request->getAttribute('BTAddress');
    $response->getBody()->write(json_encode($this->get('helper')->DebugRelayEligibility($BTAddress)));
    return $response;
})->setName("getDeviceDebugRelayEligibility");


/**
 * @SWG\Post(
 *     path="/api/v1/Devices/{BTAddress}/MeshTopology",
 *     description="Stores the latest LoRa mesh topology snapshot reported by a root device. Upsert keyed on BTAddress.",
 *     operationId="postDeviceMeshTopology",
 *     @SWG\Parameter(description="BT Address of the reporting root device", in="path", name="BTAddress", required=true, type="string"),
 *     @SWG\Parameter(name="topology", in="body", required=true,
 *         @SWG\Schema(ref="#/definitions/NewMeshTopology")),
 *     produces={"application/json"},
 *     @SWG\Response(response=200, description="Snapshot stored"),
 *     security={ {"api_key": {}} }
 * )
 */
$app->post('/api/v1/Devices/{BTAddress}/MeshTopology', function (Request $request, Response $response) {
    $BTAddress = $request->getAttribute('BTAddress');
    $helper = $this->get('helper');

    $sendError = function ($status, $message) use ($response) {
        $res = new CommandResponse();
        $res->code = 1;
        $res->message = $message;
        $response->getBody()->write(json_encode($res));
        return $response->withStatus($status);
    };

    $body = (string)$request->getBody();
    if (strlen($body) > 262144) {
        return $sendError(413, "Snapshot too large");
    }
    $objectArray = json_decode($body, true);
    if (!is_array($objectArray)) {
        return $sendError(400, "Invalid JSON body");
    }
    if (isset($objectArray['BTAddress']) && strcasecmp($objectArray['BTAddress'], $BTAddress) !== 0) {
        return $sendError(400, "BTAddress in body does not match path");
    }
    if (!preg_match('/^([0-9A-Fa-f]{2}:){5}[0-9A-Fa-f]{2}$/', $BTAddress)) {
        return $sendError(400, "Invalid BTAddress format. Expected format: 00:00:00:00:00:00");
    }

    $cls = Device::class;
    $device = $helper->GetBySql($cls, "SELECT * FROM {$cls::$tableName} WHERE BTAddress = :BTAddress", ['BTAddress' => $BTAddress]);
    if (!$device) {
        return $response->withStatus(404);
    }

    $nodes = $objectArray['nodes'] ?? null;
    if (!is_array($nodes)) {
        return $sendError(400, "nodes must be an array");
    }
    if (count($nodes) > 1000) {
        return $sendError(413, "Too many nodes");
    }

    // Resolve addresses within the snapshot in a first pass so every node's
    // deviceId is known even when a duplicate addr appears.
    $addrToDeviceId = [];
    foreach ($nodes as $node) {
        if (!is_array($node) || !isset($node['addr'])) {
            return $sendError(400, "Each node needs addr, parent and deviceId");
        }
        $addr = (int)$node['addr'];
        $deviceId = strtoupper(trim((string)($node['deviceId'] ?? '')));
        if ($addr < 1 || !preg_match('/^[0-9A-F]{12}$/', $deviceId)) {
            return $sendError(400, "Invalid node addr or deviceId");
        }
        $addrToDeviceId[$addr] = $deviceId;
    }

    $cleanNodes = [];
    foreach ($nodes as $node) {
        $addr = (int)$node['addr'];
        $clean = [
            'addr' => $addr,
            'parent' => isset($node['parent']) ? max(0, (int)$node['parent']) : 0,
            'deviceId' => $addrToDeviceId[$addr],
        ];
        if (isset($node['hopCount'])) {
            $clean['hopCount'] = max(0, (int)$node['hopCount']);
        }
        if (isset($node['ageMs'])) {
            $clean['ageMs'] = max(0, (int)$node['ageMs']);
        }
        if (!empty($node['neighbours']) && is_array($node['neighbours'])) {
            $neighbours = [];
            foreach (array_slice($node['neighbours'], 0, 64) as $neighbour) {
                if (!is_array($neighbour) || !isset($neighbour['addr'])) continue;
                $entry = ['addr' => (int)$neighbour['addr']];
                if (isset($neighbour['cost'])) $entry['cost'] = (int)$neighbour['cost'];
                if (isset($neighbour['rawCost'])) $entry['rawCost'] = (int)$neighbour['rawCost'];
                $neighbours[] = $entry;
            }
            if ($neighbours) $clean['neighbours'] = $neighbours;
        }
        $cleanNodes[$addr] = $clean;
    }

    $snapshotTime = isset($objectArray['snapshotTime']) ? (int)$objectArray['snapshotTime'] : time();
    $isRoot = filter_var($objectArray['isRoot'] ?? false, FILTER_VALIDATE_BOOLEAN) ? 1 : 0;

    $mtCls = MeshTopology::class;
    $existing = $helper->GetBySql($mtCls, "SELECT * FROM {$mtCls::$tableName} WHERE BTAddress = :BTAddress", ['BTAddress' => $BTAddress]);
    $applied = true;
    if ($existing && $snapshotTime < (int)$existing->snapshotTime) {
        $applied = false;
    } elseif ($existing) {
        $helper->RunSql(
            "UPDATE {$mtCls::$tableName} SET `snapshotTime` = :snapshotTime, `isRoot` = :isRoot, `nodes` = :nodes, `updateTime` = NOW() WHERE BTAddress = :BTAddress",
            ['snapshotTime' => $snapshotTime, 'isRoot' => $isRoot, 'nodes' => json_encode(array_values($cleanNodes)), 'BTAddress' => $BTAddress]
        );
    } else {
        $helper->RunSql(
            "INSERT INTO {$mtCls::$tableName} SET `BTAddress` = :BTAddress, `snapshotTime` = :snapshotTime, `isRoot` = :isRoot, `nodes` = :nodes, `updateTime` = NOW(), `createdTime` = NOW()",
            ['BTAddress' => $BTAddress, 'snapshotTime' => $snapshotTime, 'isRoot' => $isRoot, 'nodes' => json_encode(array_values($cleanNodes))]
        );
    }

    $res = new \stdClass();
    $res->code = 0;
    $res->applied = $applied;
    $response->getBody()->write(json_encode($res));
    return $response;
})->setName("postDeviceMeshTopology");


/**
 * @SWG\Post(
 *     path="/api/v1/Devices/{BTAddress}/MeshState",
 *     description="Stores the latest ATC/MESHSTATE row for one mesh node. Upsert keyed on BTAddress.",
 *     operationId="postDeviceMeshState",
 *     @SWG\Parameter(description="BT Address of the reporting node", in="path", name="BTAddress", required=true, type="string"),
 *     @SWG\Parameter(name="state", in="body", required=true,
 *         @SWG\Schema(ref="#/definitions/NewMeshState")),
 *     produces={"application/json"},
 *     @SWG\Response(response=200, description="State stored"),
 *     security={ {"api_key": {}} }
 * )
 */
$app->post('/api/v1/Devices/{BTAddress}/MeshState', function (Request $request, Response $response) {
    $BTAddress = $request->getAttribute('BTAddress');
    $helper = $this->get('helper');

    $sendError = function ($status, $message) use ($response) {
        $res = new CommandResponse();
        $res->code = 1;
        $res->message = $message;
        $response->getBody()->write(json_encode($res));
        return $response->withStatus($status);
    };

    $body = (string)$request->getBody();
    if (strlen($body) > 65536) {
        return $sendError(413, "State too large");
    }
    $objectArray = json_decode($body, true);
    if (!is_array($objectArray)) {
        return $sendError(400, "Invalid JSON body");
    }
    if (isset($objectArray['BTAddress']) && strcasecmp($objectArray['BTAddress'], $BTAddress) !== 0) {
        return $sendError(400, "BTAddress in body does not match path");
    }
    if (!preg_match('/^([0-9A-Fa-f]{2}:){5}[0-9A-Fa-f]{2}$/', $BTAddress)) {
        return $sendError(400, "Invalid BTAddress format. Expected format: 00:00:00:00:00:00");
    }

    $cls = Device::class;
    $device = $helper->GetBySql($cls, "SELECT * FROM {$cls::$tableName} WHERE BTAddress = :BTAddress", ['BTAddress' => $BTAddress]);
    if (!$device) {
        return $response->withStatus(404);
    }

    $intField = function ($name) use ($objectArray) {
        return isset($objectArray[$name]) ? (int)$objectArray[$name] : null;
    };
    $deviceId = isset($objectArray['deviceId']) ? strtoupper(trim((string)$objectArray['deviceId'])) : null;
    if ($deviceId !== null && !preg_match('/^[0-9A-F]{12}$/', $deviceId)) {
        $deviceId = null;
    }
    $unknownDeviceId = isset($objectArray['unknownDeviceId']) ? strtoupper(trim((string)$objectArray['unknownDeviceId'])) : null;
    if ($unknownDeviceId !== null && !preg_match('/^[0-9A-F]{12}$/', $unknownDeviceId)) {
        $unknownDeviceId = null;
    }
    $values = [
        'BTAddress' => $BTAddress,
        'deviceId' => $deviceId,
        'snapshotTime' => isset($objectArray['snapshotTime']) ? (int)$objectArray['snapshotTime'] : time(),
        'isRoot' => filter_var($objectArray['isRoot'] ?? false, FILTER_VALIDATE_BOOLEAN) ? 1 : 0,
        'addr' => $intField('addr'),
        'state' => $intField('state'),
        'parentAddr' => $intField('parentAddr'),
        'hopCount' => $intField('hopCount'),
        'pathCost' => $intField('pathCost'),
        'neighbourCount' => $intField('neighbourCount'),
        'transmitQueue' => $intField('transmitQueue'),
        'txOk' => $intField('txOk'),
        'txBusy' => $intField('txBusy'),
        'allocatedAddresses' => $intField('allocatedAddresses'),
        'epoch' => $intField('epoch'),
        'allocVersion' => $intField('allocVersion'),
        'overheadPercent' => isset($objectArray['overheadPercent']) ? (float)$objectArray['overheadPercent'] : null,
        'ackTimeoutMs' => $intField('ackTimeoutMs'),
        'standby' => filter_var($objectArray['standby'] ?? false, FILTER_VALIDATE_BOOLEAN) ? 1 : 0,
        'unknownType' => $intField('unknownType'),
        'unknownDeviceId' => $unknownDeviceId,
        'unknownLastHop' => $intField('unknownLastHop'),
        'unknownRssi' => $intField('unknownRssi'),
        'unknownSnr' => $intField('unknownSnr'),
        'unknownAgeMs' => $intField('unknownAgeMs'),
        'txHost' => $intField('txHost'),
        'rxDownlink' => $intField('rxDownlink'),
        'unknownSrc' => $intField('unknownSrc'),
        'unknownPlen' => $intField('unknownPlen'),
        'demodFloorX10' => $intField('demodFloorX10'),
        'parentSnrX10' => $intField('parentSnrX10'),
    ];

    $msCls = MeshState::class;
    $existing = $helper->GetBySql($msCls, "SELECT * FROM {$msCls::$tableName} WHERE BTAddress = :BTAddress", ['BTAddress' => $BTAddress]);
    $applied = true;
    if ($existing && $values['snapshotTime'] < (int)$existing->snapshotTime) {
        $applied = false;
    } elseif ($existing) {
        $helper->RunSql(
            "UPDATE {$msCls::$tableName} SET `deviceId` = :deviceId, `snapshotTime` = :snapshotTime, `isRoot` = :isRoot, `addr` = :addr, `state` = :state,
                `parentAddr` = :parentAddr, `hopCount` = :hopCount, `pathCost` = :pathCost, `neighbourCount` = :neighbourCount,
                `transmitQueue` = :transmitQueue, `txOk` = :txOk, `txBusy` = :txBusy, `allocatedAddresses` = :allocatedAddresses, `epoch` = :epoch,
                `allocVersion` = :allocVersion,
                `overheadPercent` = :overheadPercent, `ackTimeoutMs` = :ackTimeoutMs, `standby` = :standby,
                `unknownType` = :unknownType, `unknownDeviceId` = :unknownDeviceId, `unknownLastHop` = :unknownLastHop,
                `unknownRssi` = :unknownRssi, `unknownSnr` = :unknownSnr, `unknownAgeMs` = :unknownAgeMs,
                `txHost` = :txHost, `rxDownlink` = :rxDownlink, `unknownSrc` = :unknownSrc, `unknownPlen` = :unknownPlen,
                `demodFloorX10` = :demodFloorX10, `parentSnrX10` = :parentSnrX10, `updateTime` = NOW()
                WHERE BTAddress = :BTAddress",
            $values
        );
    } else {
        $helper->RunSql(
            "INSERT INTO {$msCls::$tableName} SET `BTAddress` = :BTAddress, `deviceId` = :deviceId, `snapshotTime` = :snapshotTime, `isRoot` = :isRoot,
                `addr` = :addr, `state` = :state, `parentAddr` = :parentAddr, `hopCount` = :hopCount, `pathCost` = :pathCost,
                `neighbourCount` = :neighbourCount, `transmitQueue` = :transmitQueue, `txOk` = :txOk, `txBusy` = :txBusy, `allocatedAddresses` = :allocatedAddresses,
                `epoch` = :epoch, `allocVersion` = :allocVersion,
                `overheadPercent` = :overheadPercent, `ackTimeoutMs` = :ackTimeoutMs, `standby` = :standby,
                `unknownType` = :unknownType, `unknownDeviceId` = :unknownDeviceId, `unknownLastHop` = :unknownLastHop,
                `unknownRssi` = :unknownRssi, `unknownSnr` = :unknownSnr, `unknownAgeMs` = :unknownAgeMs,
                `txHost` = :txHost, `rxDownlink` = :rxDownlink, `unknownSrc` = :unknownSrc, `unknownPlen` = :unknownPlen,
                `demodFloorX10` = :demodFloorX10, `parentSnrX10` = :parentSnrX10,
                `updateTime` = NOW(), `createdTime` = NOW()",
            $values
        );
    }

    $res = new \stdClass();
    $res->code = 0;
    $res->applied = $applied;
    $response->getBody()->write(json_encode($res));
    return $response;
})->setName("postDeviceMeshState");


/**
 * @SWG\Get(
 *     path="/api/v1/Devices/{BTAddress}/MeshState",
 *     description="Returns the latest stored LoRa mesh state row for one node, including the ghost-source diagnostic fields.",
 *     operationId="getDeviceMeshState",
 *     produces={"application/json"},
 *     @SWG\Parameter(description="BT Address of the reporting node", in="path", name="BTAddress", required=true, type="string"),
 *     @SWG\Response(response=200, description="Mesh state"),
 *     @SWG\Response(response=404, description="No mesh state stored for this device"),
 *     security={ {} }
 * )
 */
$app->get('/api/v1/Devices/{BTAddress}/MeshState', function (Request $request, Response $response) {
    $BTAddress = $request->getAttribute('BTAddress');
    $helper = $this->get('helper');

    if (!preg_match('/^([0-9A-Fa-f]{2}:){5}[0-9A-Fa-f]{2}$/', $BTAddress)) {
        $res = new CommandResponse();
        $res->code = 3;
        $res->message = "Invalid BTAddress format. Expected format: 00:00:00:00:00:00";
        $response->getBody()->write(json_encode($res));
        return $response->withStatus(400);
    }

    $err = $helper->requireDeviceAccess($response, $BTAddress);
    if ($err) return $err;

    $msCls = MeshState::class;
    $state = $helper->GetBySql($msCls, "SELECT * FROM {$msCls::$tableName} WHERE BTAddress = :BTAddress", ['BTAddress' => $BTAddress]);
    if (!$state) {
        return $response->withStatus(404);
    }

    $response->getBody()->write(json_encode($state));
    return $response;
})->setName("getDeviceMeshState");


/**
     * @SWG\Post(
     *     path="/api/v1/Devices/{BTAddress}/SetCompetition",
     *     description="Set the competitionId property",
     *     operationId="postDeviceSetCompetition",
     *     produces={"application/json"},
     *     @SWG\Parameter(
     *         name="device",
     *         in="body",
     *         description="CompetitionId to add to the device",
     *         required=true,
     *         @SWG\Schema(ref="#/definitions/DeviceAddToCompetition"),
     *     ),
     *     @SWG\Parameter(
     *         description="BT Address of device to update",
     *         in="path",
     *         name="BTAddress",
     *         required=true,
     *         type="string"
     *     ),
     *     @SWG\Response(
     *         response=200,
     *         description="device response",
     *         @SWG\Schema(
     *             ref="#/definitions/Device"
     *         ),
     *     ),
     *     @SWG\Response(
     *         response="default",
     *         description="unexpected error",
     *         @SWG\Schema(
     *             ref="#/definitions/ErrorModel"
     *         )
     *     ),
     *     security={
     *       {"api_key": {}}
     *     }
     * )
     */
    $app->post('/api/v1/Devices/{BTAddress}/SetCompetition', function (Request $request, Response $response) {
        $objectArray = json_decode($request->getBody(), true);
        $BTAddress = $request->getAttribute('BTAddress');
        $cls = Device::class;
        
        if (!isset($_SESSION['userId'])) {
            return $response->withStatus(401);
        }

        $err = $this->get('helper')->requireDeviceAccess($response, $BTAddress);
        if ($err) return $err;

        $newCompetitionId = $objectArray['competitionId'];

        // Check if competition is changing; if so, clear controlId
        $currentDevice = $this->get('helper')->GetBySql($cls, "SELECT * FROM {$cls::$tableName} WHERE BTAddress = :BTAddress", ['BTAddress' => $BTAddress]);
        $competitionChanged = $currentDevice && $currentDevice->competitionId != $newCompetitionId;

        $updateObjectArray = [];
        $updateObjectArray['BTAddress'] = $BTAddress;
        $updateObjectArray['competitionId'] = $newCompetitionId;
        $userId = $_SESSION['userId'];
        $updateObjectArray['competitionIdSetByUserId'] = $userId;
        
        if ($competitionChanged) {
            $sql = "UPDATE {$cls::$tableName} SET `competitionId` = :competitionId, `competitionIdSetByUserId` = :competitionIdSetByUserId, `controlId` = NULL, `updateTime` = NOW() WHERE BTAddress = :BTAddress";
        } else {
            $sql = "UPDATE {$cls::$tableName} SET `competitionId` = :competitionId, `competitionIdSetByUserId` = :competitionIdSetByUserId, `updateTime` = NOW() WHERE BTAddress = :BTAddress";
        }
        $this->get('helper')->RunSql($sql, $updateObjectArray);
          
        $routeContext = RouteContext::fromRequest($request);
        $routeParser = $routeContext->getRouteParser();
        $btAddressUrl = str_replace(':','%3A', $BTAddress);
        $url = $routeParser->relativeUrlFor('getDevice', ['BTAddress' => $btAddressUrl]);
        return $response->withStatus(303)->withHeader('Location', $url);
    })->setName("postDeviceSetCompetition");



# DEVICESTATUS 
/**
     * @SWG\Get(
     *     path="/api/v1/Devices/{BTAddress}/DeviceStatuses?sort={sort}&limit={limit}&limitToCreatedTimeWithinSeconds={limitToCreatedTimeWithinSeconds}",
     *     description="Returns all statuses of a device",
     *     operationId="getDeviceStatuses",
     *     @SWG\Parameter(
     *         description="BTAddress of device to get statuses for",
     *         in="path",
     *         name="BTAddress",
     *         required=true,
     *         type="string"
     *     ), 
     *     @SWG\Parameter(
     *         description="columns to sort on",
     *         in="path",
     *         name="sort",
     *         required=false,
     *         type="string"
     *     ),
     *     @SWG\Parameter(
     *         description="limit number of results returned",
     *         in="path",
     *         name="limit",
     *         required=false,
     *         type="string"
     *     ),
     *     @SWG\Parameter(
     *         description="limit results to those created within the last x seconds",
     *         in="path",
     *         name="limitToCreatedTimeWithinSeconds",
     *         required=false,
     *         type="string"
     *     ),
     *     produces={"application/json"},
     *     @SWG\Response(
     *         response=200,
     *         description="device response",
     *         @SWG\Schema(
     *             type="array",
     *             @SWG\Items(ref="#/definitions/DeviceStatus")
     *         ),
     *     ),
     *     @SWG\Response(
     *         response="default",
     *         description="unexpected error",
     *         @SWG\Schema(
     *             ref="#/definitions/ErrorModel"
     *         )
     *     ),
     *     security={
     *       {"api_key": {}}
     *     }
     * )
     */
$app->get('/api/v1/Devices/{BTAddress}/DeviceStatuses', function ($request, $response) {
    $BTAddress = $request->getAttribute('BTAddress');
    $cls = DeviceStatus::class;
    $sort = $this->get('helper')->getSort($cls, $request);
    $limit = $this->get('helper')->getLimit($request);
    $createdTimeLimit = $this->get('helper')->getCreatedTimeLimit($request);
    if ($createdTimeLimit != "") {
        $createdTimeLimit = " and " . $createdTimeLimit . " ";
    }
    $sql = "SELECT DeviceStatuses.* FROM DeviceStatuses WHERE DeviceStatuses.BTAddress = :BTAddress " . $createdTimeLimit . $sort . " " . $limit;
    $deviceStatuses = $this->get('helper')->GetAllBySql($cls, $sql, ['BTAddress'=>$BTAddress], $request);
    $response->getBody()->write(json_encode($deviceStatuses));
    return $response;
})->setName("getDeviceStatusesByBTAddress");


/**
     * @SWG\Get(
     *     path="/api/v1/DeviceStatuses?sort={sort}&limit={limit}",
     *     description="Returns DeviceStatuses",
     *     operationId="getDeviceStatuses",
     *     @SWG\Parameter(
     *         description="columns to sort on",
     *         in="path",
     *         name="sort",
     *         required=false,
     *         type="string"
     *     ),
     *     @SWG\Parameter(
     *         description="limit number of results returned",
     *         in="path",
     *         name="limit",
     *         required=false,
     *         format="int64",
     *         type="integer"
     *     ),
     *     produces={"application/json"},
     *     @SWG\Response(
     *         response=200,
     *         description="DeviceStatuses response",
     *         @SWG\Schema(
     *             type="array",
     *             @SWG\Items(ref="#/definitions/DeviceStatus")
     *         ),
     *     ),
     *     @SWG\Response(
     *         response="default",
     *         description="unexpected error",
     *         @SWG\Schema(
     *             ref="#/definitions/ErrorModel"
     *         )
     *     ),
     *     security={
     *       {"api_key": {}}
     *     }
     * )
     */
$app->get('/api/v1/DeviceStatuses', function ($request, $response) {
	$cls = DeviceStatus::class;
    $response->getBody()->write(json_encode($this->get('helper')->GetAll($cls, $cls::$tableName, $request)));
    return $response;
})->setName("getDeviceStatuses");



/**
     * @SWG\Get(
     *     path="/api/v1/DeviceStatuses/{deviceStatusId}",
     *     description="Returns a deviceStatus",
     *     operationId="getDeviceStatus",
     *     @SWG\Parameter(
     *         description="ID of the deviceStatus",
     *         format="int64",
     *         in="path",
     *         name="deviceStatusId",
     *         required=true,
     *         type="integer"
     *     ),
     *     produces={"application/json"},
     *     @SWG\Response(
     *         response=200,
     *         description="deviceStatuses response",
     *         @SWG\Schema(
     *             ref="#/definitions/DeviceStatus"
     *         ),
     *     ),
     *     @SWG\Response(
     *         response="default",
     *         description="unexpected error",
     *         @SWG\Schema(
     *             ref="#/definitions/ErrorModel"
     *         )
     *     ),
     *     security={
     *       {"api_key": {}}
     *     }
     * )
     */
$app->get('/api/v1/DeviceStatuses/{deviceStatusId}', function (Request $request, Response $response) {
    $id = $request->getAttribute('deviceStatusId');
    $cls = DeviceStatus::class;
    $deviceStatus2 = $this->get('helper')->Get($cls, $cls::$tableName, $id);
    if ($deviceStatus2 == false) 
    {
        
        return $response->withStatus(404);
    }
    $response->getBody()->write(json_encode($deviceStatus2));
    return $response;
})->setName("getDeviceStatus");



/**
     * @SWG\Post(
     *     path="/api/v1/DeviceStatuses",
     *     description="Adds a new deviceStatus",
     *     operationId="postDeviceStatus",
     *     @SWG\Parameter(
     *         name="deviceStatus",
     *         in="body",
     *         description="Device to add to the store",
     *         required=true,
     *         @SWG\Schema(ref="#/definitions/NewDeviceStatus"),
     *     ),
     *     produces={"application/json"},
     *     @SWG\Response(
     *         response=200,
     *         description="DeviceStatus response",
     *         @SWG\Schema(
     *             ref="#/definitions/DeviceStatus"
     *         ),
     *     ),
     *     @SWG\Response(
     *         response="default",
     *         description="unexpected error",
     *         @SWG\Schema(
     *             ref="#/definitions/ErrorModel"
     *         )
     *     ),
     *     security={
     *       {"api_key": {}}
     *     }
     * )
     */
$app->post('/api/v1/DeviceStatuses', function (Request $request, Response $response) {
	$objectArray = json_decode($request->getBody(), true);
	$cls = DeviceStatus::class;
    $id = $this->get('helper')->Insert($cls, $objectArray, $cls::$tableName);
    
    $objectArray2 = [];
	$objectArray2['BTAddress'] = $objectArray['BTAddress'];
	$clsDevice = Device::class;
	$sql = "UPDATE {$clsDevice::$tableName} SET `reportTime` = NOW(), `updateTime` = NOW() WHERE BTAddress = :BTAddress";
    $this->get('helper')->RunSql($sql, $objectArray2);
    
   
    $routeContext = RouteContext::fromRequest($request);
    $routeParser = $routeContext->getRouteParser();
    $url = $routeParser->relativeUrlFor('getDeviceStatus', ['deviceStatusId' => $id]);
	return $response->withStatus(303)->withHeader('Location', $url);
})->setName("postDeviceStatus");

/**
     * @SWG\Delete(
     *     path="/api/v1/Devices/{BTAddress}/DeviceStatuses/DeleteByBTAddress",
     *     description="Deletes DeviceStatuses for a device",
     *     operationId="deleteDeviceStatusesByBTAddress",
     *     produces={"application/json"},
     *     @SWG\Parameter(
     *         description="bt address",
     *         in="path",
     *         name="BTAddress",
     *         required=true,
     *         type="string"
     *     ),
     *     @SWG\Response(
     *         response=204,
     *         description="deleted",
     *     ),
     *     security={
     *       {"api_key": {}}
     *     }
     * )
     */
$app->delete('/api/v1/Devices/{BTAddress}/DeviceStatuses/DeleteByBTAddress', function (Request $request, Response $response) {
	$BTAddress = $request->getAttribute('BTAddress');

    if ($BTAddress == 'all') {
        // Admin-only: delete all statuses
        if (empty($_SESSION['userIsAdmin'])) {
            return $response->withStatus(403);
        }
        $this->get('helper')->DeleteBySql('DELETE FROM DeviceStatuses', []);
    } else {
        $err = $this->get('helper')->requireDeviceAccess($response, $BTAddress);
        if ($err) return $err;
        $this->get('helper')->DeleteBySql('DELETE FROM DeviceStatuses WHERE BTAddress = :BTAddress', ['BTAddress' => $BTAddress]);
    }
    return $response->withStatus(204);
})->setName("deleteDeviceStatusesByBTAddress");


# MESSAGESTATS
/**
     * @SWG\Get(
     *     path="/api/v1/Devices/{BTAddress}/MessageStats?sort={sort}&limit={limit}&outputType={outputType}",
     *     description="Returns MessageStats",
     *     operationId="getMessageStatsOfADevice",
     *     @SWG\Parameter(
     *         description="BTAddress of device to get stats for",
     *         in="path",
     *         name="BTAddress",
     *         required=true,
     *         type="string"
     *     ), 
     *     @SWG\Parameter(
     *         description="columns to sort on",
     *         in="path",
     *         name="sort",
     *         required=false,
     *         type="string"
     *     ),
     *     @SWG\Parameter(
     *         description="limit number of results returned",
     *         in="path",
     *         name="limit",
     *         required=false,
     *         type="string"
     *     ),
     *     @SWG\Parameter(
     *         description="outputType, aggregated | normal",
     *         in="path",
     *         name="outputType",
     *         required=false,
     *         type="string"
     *     ),
     *     produces={"application/json"},
     *     @SWG\Response(
     *         response=200,
     *         description="MessageStats response",
     *         @SWG\Schema(
     *             type="array",
     *             @SWG\Items(ref="#/definitions/MessageStat")
     *         ),
     *     ),
     *     @SWG\Response(
     *         response="default",
     *         description="unexpected error",
     *         @SWG\Schema(
     *             ref="#/definitions/ErrorModel"
     *         )
     *     ),
     *     security={
     *       {"api_key": {}}
     *     }
     * )
     */
$app->get('/api/v1/Devices/{BTAddress}/MessageStats', function (Request $request, Response $response) {
	$cls = MessageStat::class;
    $BTAddress = $request->getAttribute('BTAddress');
    $sort = $this->get('helper')->getSort($cls, $request);
    $limit = $this->get('helper')->getLimit($request);
    $queryParams = $request->getQueryParams();
    $outputType = $queryParams['outputType'];
    $sql = '';
    if (strtolower($outputType) == 'aggregated') {
		$sql = "SELECT MessageStats.BTAddress, MessageStats.adapterInstance, MessageStats.messageType, 
			(SELECT MessageStats.status FROM MessageStats ims WHERE ims.BTAddress = MessageStats.BTAddress 
			and ims.adapterInstance = MessageStats.adapterInstance and ims.messageType = MessageStats.messageType ORDER BY ims.createdTime desc LIMIT 1) as status, 
			cast(sum(CASE WHEN MessageStats.messageType = 'SIMessageDouble' THEN MessageStats.noOfMessages / 2 ELSE MessageStats.noOfMessages END) as unsigned) as noOfMessages, max(MessageStats.updateTime) as updateTime, max(MessageStats.createdTime) as createdTime
			FROM MessageStats WHERE MessageStats.BTAddress = :BTAddress GROUP BY MessageStats.BTAddress, MessageStats.adapterInstance, 
			MessageStats.messageType, status " . $sort . " " . $limit;
	} else {
		$sql = "SELECT MessageStats.* FROM MessageStats WHERE MessageStats.BTAddress = :BTAddress " . $sort . " " . $limit;
	}
    $deviceStats = $this->get('helper')->GetAllBySql($cls, $sql, ['BTAddress'=>$BTAddress], $request);
    $response->getBody()->write(json_encode($deviceStats));
    return $response;
})->setName("getMessageStatsOfADevice");


/**
     * @SWG\Get(
     *     path="/api/v1/Devices/{BTAddress}/MessageStats/PunchStats",
     *     description="Returns the number of unique punches per station for a device",
     *     operationId="getDevicePunchStats",
     *     @SWG\Parameter(
     *         description="BT address of the device",
     *         in="path",
     *         name="BTAddress",
     *         required=true,
     *         type="string"
     *     ),
     *     @SWG\Parameter(
     *         description="filter by status (Received or Sent)",
     *         in="query",
     *         name="status",
     *         required=false,
     *         type="string"
     *     ),
     *     produces={"application/json"},
     *     @SWG\Response(
     *         response=200,
     *         description="Punch stats response",
     *         @SWG\Schema(
     *             type="array",
     *             @SWG\Items(
     *                 type="object",
     *                 @SWG\Property(property="stationNumber", type="integer"),
     *                 @SWG\Property(property="punchCount", type="integer")
     *             )
     *         ),
     *     ),
     *     @SWG\Response(
     *         response="default",
     *         description="unexpected error",
     *         @SWG\Schema(
     *             ref="#/definitions/ErrorModel"
     *         )
     *     )
     * )
     */
$app->get('/api/v1/Devices/{BTAddress}/MessageStats/PunchStats', function (Request $request, Response $response) {
    $BTAddress = $request->getAttribute('BTAddress');
    $status = $request->getQueryParams()['status'] ?? '';
    $statusFilter = '';
    $params = ['BTAddress' => $BTAddress];
    if ($status !== '') {
        $statusFilter = 'AND MessageStats.status = :status';
        $params['status'] = $status;
    }
    $sql = "SELECT stationNumber, COUNT(DISTINCT siCardNumber, punchTime) as punchCount
            FROM MessageStats
            WHERE BTAddress = :BTAddress AND stationNumber IS NOT NULL AND siCardNumber IS NOT NULL AND punchTime IS NOT NULL
            $statusFilter
            GROUP BY stationNumber
            ORDER BY stationNumber";
    $rows = $this->get('helper')->GetAllBySql(stdClass::class, $sql, $params);
    $response->getBody()->write(json_encode($rows));
    return $response;
})->setName("getDevicePunchStats");



/**
     * @SWG\Get(
     *     path="/api/v1/MessageStats?sort={sort}",
     *     description="Returns MessageStats",
     *     operationId="getMessageStats",
     *     @SWG\Parameter(
     *         description="columns to sort on",
     *         in="path",
     *         name="sort",
     *         required=false,
     *         type="string"
     *     ),
     *     produces={"application/json"},
     *     @SWG\Response(
     *         response=200,
     *         description="MessageStats response",
     *         @SWG\Schema(
     *             type="array",
     *             @SWG\Items(ref="#/definitions/MessageStat")
     *         ),
     *     ),
     *     @SWG\Response(
     *         response="default",
     *         description="unexpected error",
     *         @SWG\Schema(
     *             ref="#/definitions/ErrorModel"
     *         )
     *     ),
     *     security={
     *       {"api_key": {}}
     *     }
     * )
     */
$app->get('/api/v1/MessageStats', function (Request $request, Response $response) {
	$cls = MessageStat::class;
    $response->getBody()->write(json_encode($this->get('helper')->GetAll($cls, $cls::$tableName, $request)));
    return $response;
})->setName("getMessageStats");

/**
     * @SWG\Get(
     *     path="/api/v1/MessageStats/{statId}",
     *     description="Returns an MessageStat",
     *     operationId="getMessageStat",
     *     @SWG\Parameter(
     *         description="ID of the MessageStat",
     *         format="int64",
     *         in="path",
     *         name="statId",
     *         required=true,
     *         type="integer"
     *     ),
     *     produces={"application/json"},
     *     @SWG\Response(
     *         response=200,
     *         description="MessageStat response",
     *         @SWG\Schema(
     *             ref="#/definitions/MessageStat"
     *         ),
     *     ),
     *     @SWG\Response(
     *         response="default",
     *         description="unexpected error",
     *         @SWG\Schema(
     *             ref="#/definitions/ErrorModel"
     *         )
     *     ),
     *     security={
     *       {"api_key": {}}
     *     }
     * )
     */
$app->get('/api/v1/MessageStats/{statId}', function (Request $request, Response $response) {
    $id = $request->getAttribute('statId');
    $cls = MessageStat::class;
    $messageStat = $this->get('helper')->Get($cls, $cls::$tableName, $id);
    if ($messageStat == false) 
    {
        
        return $response->withStatus(404);
    }
    $response->getBody()->write(json_encode($messageStat));
    return $response;
})->setName("getMessageStat");

/**
     * @SWG\Post(
     *     path="/api/v1/MessageStats",
     *     description="Adds a new MessageStat",
     *     operationId="postMessageStat",
     *     @SWG\Parameter(
     *         name="MessageStat",
     *         in="body",
     *         description="MessageStat to add to the store",
     *         required=true,
     *         @SWG\Schema(ref="#/definitions/NewMessageStat"),
     *     ),
     *     produces={"application/json"},
     *     @SWG\Response(
     *         response=200,
     *         description="MessageStat response",
     *         @SWG\Schema(
     *             ref="#/definitions/MessageStat"
     *         ),
     *     ),
     *     @SWG\Response(
     *         response="default",
     *         description="unexpected error",
     *         @SWG\Schema(
     *             ref="#/definitions/ErrorModel"
     *         )
     *     ),
     *     security={
     *       {"api_key": {}}
     *     }
     * )
     */
$app->post('/api/v1/MessageStats', function (Request $request, Response $response) {
	$objectArray = json_decode($request->getBody(), true);
	$cls = MessageStat::class;
    $id = $this->get('helper')->Insert($cls, $objectArray, $cls::$tableName);
    $routeContext = RouteContext::fromRequest($request);
    $routeParser = $routeContext->getRouteParser();
    $url = $routeParser->relativeUrlFor('getMessageStat', ['statId' => $id]);
	return $response->withStatus(303)->withHeader('Location', $url);
})->setName("postMessageStat");


/**
     * @SWG\Delete(
     *     path="/api/v1/Devices/{BTAddress}/MessageStats/DeleteByBTAddress",
     *     description="Deletes MessageStats for a device",
     *     operationId="deleteMessageStatsByBTAddress",
     *     produces={"application/json"},
     *     @SWG\Parameter(
     *         description="bt address",
     *         in="path",
     *         name="BTAddress",
     *         required=true,
     *         type="string"
     *     ),
     *     @SWG\Response(
     *         response=204,
     *         description="deleted",
     *     ),
     *     security={
     *       {"api_key": {}}
     *     }
     * )
     */
$app->delete('/api/v1/Devices/{BTAddress}/MessageStats/DeleteByBTAddress', function (Request $request, Response $response) {
	$BTAddress = $request->getAttribute('BTAddress');

    if ($BTAddress == 'all') {
        // Admin-only: delete all message stats
        if (empty($_SESSION['userIsAdmin'])) {
            return $response->withStatus(403);
        }
        $this->get('helper')->DeleteBySql('DELETE FROM MessageStats', []);
    } else {
        $err = $this->get('helper')->requireDeviceAccess($response, $BTAddress);
        if ($err) return $err;
        $this->get('helper')->DeleteBySql('DELETE FROM MessageStats WHERE BTAddress = :BTAddress', ['BTAddress' => $BTAddress]);
    }
    return $response->withStatus(204);
})->setName("deleteMessageStatsByBTAddress");


# DEVICEACCESS 
/**
     * @SWG\Post(
     *     path="/api/v1/DeviceAccess/grant",
     *     description="Grant device access to a user. Called from WiRoc Config mobile app after BLE connection.",
     *     operationId="postDeviceAccessGrant",
     *     produces={"application/json"},
     *     @SWG\Parameter(
     *         name="body",
     *         in="body",
     *         description="Grant request",
     *         required=true,
     *         @SWG\Schema(ref="#/definitions/DeviceAccessGrantRequest"),
     *     ),
     *     @SWG\Response(
     *         response=200,
     *         description="command response",
     *         @SWG\Schema(
     *             ref="#/definitions/CommandResponse"
     *         ),
     *     ),
     *     security={
     *       {"api_key": {}}
     *     }
     * )
     */
$app->post('/api/v1/DeviceAccess/grant', function (Request $request, Response $response) {
    $objectArray = json_decode($request->getBody(), true);
    
    if (!isset($objectArray['UserEmail'], $objectArray['UserPassword'], $objectArray['BTAddress'])) {
        $res = new CommandResponse();
        $res->code = 1;
        $res->message = "Missing required fields: UserEmail, UserPassword, BTAddress";
        $response->getBody()->write(json_encode($res));
        return $response->withStatus(400);
    }

    if (!preg_match('/^([0-9A-Fa-f]{2}:){5}[0-9A-Fa-f]{2}$/', $objectArray['BTAddress'])) {
        $res = new CommandResponse();
        $res->code = 3;
        $res->message = "Invalid BTAddress format. Expected format: 00:00:00:00:00:00";
        $response->getBody()->write(json_encode($res));
        return $response->withStatus(400);
    }
    
    $pepper = $this->get('config')['pepper'];
    $pwd_peppered = hash_hmac("sha256", $objectArray['UserPassword'], $pepper);
    
    $userCls = User::class;
    $sql = "SELECT * FROM {$userCls::$tableName} WHERE Email = :Email";
    $user = $this->get('helper')->GetBySql($userCls, $sql, ['Email' => $objectArray['UserEmail']]);
    
    if ($user == null || !password_verify($pwd_peppered, $user->hashedPassword)) {
        $res = new CommandResponse();
        $res->code = 2;
        $res->message = "Invalid credentials";
        $response->getBody()->write(json_encode($res));
        return $response->withStatus(401);
    }
    
    $deviceAccessCls = DeviceAccess::class;
    $checkSql = "SELECT * FROM {$deviceAccessCls::$tableName} WHERE BTAddress = :BTAddress AND UserId = :UserId";
    $existing = $this->get('helper')->GetBySql($deviceAccessCls, $checkSql, [
        'BTAddress' => $objectArray['BTAddress'],
        'UserId' => $user->id
    ]);
    
    if ($existing) {
        $res = new CommandResponse();
        $res->code = 0;
        $res->message = "Access already granted";
        $response->getBody()->write(json_encode($res));
        return $response;
    }
    
    $insertSql = "INSERT INTO {$deviceAccessCls::$tableName} (BTAddress, UserId, GrantedAt, GrantedByUserId, createdTime) VALUES (:BTAddress, :UserId, NOW(), :GrantedByUserId, NOW())";
    $this->get('helper')->RunSql($insertSql, [
        'BTAddress' => $objectArray['BTAddress'],
        'UserId' => $user->id,
        'GrantedByUserId' => $user->id
    ]);
    
    $res = new CommandResponse();
    $res->code = 0;
    $res->message = "Device access granted";
    $response->getBody()->write(json_encode($res));
    return $response;
})->setName("postDeviceAccessGrant");


/**
     * @SWG\Post(
     *     path="/api/v1/DeviceAccess/revoke",
     *     description="Revoke device access from a user. The requesting user must have access to the device.",
     *     operationId="postDeviceAccessRevoke",
     *     produces={"application/json"},
     *     @SWG\Parameter(
     *         name="body",
     *         in="body",
     *         description="Revoke request",
     *         required=true,
     *         @SWG\Schema(ref="#/definitions/DeviceAccessRevokeRequest"),
     *     ),
     *     @SWG\Response(
     *         response=200,
     *         description="command response",
     *         @SWG\Schema(
     *             ref="#/definitions/CommandResponse"
     *         ),
     *     ),
     *     security={
     *       {}
     *     }
     * )
     */
$app->post('/api/v1/DeviceAccess/revoke', function (Request $request, Response $response) {
    $objectArray = json_decode($request->getBody(), true);
    $currentUserId = $_SESSION['userId'];
    
    if (!isset($objectArray['BTAddress'], $objectArray['UserId'])) {
        $res = new CommandResponse();
        $res->code = 1;
        $res->message = "Missing required fields: BTAddress, UserId";
        $response->getBody()->write(json_encode($res));
        return $response->withStatus(400);
    }
    
    $deviceAccessCls = DeviceAccess::class;
    $checkSql = "SELECT * FROM {$deviceAccessCls::$tableName} WHERE BTAddress = :BTAddress AND UserId = :UserId";
    $requesterAccess = $this->get('helper')->GetBySql($deviceAccessCls, $checkSql, [
        'BTAddress' => $objectArray['BTAddress'],
        'UserId' => $currentUserId
    ]);
    
    if (!$requesterAccess) {
        $res = new CommandResponse();
        $res->code = 3;
        $res->message = "You do not have access to this device";
        $response->getBody()->write(json_encode($res));
        return $response->withStatus(403);
    }
    
    $deleteSql = "DELETE FROM {$deviceAccessCls::$tableName} WHERE BTAddress = :BTAddress AND UserId = :UserId";
    $this->get('helper')->RunSql($deleteSql, [
        'BTAddress' => $objectArray['BTAddress'],
        'UserId' => $objectArray['UserId']
    ]);
    
    $res = new CommandResponse();
    $res->code = 0;
    $res->message = "Device access revoked";
    $response->getBody()->write(json_encode($res));
    return $response;
})->setName("postDeviceAccessRevoke");


/**
     * @SWG\Get(
     *     path="/api/v1/DeviceAccess",
     *     description="Returns all device access entries for devices the current user has access to",
     *     operationId="getDeviceAccesses",
     *     produces={"application/json"},
     *     @SWG\Response(
     *         response=200,
     *         description="device access response",
     *         @SWG\Schema(
     *             type="array",
     *             @SWG\Items(ref="#/definitions/DeviceAccess")
     *         ),
     *     ),
     *     security={
     *       {}
     *     }
     * )
     */
$app->get('/api/v1/DeviceAccess', function (Request $request, Response $response) {
    $currentUserId = $_SESSION['userId'];
    $isAdmin = !empty($_SESSION['userIsAdmin']);

    $deviceAccessCls = DeviceAccess::class;
    $selectFields = "SELECT da.id, da.BTAddress, da.UserId, u.email AS UserEmail, da.GrantedAt, da.GrantedByUserId, da.updateTime, da.createdTime,
                   d.name AS DeviceName
            FROM {$deviceAccessCls::$tableName} da
            JOIN Users u ON da.UserId = u.id
            LEFT JOIN Devices d ON da.BTAddress = d.BTAddress";

    if ($isAdmin) {
        $sql = "$selectFields ORDER BY da.BTAddress, da.UserId";
        $entries = $this->get('helper')->GetAllBySql($deviceAccessCls, $sql, []);
    } else {
        $sql = "$selectFields WHERE da.BTAddress IN (
                SELECT BTAddress FROM {$deviceAccessCls::$tableName} WHERE UserId = :CurrentUserId
            )
            ORDER BY da.BTAddress, da.UserId";
        $entries = $this->get('helper')->GetAllBySql($deviceAccessCls, $sql, [
            'CurrentUserId' => $currentUserId
        ]);
    }

    $response->getBody()->write(json_encode($entries));
    return $response;
})->setName("getDeviceAccesses");


/**
     * @SWG\Post(
     *     path="/api/v1/DeviceAccess/grantFromWeb",
     *     description="Grant device access from the website. No password required since the user is already authenticated. Admins can grant to any device; other users can only grant to devices they have access to.",
     *     operationId="postDeviceAccessGrantFromWeb",
     *     produces={"application/json"},
     *     @SWG\Parameter(
     *         name="body",
     *         in="body",
     *         description="Grant request (admin)",
     *         required=true,
     *         @SWG\Schema(ref="#/definitions/DeviceAccessGrantWebRequest"),
     *     ),
     *     @SWG\Response(
     *         response=200,
     *         description="command response",
     *         @SWG\Schema(
     *             ref="#/definitions/CommandResponse"
     *         ),
     *     ),
     *     security={
     *       {}
     *     }
     * )
     */
$app->post('/api/v1/DeviceAccess/grantFromWeb', function (Request $request, Response $response) {
    $objectArray = json_decode($request->getBody(), true);

    if (!isset($objectArray['UserEmail'], $objectArray['BTAddress'])) {
        $res = new CommandResponse();
        $res->code = 1;
        $res->message = "Missing required fields: UserEmail, BTAddress";
        $response->getBody()->write(json_encode($res));
        return $response->withStatus(400);
    }

    if (!preg_match('/^([0-9A-Fa-f]{2}:){5}[0-9A-Fa-f]{2}$/', $objectArray['BTAddress'])) {
        $res = new CommandResponse();
        $res->code = 3;
        $res->message = "Invalid BTAddress format. Expected format: 00:00:00:00:00:00";
        $response->getBody()->write(json_encode($res));
        return $response->withStatus(400);
    }

    $userCls = User::class;
    $sql = "SELECT * FROM {$userCls::$tableName} WHERE Email = :Email";
    $user = $this->get('helper')->GetBySql($userCls, $sql, ['Email' => $objectArray['UserEmail']]);

    if ($user == null) {
        $res = new CommandResponse();
        $res->code = 2;
        $res->message = "User not found";
        $response->getBody()->write(json_encode($res));
        return $response->withStatus(404);
    }

    $deviceAccessCls = DeviceAccess::class;
    $checkSql = "SELECT * FROM {$deviceAccessCls::$tableName} WHERE BTAddress = :BTAddress AND UserId = :UserId";
    $existing = $this->get('helper')->GetBySql($deviceAccessCls, $checkSql, [
        'BTAddress' => $objectArray['BTAddress'],
        'UserId' => $user->id
    ]);

    if ($existing) {
        $res = new CommandResponse();
        $res->code = 0;
        $res->message = "Access already granted";
        $response->getBody()->write(json_encode($res));
        return $response;
    }

    $currentUserId = $_SESSION['userId'];

    // Non-admin users must have access to the device to grant access to others
    if (empty($_SESSION['userIsAdmin'])) {
        $deviceAccessCls = DeviceAccess::class;
        $checkSql = "SELECT * FROM {$deviceAccessCls::$tableName} WHERE BTAddress = :BTAddress AND UserId = :UserId";
        $requesterAccess = $this->get('helper')->GetBySql($deviceAccessCls, $checkSql, [
            'BTAddress' => $objectArray['BTAddress'],
            'UserId' => $currentUserId
        ]);
        if (!$requesterAccess) {
            $res = new CommandResponse();
            $res->code = 4;
            $res->message = "You do not have access to this device";
            $response->getBody()->write(json_encode($res));
            return $response->withStatus(403);
        }
    }

    $insertSql = "INSERT INTO {$deviceAccessCls::$tableName} (BTAddress, UserId, GrantedAt, GrantedByUserId, createdTime) VALUES (:BTAddress, :UserId, NOW(), :GrantedByUserId, NOW())";
    $this->get('helper')->RunSql($insertSql, [
        'BTAddress' => $objectArray['BTAddress'],
        'UserId' => $user->id,
        'GrantedByUserId' => $currentUserId
    ]);

    $res = new CommandResponse();
    $res->code = 0;
    $res->message = "Device access granted";
    $response->getBody()->write(json_encode($res));
    return $response;
})->setName("postDeviceAccessGrantFromWeb");


/**
     * @SWG\Post(
     *     path="/api/v1/LogArchives",
     *     description="Upload a logarchive (zip file with logs and database): curl -X POST ""https://monitor.wiroc.se/api/v1/LogArchives"" -H ""accept: application/json"" -H ""Authorization: <apikey>"" -F ""newfile=@/path/to/zipfile.zip""",
     *     operationId="postLogArchives",
     *     @SWG\Response(
     *         response=200,
     *         description="",
     *     ),
     *     security={
     *       {"api_key": {}}
     *     }
     * )
     */
$app->post('/api/v1/LogArchives', function (Request $request, Response $response, $args) {
    $files = $request->getUploadedFiles();
    if (empty($files['newfile'])) {
        throw new Exception('Expected a newfile');
    }
 
    $newfile = $files['newfile'];
    $target_dir = $this->get('config')['upload']['log_archive_upload_directory'];
    if ($newfile->getSize() > 15000000) {
		throw new Exception('File is too large!');
	}
	$uploadFileName = $newfile->getClientFilename();
	$imageFileType = strtolower(pathinfo($uploadFileName,PATHINFO_EXTENSION));
	#if ($imageFileType !== 'zip') {
	#	throw new Exception('Not a zip file!');
	#}
    if ($newfile->getError() === UPLOAD_ERR_OK) {
		$newfile->moveTo("$target_dir$uploadFileName");
	}
	return $response;
})->setName("postLogArchives");


# WiRocPython2Releases
/**
 * @SWG\Get(
 *     path="/api/v1/WiRocPython2Releases?sort={sort}&limit={limit}&hwVersion={hwVersion}&hwRevision={hwRevision}&BTAddress={BTAddress}",
 *     description="Returns all releases of WiRocPython2",
 *     operationId="getWiRocPython2Releases",
 *     @SWG\Parameter(
*         description="columns to sort on",
*         in="path",
*         name="sort",
*         required=false,
*         type="string"
*     ),
*     @SWG\Parameter(
*         description="limit number of results returned",
*         in="path",
*         name="limit",
*         required=false,
*         type="string"
*     ),
*     @SWG\Parameter(
*         description="only return the ones relevant to hwVersion",
*         in="path",
*         name="hwVersion",
*         required=false,
*         type="string"
*     ),
*     @SWG\Parameter(
*         description="only return the ones relevant to hwRevision",
*         in="path",
*         name="hwRevision",
*         required=false,
*         type="string"
*     ),
*     @SWG\Parameter(
*         description="BT Address of device to get relevant releases for (checks releaseStatusKeyName of the device)",
*         in="path",
*         name="BTAddress",
*         required=false,
*         type="string"
*     ),
*     produces={"application/json"},
*     @SWG\Response(
*         response=200,
*         description="WiRocPython2Releases response",
*         @SWG\Schema(
*             type="array",
*             @SWG\Items(ref="#/definitions/WiRocPython2Release")
*         ),
*     ),
*     @SWG\Response(
*         response="default",
*         description="unexpected error",
*         @SWG\Schema(
*             ref="#/definitions/ErrorModel"
*         )
*     ),
*     security={
*       {"api_key": {}}
*     }
* )
*/
$app->get('/api/v1/WiRocPython2Releases', function ($request, $response) use ($app) {
    // find the device to get sortOrder of the releaseStatusKeyName
    $BTAddress = $request->getQueryParams()['BTAddress'] ?? '';
    $releaseStatusSortOrder = 0;
    if ($BTAddress != '') {
        $cls = Device::class;
        $releaseStatusKeyName = '';
        $sql = "SELECT * FROM {$cls::$tableName} WHERE BTAddress = :BTAddress";
        $device = $this->get('helper')->GetBySql($cls, $sql, ['BTAddress'=>$BTAddress]);
        if ($device) {
            $releaseStatusKeyName = $device->releaseStatusKeyName;
        }
        if ($releaseStatusKeyName != '') {
            $cls = ReleaseStatus::class;
            $sql = 'SELECT ReleaseStatuses.sortOrder FROM ReleaseStatuses WHERE ReleaseStatuses.keyName = :keyName';
            $sqlParams['keyName'] = $releaseStatusKeyName;
            $releaseStatus = $this->get('helper')->GetAllBySql($cls, $sql, $sqlParams, $request);
            if ($releaseStatus && count($releaseStatus) > 0) {
                $releaseStatusSortOrder = $releaseStatus[0]->sortOrder;
            }
        }
    }

    $cls = WiRocPython2Release::class;
    $limit = $this->get('helper')->getLimit($request);
    $sort = $this->get('helper')->getSort($cls, $request);
    $hwVersion = $request->getQueryParams()['hwVersion'] ?? '';
    $hwRevision = $request->getQueryParams()['hwRevision'] ?? '';

    $sqlParams = [];
    $sql = 'SELECT WiRocPython2Releases.*, ReleaseStatuses.displayName as releaseStatusDisplayName, ReleaseStatuses.keyName as releaseStatusKeyName FROM WiRocPython2Releases LEFT JOIN ReleaseStatuses ON WiRocPython2Releases.releaseStatusId = ReleaseStatuses.id';
    $sql .= ' WHERE ReleaseStatuses.sortOrder >= :releaseStatusSortOrder';
    $sqlParams['releaseStatusSortOrder'] = $releaseStatusSortOrder;
    if (ctype_digit($hwVersion))
    {
        $sql .= ' and (WiRocPython2Releases.minHWVersion <= :hwVersion and :hwVersion <= WiRocPython2Releases.maxHWVersion)';
        $sqlParams['hwVersion'] = $hwVersion;
    }
    if (ctype_digit($hwVersion) && ctype_digit($hwRevision))
    {
        $sql .= ' and ';
    }
    if (ctype_digit($hwRevision))
    {
       $sql .= '(WiRocPython2Releases.minHWVersion < :hwVersion  or (WiRocPython2Releases.minHWVersion = :hwVersion and WiRocPython2Releases.minHWRevision <= :hwRevision))';
       $sql .= ' and (WiRocPython2Releases.maxHWVersion > :hwVersion or (:hwVersion = WiRocPython2Releases.maxHWVersion and :hwRevision <= WiRocPython2Releases.maxHWRevision))';
 
       $sqlParams['hwRevision'] = $hwRevision;
    }
    $sql .= $sort . ' ' . $limit;

    $response->getBody()->write(json_encode($this->get('helper')->GetAllBySql($cls, $sql, $sqlParams, $request)));
    return $response;
})->setName("getWiRocPython2Releases");

/**
     * @SWG\Get(
     *     path="/api/v1/WiRocPython2Releases/{releaseId}",
     *     description="Gets a WiRocPython2Release",
     *     operationId="getWiRocPython2Release",
     *     produces={"application/json"},
     *     @SWG\Parameter(
     *         description="ID of the WiRocPython2Release",
     *         format="int64",
     *         in="path",
     *         name="releaseId",
     *         required=true,
     *         type="integer"
     *     ),
     *     @SWG\Response(
     *         response=200,
     *         description="WiRocPython2Release response",
     *         @SWG\Schema(
     *             ref="#/definitions/WiRocPython2Release"
     *         ),
     *     ),
     *     @SWG\Response(
     *         response="default",
     *         description="unexpected error",
     *         @SWG\Schema(
     *             ref="#/definitions/ErrorModel"
     *         )
     *     ),
     *     security={
     *       {"api_key": {}}
     *     }
     * )
     */
    $app->get('/api/v1/WiRocPython2Releases/{releaseId}', function (Request $request, Response $response) {
        $cls = WiRocPython2Release::class;
        $id = $request->getAttribute('releaseId');
        $release = $this->get('helper')->Get($cls, $cls::$tableName, $id);
        if ($release == false) 
        {
            
            return $response->withStatus(404);
        }
        $response->getBody()->write(json_encode($release));
        return $response;
    })->setName("getWiRocPython2Release");


/**
 * @SWG\Post(
 *     path="/api/v1/WiRocPython2Releases",
 *     description="Adds a new WiRocPython2Release",
 *     operationId="postWiRocPython2Release",
 *     @SWG\Parameter(
 *         name="WiRocPython2Release",
 *         in="body",
 *         description="WiRocPython2Release to add to the store",
 *         required=true,
 *         @SWG\Schema(ref="#/definitions/NewWiRocPython2Release"),
 *     ),
 *     produces={"application/json"},
 *     @SWG\Response(
 *         response=200,
 *         description="WiRocPython2Release response",
 *         @SWG\Schema(
 *             ref="#/definitions/WiRocPython2Release"
 *         ),
 *     ),
 *     @SWG\Response(
 *         response="default",
 *         description="unexpected error",
 *         @SWG\Schema(
 *             ref="#/definitions/ErrorModel"
 *         )
 *     ),
 *     security={
 *       {"api_key": {}}
 *     }
 * )
 */
$app->post('/api/v1/WiRocPython2Releases', function (Request $request, Response $response) {
    $cls = WiRocPython2Release::class;
    $objectArray = json_decode($request->getBody(), true);

    $excludeId = array_key_exists("id", $objectArray) ? $objectArray['id'] : -1;
    $duplicate = $this->get('helper')->GetBySql($cls,
        "SELECT * FROM {$cls::$tableName} WHERE (releaseName = :releaseName OR versionNumber = :versionNumber) AND id != :excludeId",
        ['releaseName' => $objectArray['releaseName'], 'versionNumber' => $objectArray['versionNumber'], 'excludeId' => $excludeId]);
    if ($duplicate) {
        $response->getBody()->write(json_encode(['error' => 'A release with that name or version number already exists.']));
        return $response->withStatus(400);
    }

    $urlToReleasePackage = 'https://github.com/henla464/WiRoc-Python-2/archive/v' . $objectArray['versionNumber'] . '.tar.gz';
    // Use basename() function to return the base name of file
    $localFilePath = "WiRocPython2ReleasePackages/" . basename($urlToReleasePackage);
      
    // Use file_get_contents() function to get the file
    // from url and use file_put_contents() function to
    // save the file by using base name
    if (file_put_contents($localFilePath, file_get_contents($urlToReleasePackage)))
    {
        // File downloaded successfully
        $md5Hash = md5_file($localFilePath);
        $objectArray['md5HashOfReleaseFile'] = $md5Hash;

        $objectArrayForSelect = [];
        if (array_key_exists("id", $objectArray)) {
            $objectArrayForSelect['id'] = $objectArray['id'];
        } else {
            $objectArrayForSelect['id'] = -1;
        }
        $id = $this->get('helper')->InsertOrUpdate($cls, $objectArray, $cls::$tableName, "SELECT * FROM {$cls::$tableName} WHERE id = :id", $objectArrayForSelect);
    
        $routeContext = RouteContext::fromRequest($request);
        $routeParser = $routeContext->getRouteParser();
        $url = $routeParser->relativeUrlFor('getWiRocPython2Release', ['releaseId' => $id]);
        return $response->withStatus(303)->withHeader('Location', $url);
    }
    else
    {
        throw new Exception('File downloading failed.');
    }

    
})->setName("postWiRocPython2Release");


/**
 * @SWG\Delete(
 *     path="/api/v1/WiRocPython2Releases/{releaseId}",
 *     description="Delete a WiRocPython2Release",
 *     operationId="deleteWiRocPython2Release",
 *     @SWG\Parameter(
 *         description="ID of the WiRocPython2Release",
 *         format="int64",
 *         in="path",
 *         name="releaseId",
 *         required=true,
 *         type="integer"
 *     ),
 *     @SWG\Response(
 *         response=204,
 *         description="deleted",
 *     ),
 *     @SWG\Response(
 *         response="default",
 *         description="unexpected error",
 *         @SWG\Schema(
 *             ref="#/definitions/ErrorModel"
 *         )
 *     ),
 *     security={
 *       {"api_key": {}}
 *     }
 * )
 */
$app->delete('/api/v1/WiRocPython2Releases/{releaseId}', function (Request $request, Response $response) {
    $id = $request->getAttribute('releaseId');
    $cls = WiRocPython2Release::class;
    $this->get('helper')->Delete($id, $cls::$tableName);
    return $response->withStatus(204);
})->setName("deleteWiRocPython2Release");


/**
 * @SWG\Patch(
 *     path="/api/v1/WiRocPython2Releases/{releaseId}",
 *     description="Update the MD5 checksum of a WiRocPython2Release",
 *     operationId="patchWiRocPython2Release",
 *     @SWG\Parameter(
 *         description="ID of the WiRocPython2Release",
 *         format="int64",
 *         in="path",
 *         name="releaseId",
 *         required=true,
 *         type="integer"
 *     ),
 *     @SWG\Parameter(
 *         name="body",
 *         in="body",
 *         description="Object with updated md5HashOfReleaseFile",
 *         required=true,
 *         @SWG\Schema(
 *             type="object",
 *             required={"md5HashOfReleaseFile"},
 *             @SWG\Property(property="md5HashOfReleaseFile", type="string")
 *         ),
 *     ),
 *     produces={"application/json"},
 *     @SWG\Response(
 *         response=200,
 *         description="command response",
 *         @SWG\Schema(
 *             ref="#/definitions/CommandResponse"
 *         ),
 *     ),
 *     @SWG\Response(
 *         response="default",
 *         description="unexpected error",
 *         @SWG\Schema(
 *             ref="#/definitions/ErrorModel"
 *         )
 *     ),
 *     security={
 *       {"api_key": {}}
 *     }
 * )
 */
$app->patch('/api/v1/WiRocPython2Releases/{releaseId}', function (Request $request, Response $response) {
    $id = $request->getAttribute('releaseId');
    $objectArray = json_decode($request->getBody(), true);

    if (!isset($objectArray['md5HashOfReleaseFile'])) {
        $res = new CommandResponse();
        $res->code = 1;
        $res->message = "Missing required field: md5HashOfReleaseFile";
        $response->getBody()->write(json_encode($res));
        return $response->withStatus(400);
    }

    $cls = WiRocPython2Release::class;
    $updateArray = ['md5HashOfReleaseFile' => $objectArray['md5HashOfReleaseFile']];
    $this->get('helper')->Update($cls, $updateArray, $cls::$tableName, $id);

    $res = new CommandResponse();
    $res->code = 0;
    $res->message = "MD5 checksum updated";
    $response->getBody()->write(json_encode($res));
    return $response;
})->setName("patchWiRocPython2Release");


# WiRocBLEAPIReleases
/**
 * @SWG\Get(
 *     path="/api/v1/WiRocBLEAPIReleases?sort={sort}&limit={limit}&hwVersion={hwVersion}&hwRevision={hwRevision}&BTAddress={BTAddress}",
 *     description="Returns all releases of WiRocBLEAPI",
 *     operationId="getWiRocBLEAPIReleases",
 *     @SWG\Parameter(
 *         description="columns to sort on",
 *         in="path",
 *         name="sort",
 *         required=false,
 *         type="string"
 *     ),
 *     @SWG\Parameter(
 *         description="limit number of results returned",
 *         in="path",
 *         name="limit",
 *         required=false,
 *         type="string"
 *     ),
 *     @SWG\Parameter(
 *         description="only return the ones relevant to hwVersion",
 *         in="path",
 *         name="hwVersion",
 *         required=false,
 *         type="string"
 *     ),
 *     @SWG\Parameter(
 *         description="only return the ones relevant to hwRevision",
 *         in="path",
 *         name="hwRevision",
 *         required=false,
 *         type="string"
 *     ),
 *      @SWG\Parameter(
 *         description="BTAddress of device to get relevant releases for (checks releaseStatusKeyName of the device)",
 *         in="path",
 *         name="BTAddress",
 *         required=false,
 *         type="string"
 *     ),
 *     produces={"application/json"},
 *     @SWG\Response(
 *         response=200,
 *         description="WiRocBLEAPIReleases response",
 *         @SWG\Schema(
 *             type="array",
 *             @SWG\Items(ref="#/definitions/WiRocBLEAPIRelease")
 *         ),
 *     ),
 *     @SWG\Response(
 *         response="default",
 *         description="unexpected error",
 *         @SWG\Schema(
 *             ref="#/definitions/ErrorModel"
 *         )
 *     ),
 *     security={
 *       {"api_key": {}}
 *     }
 * )
 */
$app->get('/api/v1/WiRocBLEAPIReleases', function ($request, $response) use ($app) {
    // find the device to get sortOrder of the releaseStatusKeyName
    $BTAddress = $request->getQueryParams()['BTAddress'] ?? '';
    $releaseStatusSortOrder = 0;
    if ($BTAddress != '') {
        $cls = Device::class;
        $releaseStatusKeyName = '';
        $sql = "SELECT * FROM {$cls::$tableName} WHERE BTAddress = :BTAddress";
        $device = $this->get('helper')->GetBySql($cls, $sql, ['BTAddress'=>$BTAddress]);
        if ($device) {
            $releaseStatusKeyName = $device->releaseStatusKeyName;
        }
        if ($releaseStatusKeyName != '') {
            $cls = ReleaseStatus::class;
            $sql = 'SELECT ReleaseStatuses.sortOrder FROM ReleaseStatuses WHERE ReleaseStatuses.keyName = :keyName';
            $sqlParams['keyName'] = $releaseStatusKeyName;
            $releaseStatus = $this->get('helper')->GetAllBySql($cls, $sql, $sqlParams, $request);
            if ($releaseStatus && count($releaseStatus) > 0) {
                $releaseStatusSortOrder = $releaseStatus[0]->sortOrder;
            }
        }
    }

    $cls = WiRocBLEAPIRelease::class;
    $limit = $this->get('helper')->getLimit($request);
    $sort = $this->get('helper')->getSort($cls, $request);
    $hwVersion = $request->getQueryParams()['hwVersion'] ?? '';
    $hwRevision = $request->getQueryParams()['hwRevision'] ?? '';
    $btAddress = $request->getQueryParams()['btAddress'] ?? '';
    $sqlParams = [];
    $sql = 'SELECT WiRocBLEAPIReleases.*, ReleaseStatuses.displayName as releaseStatusDisplayName, ReleaseStatuses.keyName as releaseStatusKeyName FROM WiRocBLEAPIReleases LEFT JOIN ReleaseStatuses ON WiRocBLEAPIReleases.releaseStatusId = ReleaseStatuses.id';
    $sql .= ' WHERE ReleaseStatuses.sortOrder >= :releaseStatusSortOrder';
    $sqlParams['releaseStatusSortOrder'] = $releaseStatusSortOrder;
    if (ctype_digit($hwVersion))
    {
        $sql .= ' and (WiRocBLEAPIReleases.minHWVersion <= :hwVersion and :hwVersion <= WiRocBLEAPIReleases.maxHWVersion)';
        $sqlParams['hwVersion'] = $hwVersion;
    }
    if (ctype_digit($hwVersion) && ctype_digit($hwRevision))
    {
        $sql .= ' and ';
    }
    if (ctype_digit($hwRevision))
    {
        $sql .= '(WiRocBLEAPIReleases.minHWVersion < :hwVersion  or (WiRocBLEAPIReleases.minHWVersion = :hwVersion and WiRocBLEAPIReleases.minHWRevision <= :hwRevision))';
        $sql .= ' and (WiRocBLEAPIReleases.maxHWVersion > :hwVersion or (:hwVersion = WiRocBLEAPIReleases.maxHWVersion and :hwRevision <= WiRocBLEAPIReleases.maxHWRevision))';
        $sqlParams['hwRevision'] = $hwRevision;
    }
    $sql .= $sort . ' ' . $limit;

    $response->getBody()->write(json_encode($this->get('helper')->GetAllBySql($cls, $sql, $sqlParams , $request)));
    return $response;
})->setName("getWiRocBLEAPIReleases");

/**
 * @SWG\Get(
 *     path="/api/v1/WiRocBLEAPIReleases/{releaseId}",
 *     description="Gets a WiRocBLEAPIRelease",
 *     operationId="getWiRocBLEAPIRelease",
 *     produces={"application/json"},
 *     @SWG\Parameter(
 *         description="ID of the WiRocBLEAPIRelease",
 *         format="int64",
 *         in="path",
 *         name="releaseId",
 *         required=true,
 *         type="integer"
 *     ),
 *     @SWG\Response(
 *         response=200,
 *         description="WiRocBLEAPIRelease response",
 *         @SWG\Schema(
 *             ref="#/definitions/WiRocBLEAPIRelease"
 *         ),
 *     ),
 *     @SWG\Response(
 *         response="default",
 *         description="unexpected error",
 *         @SWG\Schema(
 *             ref="#/definitions/ErrorModel"
 *         )
 *     ),
 *     security={
 *       {"api_key": {}}
 *     }
 * )
 */
$app->get('/api/v1/WiRocBLEAPIReleases/{releaseId}', function (Request $request, Response $response) {
    $cls = WiRocBLEAPIRelease::class;
    $id = $request->getAttribute('releaseId');
    $release = $this->get('helper')->Get($cls, $cls::$tableName, $id);
    if ($release == false) 
    {
        return $response->withStatus(404);
    }
    $response->getBody()->write(json_encode($release));
    return $response;
})->setName("getWiRocBLEAPIRelease");


/**
 * @SWG\Post(
 *     path="/api/v1/WiRocBLEAPIReleases",
 *     description="Adds a new WiRocBLEAPIRelease",
 *     operationId="postWiRocBLEAPIRelease",
 *     @SWG\Parameter(
 *         name="WiRocBLEAPIRelease",
 *         in="body",
 *         description="WiRocBLEAPIRelease to add to the store",
 *         required=true,
 *         @SWG\Schema(ref="#/definitions/NewWiRocBLEAPIRelease"),
 *     ),
 *     produces={"application/json"},
 *     @SWG\Response(
 *         response=200,
 *         description="WiRocBLEAPIRelease response",
 *         @SWG\Schema(
 *             ref="#/definitions/WiRocBLEAPIRelease"
 *         ),
 *     ),
 *     @SWG\Response(
 *         response="default",
 *         description="unexpected error",
 *         @SWG\Schema(
 *             ref="#/definitions/ErrorModel"
 *         )
 *     ),
 *     security={
 *       {"api_key": {}}
 *     }
 * )
 */
$app->post('/api/v1/WiRocBLEAPIReleases', function (Request $request, Response $response) {
    $cls = WiRocBLEAPIRelease::class;
    $objectArray = json_decode($request->getBody(), true);

    $excludeId = array_key_exists("id", $objectArray) ? $objectArray['id'] : -1;
    $duplicate = $this->get('helper')->GetBySql($cls,
        "SELECT * FROM {$cls::$tableName} WHERE (releaseName = :releaseName OR versionNumber = :versionNumber) AND id != :excludeId",
        ['releaseName' => $objectArray['releaseName'], 'versionNumber' => $objectArray['versionNumber'], 'excludeId' => $excludeId]);
    if ($duplicate) {
        $response->getBody()->write(json_encode(['error' => 'A release with that name or version number already exists.']));
        return $response->withStatus(400);
    }

    $urlToReleasePackage = 'https://github.com/henla464/WiRoc-BLE-API/archive/v' . $objectArray['versionNumber'] . '.tar.gz';
    // Use basename() function to return the base name of file
    $localFilePath = "WiRocBLEAPIReleasePackages/" . basename($urlToReleasePackage);
      
    // Use file_get_contents() function to get the file
    // from url and use file_put_contents() function to
    // save the file by using base name
    if (file_put_contents($localFilePath, file_get_contents($urlToReleasePackage)))
    {
        // File downloaded successfully
        $md5Hash = md5_file($localFilePath);
        $objectArray['md5HashOfReleaseFile'] = $md5Hash;
            
        $objectArrayForSelect = [];
        if (array_key_exists("id", $objectArray)) {
            $objectArrayForSelect['id'] = $objectArray['id'];
        } else {
            $objectArrayForSelect['id'] = -1;
        }
        $id = $this->get('helper')->InsertOrUpdate($cls, $objectArray, $cls::$tableName, "SELECT * FROM {$cls::$tableName} WHERE id = :id", $objectArrayForSelect);
        

        $routeContext = RouteContext::fromRequest($request);
        $routeParser = $routeContext->getRouteParser();
        $url = $routeParser->relativeUrlFor('getWiRocBLEAPIRelease', ['releaseId' => $id]);
        return $response->withStatus(303)->withHeader('Location', $url);
    }
    else
    {
        throw new Exception('File downloading failed.');
    }
})->setName("postWiRocBLEAPIRelease");


/**
 * @SWG\Delete(
 *     path="/api/v1/WiRocBLEAPIReleases/{releaseId}",
 *     description="Delete a WiRocBLEAPIRelease",
 *     operationId="deleteWiRocBLEAPIRelease",
 *     @SWG\Parameter(
 *         description="ID of the WiRocBLEAPIRelease",
 *         format="int64",
 *         in="path",
 *         name="releaseId",
 *         required=true,
 *         type="integer"
 *     ),
 *     @SWG\Response(
 *         response=204,
 *         description="deleted",
 *     ),
 *     @SWG\Response(
 *         response="default",
 *         description="unexpected error",
 *         @SWG\Schema(
 *             ref="#/definitions/ErrorModel"
 *         )
 *     ),
 *     security={
 *       {"api_key": {}}
 *     }
 * )
 */
$app->delete('/api/v1/WiRocBLEAPIReleases/{releaseId}', function (Request $request, Response $response) {
    $id = $request->getAttribute('releaseId');
    $cls = WiRocBLEAPIRelease::class;
    $this->get('helper')->Delete($id, $cls::$tableName);
    return $response->withStatus(204);
})->setName("deleteWiRocBLEAPIRelease");


/**
 * @SWG\Patch(
 *     path="/api/v1/WiRocBLEAPIReleases/{releaseId}",
 *     description="Update the MD5 checksum of a WiRocBLEAPIRelease",
 *     operationId="patchWiRocBLEAPIRelease",
 *     @SWG\Parameter(
 *         description="ID of the WiRocBLEAPIRelease",
 *         format="int64",
 *         in="path",
 *         name="releaseId",
 *         required=true,
 *         type="integer"
 *     ),
 *     @SWG\Parameter(
 *         name="body",
 *         in="body",
 *         description="Object with updated md5HashOfReleaseFile",
 *         required=true,
 *         @SWG\Schema(
 *             type="object",
 *             required={"md5HashOfReleaseFile"},
 *             @SWG\Property(property="md5HashOfReleaseFile", type="string")
 *         ),
 *     ),
 *     produces={"application/json"},
 *     @SWG\Response(
 *         response=200,
 *         description="command response",
 *         @SWG\Schema(
 *             ref="#/definitions/CommandResponse"
 *         ),
 *     ),
 *     @SWG\Response(
 *         response="default",
 *         description="unexpected error",
 *         @SWG\Schema(
 *             ref="#/definitions/ErrorModel"
 *         )
 *     ),
 *     security={
 *       {"api_key": {}}
 *     }
 * )
 */
$app->patch('/api/v1/WiRocBLEAPIReleases/{releaseId}', function (Request $request, Response $response) {
    $id = $request->getAttribute('releaseId');
    $objectArray = json_decode($request->getBody(), true);

    if (!isset($objectArray['md5HashOfReleaseFile'])) {
        $res = new CommandResponse();
        $res->code = 1;
        $res->message = "Missing required field: md5HashOfReleaseFile";
        $response->getBody()->write(json_encode($res));
        return $response->withStatus(400);
    }

    $cls = WiRocBLEAPIRelease::class;
    $updateArray = ['md5HashOfReleaseFile' => $objectArray['md5HashOfReleaseFile']];
    $this->get('helper')->Update($cls, $updateArray, $cls::$tableName, $id);

    $res = new CommandResponse();
    $res->code = 0;
    $res->message = "MD5 checksum updated";
    $response->getBody()->write(json_encode($res));
    return $response;
})->setName("patchWiRocBLEAPIRelease");



# ReleaseStatus
/**
 * @SWG\Get(
 *     path="/api/v1/ReleaseStatuses?sort={sort}&limit={limit}",
 *     description="Returns all release statuses",
 *     operationId="getReleaseStatuses",
 *     produces={"application/json"},
 *     @SWG\Parameter(
 *         description="columns to sort on",
 *         in="path",
 *         name="sort",
 *         required=false,
 *         type="string"
 *     ),
 *     @SWG\Parameter(
 *         description="limit number of results returned",
 *         in="path",
 *         name="limit",
 *         required=false,
 *         format="int64",
 *         type="integer"
 *     ),
 *     @SWG\Response(
 *         response=200,
 *         description="ReleaseStatuses response",
 *         @SWG\Schema(
 *             type="array",
 *             @SWG\Items(ref="#/definitions/ReleaseStatus")
 *         ),
 *     ),
 *     @SWG\Response(
 *         response="default",
 *         description="unexpected error",
 *         @SWG\Schema(
 *             ref="#/definitions/ErrorModel"
 *         )
 *     ),
 *     security={
 *       {"api_key": {}}
 *     }
 * )
 */
$app->get('/api/v1/ReleaseStatuses', function ($request, $response) use ($app) {
    $cls = ReleaseStatus::class;
    $response->getBody()->write(json_encode($this->get('helper')->GetAll($cls, $cls::$tableName, $request)));
    return $response;
})->setName("getReleaseStatuses");

/**
 * @SWG\Get(
 *     path="/api/v1/ReleaseStatuses/{releaseStatusId}",
 *     description="Gets a ReleaseStatus",
 *     operationId="getReleaseStatus",
 *     produces={"application/json"},
 *     @SWG\Parameter(
 *         description="ID of the ReleaseStatus",
 *         format="int64",
 *         in="path",
 *         name="releaseStatusId",
 *         required=true,
 *         type="integer"
 *     ),
 *     @SWG\Response(
 *         response=200,
 *         description="ReleaseStatus response",
 *         @SWG\Schema(
 *             ref="#/definitions/ReleaseStatus"
 *         ),
 *     ),
 *     @SWG\Response(
 *         response="default",
 *         description="unexpected error",
 *         @SWG\Schema(
 *             ref="#/definitions/ErrorModel"
 *         )
 *     ),
 *     security={
 *       {"api_key": {}}
 *     }
 * )
 */
$app->get('/api/v1/ReleaseStatuses/{releaseStatusId}', function (Request $request, Response $response) {
    $cls = ReleaseStatus::class;
    $id = $request->getAttribute('releaseStatusId');
    $releaseStatus = $this->get('helper')->Get($cls, $cls::$tableName, $id);
    if ($releaseStatus == false) 
    {
        
        return $response->withStatus(404);
    }
    $response->getBody()->write(json_encode($releaseStatus));
    return $response;
})->setName("getReleaseStatus");


/**
 * @SWG\Post(
 *     path="/api/v1/ReleaseStatuses",
 *     description="Adds a new ReleaseStatus",
 *     operationId="postReleaseStatus",
 *     @SWG\Parameter(
 *         name="ReleaseStatus",
 *         in="body",
 *         description="ReleaseStatus to add to the store",
 *         required=true,
 *         @SWG\Schema(ref="#/definitions/NewReleaseStatus"),
 *     ),
 *     produces={"application/json"},
 *     @SWG\Response(
 *         response=200,
 *         description="ReleaseStatus response",
 *         @SWG\Schema(
 *             ref="#/definitions/ReleaseStatus"
 *         ),
 *     ),
 *     @SWG\Response(
 *         response="default",
 *         description="unexpected error",
 *         @SWG\Schema(
 *             ref="#/definitions/ErrorModel"
 *         )
 *     ),
 *     security={
 *       {"api_key": {}}
 *     }
 * )
 */
$app->post('/api/v1/ReleaseStatuses', function (Request $request, Response $response) {
    $cls = ReleaseStatus::class;
    $objectArray = json_decode($request->getBody(), true);
    
    $id = $this->get('helper')->Insert($cls, $objectArray, $cls::$tableName);
    $routeContext = RouteContext::fromRequest($request);
    $routeParser = $routeContext->getRouteParser();
    $url = $routeParser->relativeUrlFor('getReleaseStatus', ['releaseStatusId' => $id]);
    return $response->withStatus(303)->withHeader('Location', $url);
})->setName("postReleaseStatus");


/**
 * @SWG\Delete(
 *     path="/api/v1/ReleaseStatuses/{releaseStatusId}",
 *     description="Delete a ReleaseStatus",
 *     operationId="deleteReleaseStatus",
 *     @SWG\Parameter(
 *         description="ID of the ReleaseStatus",
 *         format="int64",
 *         in="path",
 *         name="releaseStatusId",
 *         required=true,
 *         type="integer"
 *     ),
 *     @SWG\Response(
 *         response=204,
 *         description="deleted",
 *     ),
 *     @SWG\Response(
 *         response="default",
 *         description="unexpected error",
 *         @SWG\Schema(
 *             ref="#/definitions/ErrorModel"
 *         )
 *     ),
 *     security={
 *       {"api_key": {}}
 *     }
 * )
 */
$app->delete('/api/v1/ReleaseStatuses/{releaseStatusId}', function (Request $request, Response $response) {
    $id = $request->getAttribute('releaseStatusId');
    $cls = ReleaseStatus::class;
    $this->get('helper')->Delete($id, $cls::$tableName);
    return $response->withStatus(204);
})->setName("deleteReleaseStatus");


# WiRocBLEAPIReleaseUpgradeScripts
/**
 * @SWG\Get(
 *     path="/api/v1/WiRocBLEAPIReleaseUpgradeScripts?sort={sort}&limit={limit}&limitFromVersion={limitFromVersion}&limitToVersion={limitToVersion}",
 *     description="Returns all WiRocBLEAPIReleaseUpgradeScripts",
 *     operationId="getWiRocBLEAPIReleaseUpgradeScripts",
 *     produces={"application/json"},
 *     @SWG\Parameter(
 *         description="columns to sort on",
 *         in="path",
 *         name="sort",
 *         required=false,
 *         type="string"
 *     ),
 *     @SWG\Parameter(
 *         description="limit number of results returned",
 *         in="path",
 *         name="limit",
 *         required=false,
 *         format="int64",
 *         type="integer"
 *     ),
 *     @SWG\Parameter(
 *         description="only return those belonging to version number > limitFromVersion",
 *         in="path",
 *         name="limitFromVersion",
 *         required=false,
 *         type="string"
 *     ),
 *     @SWG\Parameter(
 *         description="only return those belonging to version number <= limitToVersion",
 *         in="path",
 *         name="limitToVersion",
 *         required=false,
 *         type="string"
 *     ),
 *     @SWG\Response(
 *         response=200,
 *         description="WiRocBLEAPIReleaseUpgradeScripts response",
 *         @SWG\Schema(
 *             type="array",
 *             @SWG\Items(ref="#/definitions/WiRocBLEAPIReleaseUpgradeScript")
 *         ),
 *     ),
 *     @SWG\Response(
 *         response="default",
 *         description="unexpected error",
 *         @SWG\Schema(
 *             ref="#/definitions/ErrorModel"
 *         )
 *     ),
 *     security={
 *       {"api_key": {}}
 *     }
 * )
 */
$app->get('/api/v1/WiRocBLEAPIReleaseUpgradeScripts', function ($request, $response) use ($app) {
    $cls = WiRocBLEAPIReleaseUpgradeScript::class;
    $limitFromVersion = $request->getQueryParams()['limitFromVersion'] ?? '';
    $limitFromVersion = ltrim($limitFromVersion, 'v');
    $limitFromVersion = ltrim($limitFromVersion, 'V');
    $limitToVersion = $request->getQueryParams()['limitToVersion'] ?? '';
    $limitToVersion = ltrim($limitToVersion, 'v');
    $limitToVersion = ltrim($limitToVersion, 'V');

    $sort = $this->get('helper')->getSort($cls, $request);
    $limit = $this->get('helper')->getLimit($request);
  
    $sql = 'SELECT WiRocBLEAPIReleaseUpgradeScripts.*, WiRocBLEAPIReleases.releaseName, WiRocBLEAPIReleases.versionNumber 
    FROM WiRocBLEAPIReleaseUpgradeScripts JOIN WiRocBLEAPIReleases 
    ON WiRocBLEAPIReleaseUpgradeScripts.releaseId = WiRocBLEAPIReleases.id';
    $sqlParam = [];
    if ($limitFromVersion != '' && $limitToVersion != '') {
        $sql .= ' WHERE versionNumber > :limitFromVersion AND versionNumber <= :limitToVersion';
        $sqlParam['limitFromVersion'] = $limitFromVersion;
        $sqlParam['limitToVersion'] = $limitToVersion;
    }
    $sql .= $sort . ' ' . $limit;
	$response->getBody()->write(json_encode($this->get('helper')->GetAllBySql($cls, $sql, $sqlParam, $request)));

    return $response;
})->setName("getWiRocBLEAPIReleaseUpgradeScripts");


/**
 * @SWG\Get(
 *     path="/api/v1/WiRocBLEAPIReleaseUpgradeScript/{scriptId}",
 *     description="Gets a WiRocBLEAPIReleaseUpgradeScript",
 *     operationId="getWiRocBLEAPIReleaseUpgradeScript",
 *     produces={"application/json"},
 *     @SWG\Parameter(
 *         description="ID of the WiRocBLEAPIReleaseUpgradeScript",
 *         format="int64",
 *         in="path",
 *         name="scriptId",
 *         required=true,
 *         type="integer"
 *     ),
 *     @SWG\Response(
 *         response=200,
 *         description="WiRocBLEAPIReleaseUpgradeScript response",
 *         @SWG\Schema(
 *             ref="#/definitions/WiRocBLEAPIReleaseUpgradeScript"
 *         ),
 *     ),
 *     @SWG\Response(
 *         response="default",
 *         description="unexpected error",
 *         @SWG\Schema(
 *             ref="#/definitions/ErrorModel"
 *         )
 *     ),
 *     security={
 *       {"api_key": {}}
 *     }
 * )
 */
$app->get('/api/v1/WiRocBLEAPIReleaseUpgradeScripts/{scriptId}', function (Request $request, Response $response) {
    $cls = WiRocBLEAPIReleaseUpgradeScript::class;
    $id = $request->getAttribute('scriptId');
    $WiRocBLEAPIReleaseUpgradeScript = $this->get('helper')->Get($cls, $cls::$tableName, $id);
    if ($WiRocBLEAPIReleaseUpgradeScript == false) 
    {
        return $response->withStatus(404);
    }
    $response->getBody()->write(json_encode($WiRocBLEAPIReleaseUpgradeScript));
    return $response;
})->setName("getWiRocBLEAPIReleaseUpgradeScript");



/**
 * @SWG\Post(
 *     path="/api/v1/WiRocBLEAPIReleaseUpgradeScripts",
 *     description="Adds a new WiRocBLEAPIReleaseUpgradeScript",
 *     operationId="postWiRocBLEAPIReleaseUpgradeScript",
 *     @SWG\Parameter(
 *         name="WiRocBLEAPIReleaseUpgradeScript",
 *         in="body",
 *         description="WiRocBLEAPIReleaseUpgradeScript to add to the store",
 *         required=true,
 *         @SWG\Schema(ref="#/definitions/UpsertWiRocBLEAPIReleaseUpgradeScript"),
 *     ),
 *     produces={"application/json"},
 *     @SWG\Response(
 *         response=200,
 *         description="WiRocBLEAPIReleaseUpgradeScript response",
 *         @SWG\Schema(
 *             ref="#/definitions/WiRocBLEAPIReleaseUpgradeScript"
 *         ),
 *     ),
 *     @SWG\Response(
 *         response="default",
 *         description="unexpected error",
 *         @SWG\Schema(
 *             ref="#/definitions/ErrorModel"
 *         )
 *     ),
 *     security={
 *       {"api_key": {}}
 *     }
 * )
 */
$app->post('/api/v1/WiRocBLEAPIReleaseUpgradeScripts', function (Request $request, Response $response) {
    $cls = WiRocBLEAPIReleaseUpgradeScript::class;
    $objectArray = json_decode($request->getBody(), true);
    
    $objectArrayForSelect = [];
    if (array_key_exists("id", $objectArray)) {
        $objectArrayForSelect['id'] = $objectArray['id'];
    } else {
        $objectArrayForSelect['id'] = -1;
    }
    //$objectArrayForSelect['id'] = 4;
    $id = $this->get('helper')->InsertOrUpdate($cls, $objectArray, $cls::$tableName, "SELECT * FROM {$cls::$tableName} WHERE id = :id", $objectArrayForSelect);
  
    $routeContext = RouteContext::fromRequest($request);
    $routeParser = $routeContext->getRouteParser();
    $url = $routeParser->relativeUrlFor('getWiRocBLEAPIReleaseUpgradeScript', ['scriptId' => $id]);
    return $response->withStatus(303)->withHeader('Location', $url);
})->setName("postWiRocBLEAPIReleaseUpgradeScript");


/**
 * @SWG\Delete(
 *     path="/api/v1/WiRocBLEAPIReleaseUpgradeScripts/{scriptId}",
 *     description="Delete a WiRocBLEAPIReleaseUpgradeScript",
 *     operationId="deleteWiRocBLEAPIReleaseUpgradeScript",
 *     @SWG\Parameter(
 *         description="ID of the WiRocBLEAPIReleaseUpgradeScript",
 *         format="int64",
 *         in="path",
 *         name="scriptId",
 *         required=true,
 *         type="integer"
 *     ),
 *     @SWG\Response(
 *         response=204,
 *         description="deleted",
 *     ),
 *     @SWG\Response(
 *         response="default",
 *         description="unexpected error",
 *         @SWG\Schema(
 *             ref="#/definitions/ErrorModel"
 *         )
 *     ),
 *     security={
 *       {"api_key": {}}
 *     }
 * )
 */
$app->delete('/api/v1/WiRocBLEAPIReleaseUpgradeScripts/{scriptId}', function (Request $request, Response $response) {
    $id = $request->getAttribute('scriptId');
    $cls = WiRocBLEAPIReleaseUpgradeScript::class;
    $this->get('helper')->Delete($id, $cls::$tableName);
    return $response->withStatus(204);
})->setName("deleteWiRocBLEAPIReleaseUpgradeScript");


# WiRocPython2ReleaseUpgradeScripts
/**
 * @SWG\Get(
 *     path="/api/v1/WiRocPython2ReleaseUpgradeScripts?sort={sort}&limit={limit}&limitFromVersion={limitFromVersion}&limitToVersion={limitToVersion}",
 *     description="Returns all WiRocPython2ReleaseUpgradeScripts",
 *     operationId="getWiRocPython2ReleaseUpgradeScripts",
 *     produces={"application/json"},
 *     @SWG\Parameter(
 *         description="columns to sort on",
 *         in="path",
 *         name="sort",
 *         required=false,
 *         type="string"
 *     ),
 *     @SWG\Parameter(
 *         description="limit number of results returned",
 *         in="path",
 *         name="limit",
 *         required=false,
 *         format="int64",
 *         type="integer"
 *     ),
 *     @SWG\Parameter(
 *         description="only return those belonging to version number > limitFromVersion",
 *         in="path",
 *         name="limitFromVersion",
 *         required=false,
 *         type="string"
 *     ),
 *     @SWG\Parameter(
 *         description="only return those belonging to version number <= limitToVersion",
 *         in="path",
 *         name="limitToVersion",
 *         required=false,
 *         type="string"
 *     ),
 *     @SWG\Response(
 *         response=200,
 *         description="WiRocPython2ReleaseUpgradeScripts response",
 *         @SWG\Schema(
 *             type="array",
 *             @SWG\Items(ref="#/definitions/WiRocPython2ReleaseUpgradeScript")
 *         ),
 *     ),
 *     @SWG\Response(
 *         response="default",
 *         description="unexpected error",
 *         @SWG\Schema(
 *             ref="#/definitions/ErrorModel"
 *         )
 *     ),
 *     security={
 *       {"api_key": {}}
 *     }
 * )
 */
$app->get('/api/v1/WiRocPython2ReleaseUpgradeScripts', function ($request, $response) use ($app) {
    $cls = WiRocPython2ReleaseUpgradeScript::class;
 
    $limitFromVersion = $request->getQueryParams()['limitFromVersion'] ?? '';
    $limitFromVersion = ltrim($limitFromVersion, 'v');
    $limitFromVersion = ltrim($limitFromVersion, 'V');
    $limitToVersion = $request->getQueryParams()['limitToVersion'] ?? '';
    $limitToVersion = ltrim($limitToVersion, 'v');
    $limitToVersion = ltrim($limitToVersion, 'V');
    $sort = $this->get('helper')->getSort($cls, $request);
    $limit = $this->get('helper')->getLimit($request);

    $sql = 'SELECT WiRocPython2ReleaseUpgradeScripts.*, WiRocPython2Releases.releaseName, WiRocPython2Releases.versionNumber 
    FROM WiRocPython2ReleaseUpgradeScripts LEFT JOIN WiRocPython2Releases 
    ON WiRocPython2ReleaseUpgradeScripts.releaseId = WiRocPython2Releases.id';
    $sqlParam = [];
	if ($limitFromVersion != '' && $limitToVersion != '') {
        $sql .= ' WHERE WiRocPython2Releases.versionNumber > :limitFromVersion AND WiRocPython2Releases.versionNumber <= :limitToVersion';
        $sqlParam['limitFromVersion'] = $limitFromVersion;
        $sqlParam['limitToVersion'] = $limitToVersion;
    }
    $sql .= $sort . ' ' . $limit;
    $response->getBody()->write(json_encode($this->get('helper')->GetAllBySql($cls, $sql, $sqlParam, $request)));
    
    return $response;
})->setName("getWiRocPython2ReleaseUpgradeScripts");

/**
 * @SWG\Get(
 *     path="/api/v1/WiRocPython2ReleaseUpgradeScript/{scriptId}",
 *     description="Gets a WiRocPython2ReleaseUpgradeScript",
 *     operationId="getWiRocPython2ReleaseUpgradeScript",
 *     produces={"application/json"},
 *     @SWG\Parameter(
 *         description="ID of the WiRocPython2ReleaseUpgradeScript",
 *         format="int64",
 *         in="path",
 *         name="scriptId",
 *         required=true,
 *         type="integer"
 *     ),
 *     @SWG\Response(
 *         response=200,
 *         description="WiRocPython2ReleaseUpgradeScript response",
 *         @SWG\Schema(
 *             ref="#/definitions/WiRocPython2ReleaseUpgradeScript"
 *         ),
 *     ),
 *     @SWG\Response(
 *         response="default",
 *         description="unexpected error",
 *         @SWG\Schema(
 *             ref="#/definitions/ErrorModel"
 *         )
 *     ),
 *     security={
 *       {"api_key": {}}
 *     }
 * )
 */
$app->get('/api/v1/WiRocPython2ReleaseUpgradeScripts/{scriptId}', function (Request $request, Response $response) {
    $cls = WiRocPython2ReleaseUpgradeScript::class;
    $id = $request->getAttribute('scriptId');
    $WiRocPython2ReleaseUpgradeScript = $this->get('helper')->Get($cls, $cls::$tableName, $id);
    if ($WiRocPython2ReleaseUpgradeScript == false) 
    {
        return $response->withStatus(404);
    }
    $response->getBody()->write(json_encode($WiRocPython2ReleaseUpgradeScript));
    return $response;
})->setName("getWiRocPython2ReleaseUpgradeScript");


/**
 * @SWG\Post(
 *     path="/api/v1/WiRocPython2ReleaseUpgradeScripts",
 *     description="Adds a new WiRocPython2ReleaseUpgradeScript",
 *     operationId="postWiRocPython2ReleaseUpgradeScript",
 *     @SWG\Parameter(
 *         name="WiRocPython2ReleaseUpgradeScript",
 *         in="body",
 *         description="WiRocPython2ReleaseUpgradeScript to add to the store",
 *         required=true,
 *         @SWG\Schema(ref="#/definitions/UpsertWiRocPython2ReleaseUpgradeScript"),
 *     ),
 *     produces={"application/json"},
 *     @SWG\Response(
 *         response=200,
 *         description="WiRocPython2ReleaseUpgradeScript response",
 *         @SWG\Schema(
 *             ref="#/definitions/WiRocPython2ReleaseUpgradeScript"
 *         ),
 *     ),
 *     @SWG\Response(
 *         response="default",
 *         description="unexpected error",
 *         @SWG\Schema(
 *             ref="#/definitions/ErrorModel"
 *         )
 *     ),
 *     security={
 *       {"api_key": {}}
 *     }
 * )
 */
$app->post('/api/v1/WiRocPython2ReleaseUpgradeScripts', function (Request $request, Response $response) {
    $cls = WiRocPython2ReleaseUpgradeScript::class;
    $objectArray = json_decode($request->getBody(), true);
    
    $objectArrayForSelect = [];
    if (array_key_exists("id", $objectArray)) {
        $objectArrayForSelect['id'] = $objectArray['id'];
    } else {
        $objectArrayForSelect['id'] = -1;
    }
    $id = $this->get('helper')->InsertOrUpdate($cls, $objectArray, $cls::$tableName, "SELECT * FROM {$cls::$tableName} WHERE id = :id", $objectArrayForSelect);
  
    $routeContext = RouteContext::fromRequest($request);
    $routeParser = $routeContext->getRouteParser();
    $url = $routeParser->relativeUrlFor('getWiRocPython2ReleaseUpgradeScript', ['scriptId' => $id]);
    return $response->withStatus(303)->withHeader('Location', $url);
})->setName("postWiRocPython2ReleaseUpgradeScript");


/**
 * @SWG\Delete(
 *     path="/api/v1/WiRocPython2ReleaseUpgradeScripts/{scriptId}",
 *     description="Delete a WiRocPython2ReleaseUpgradeScript",
 *     operationId="deleteWiRocPython2ReleaseUpgradeScript",
 *     @SWG\Parameter(
 *         description="ID of the WiRocPython2ReleaseUpgradeScript",
 *         format="int64",
 *         in="path",
 *         name="scriptId",
 *         required=true,
 *         type="integer"
 *     ),
 *     @SWG\Response(
 *         response=204,
 *         description="deleted",
 *     ),
 *     @SWG\Response(
 *         response="default",
 *         description="unexpected error",
 *         @SWG\Schema(
 *             ref="#/definitions/ErrorModel"
 *         )
 *     ),
 *     security={
 *       {"api_key": {}}
 *     }
 * )
 */
$app->delete('/api/v1/WiRocPython2ReleaseUpgradeScripts/{scriptId}', function (Request $request, Response $response) {
    $id = $request->getAttribute('scriptId');
    $cls = WiRocPython2ReleaseUpgradeScript::class;
    $this->get('helper')->Delete($id, $cls::$tableName);
    return $response->withStatus(204);
})->setName("deleteWiRocPython2ReleaseUpgradeScript");


# COMPETITION MAP
/**
 * @SWG\Get(
 *     path="/api/v1/Competitions/{competitionId}/Controls/withDevices",
 *     description="Returns all controls for a competition with their associated WiRoc device info. Requires competition edit access.",
 *     operationId="getCompetitionControlsWithDevices",
 *     @SWG\Parameter(
 *         description="ID of the Competition",
 *         format="int64", in="path", name="competitionId", required=true, type="integer"
 *     ),
 *     @SWG\Response(response=200, description="Controls with device info"),
 *     security={ {} }
 * )
 */
$app->get('/api/v1/Competitions/{competitionId}/Controls/withDevices', function (Request $request, Response $response) {
    $competitionId = $request->getAttribute('competitionId');

    $err = $this->get('helper')->requireCompetitionViewAccess($response, $competitionId);
    if ($err) return $err;

    $sql = "SELECT c.id, c.controlNumber, c.name as controlName, c.description, c.mapX, c.mapY, c.controlType,
                   d.id as deviceId, d.name as deviceName, d.BTAddress as deviceBTAddress,
                   d.headBTAddress as deviceHeadBTAddress,
                   d.batteryIsLow, IFNULL(ds.batteryLevel, 0) as batteryLevel, d.localIPAddress,
                   CASE WHEN d.reportTime > DATE_ADD(SYSDATE(), INTERVAL -6 MINUTE) THEN true ELSE false END as deviceRecentlyReported
            FROM Controls c
            LEFT JOIN Devices d ON d.controlId = c.id
            LEFT JOIN DeviceStatuses ds ON (ds.Id = (SELECT Id FROM DeviceStatuses WHERE BTAddress = d.BTAddress ORDER BY createdTime DESC LIMIT 1))
            WHERE c.competitionId = :competitionId
            ORDER BY c.controlNumber";
    $entries = $this->get('helper')->GetAllBySql(Control::class, $sql, ['competitionId' => $competitionId]);
    $response->getBody()->write(json_encode($entries));
    return $response;
})->setName("getCompetitionControlsWithDevices");

/**
 * @SWG\Get(
 *     path="/api/v1/Competitions/{competitionId}/MeshTopology",
 *     description="Returns the newest fresh root mesh topology for a competition, resolved to control positions, plus per-node mesh state and neighbour links.",
 *     operationId="getCompetitionMeshTopology",
 *     @SWG\Parameter(description="ID of the Competition", format="int64", in="path", name="competitionId", required=true, type="integer"),
 *     @SWG\Response(response=200, description="Merged mesh topology"),
 *     security={ {} }
 * )
 */
$app->get('/api/v1/Competitions/{competitionId}/MeshTopology', function (Request $request, Response $response) {
    $competitionId = $request->getAttribute('competitionId');
    $helper = $this->get('helper');

    $err = $helper->requireCompetitionViewAccess($response, $competitionId);
    if ($err) return $err;

    $topology = $helper->BuildCompetitionMeshTopology($competitionId);
    if (!isset($topology['rawNodes'])) $topology['rawNodes'] = [];
    if (!isset($topology['rawUpdateTime'])) $topology['rawUpdateTime'] = null;
    $topology['perDeviceRawTopology'] = $helper->GetAllRawMeshSnapshotsForCompetition($competitionId);
    $response->getBody()->write(json_encode($topology));
    return $response;
})->setName("getCompetitionMeshTopology");

/**
 * @SWG\Patch(
 *     path="/api/v1/Controls/{controlId}/MapPosition",
 *     description="Update a control's position on the map. Requires competition edit access.",
 *     operationId="patchControlMapPosition",
 *     @SWG\Parameter(
 *         description="ID of the Control",
 *         format="int64", in="path", name="controlId", required=true, type="integer"
 *     ),
 *     @SWG\Parameter(
 *         name="body", in="body", required=true,
 *         @SWG\Schema(
 *             required={"mapX", "mapY"},
 *             @SWG\Property(property="mapX", type="number"),
 *             @SWG\Property(property="mapY", type="number")
 *         ),
 *     ),
 *     @SWG\Response(response=200, description="Position saved"),
 *     security={ {} }
 * )
 */
$app->patch('/api/v1/Controls/{controlId}/MapPosition', function (Request $request, Response $response) {
    $controlId = $request->getAttribute('controlId');
    $objectArray = json_decode($request->getBody(), true);

    $controlCls = Control::class;
    $control = $this->get('helper')->Get($controlCls, $controlCls::$tableName, $controlId);
    if (!$control) {
        return $response->withStatus(404);
    }

    $err = $this->get('helper')->requireCompetitionEditAccess($response, $control->competitionId);
    if ($err) return $err;

    $updateData = ['mapX' => $objectArray['mapX'], 'mapY' => $objectArray['mapY']];
    $this->get('helper')->Update($controlCls, $updateData, $controlCls::$tableName, $controlId);

    $res = new CommandResponse();
    $res->code = 0;
    $res->message = "Position saved";
    $response->getBody()->write(json_encode($res));
    return $response;
})->setName("patchControlMapPosition");

/**
 * @SWG\Get(
 *     path="/api/v1/Competitions/{competitionId}/Map",
 *     description="Get map metadata for a competition",
 *     operationId="getCompetitionMap",
 *     @SWG\Parameter(
 *         description="ID of the Competition",
 *         format="int64", in="path", name="competitionId", required=true, type="integer"
 *     ),
 *     @SWG\Response(response=200, description="Map metadata"),
 *     security={ {"api_key": {}} }
 * )
 */
$app->get('/api/v1/Competitions/{competitionId}/Map', function (Request $request, Response $response) {
    $competitionId = $request->getAttribute('competitionId');
    $cls = CompetitionMap::class;
    $sql = "SELECT * FROM {$cls::$tableName} WHERE competitionId = :competitionId";
    $map = $this->get('helper')->GetBySql($cls, $sql, ['competitionId' => $competitionId]);

    if (!$map) {
        $res = new \stdClass();
        $res->exists = false;
        $response->getBody()->write(json_encode($res));
        return $response;
    }

    $res = new \stdClass();
    $res->exists = !empty($map->storedFileName);
    $res->id = $map->id;
    $res->competitionId = $map->competitionId;
    $res->originalFileName = $map->originalFileName;
    $res->fileType = $map->fileType;
    $res->defaultZoom = $map->defaultZoom;
    $res->defaultCenterX = $map->defaultCenterX;
    $res->defaultCenterY = $map->defaultCenterY;
    $res->mapScale = $map->mapScale;
    $res->mapScaleRatio = $map->mapScaleRatio;
    $res->georefP1X = $map->georefP1X;
    $res->georefP1Y = $map->georefP1Y;
    $res->georefP1Lat = $map->georefP1Lat;
    $res->georefP1Lng = $map->georefP1Lng;
    $res->georefP2X = $map->georefP2X;
    $res->georefP2Y = $map->georefP2Y;
    $res->georefP2Lat = $map->georefP2Lat;
    $res->georefP2Lng = $map->georefP2Lng;
    $res->terrain3dP1Lat = $map->terrain3dP1Lat;
    $res->terrain3dP1Lng = $map->terrain3dP1Lng;
    $res->terrain3dP2Lat = $map->terrain3dP2Lat;
    $res->terrain3dP2Lng = $map->terrain3dP2Lng;
    $res->terrain3dGridSize = $map->terrain3dGridSize;
    $res->terrain3dOrbitTheta = $map->terrain3dOrbitTheta;
    $res->terrain3dOrbitPhi = $map->terrain3dOrbitPhi;
    $res->terrain3dOrbitDist = $map->terrain3dOrbitDist;
    $res->terrain3dOrbitTargetX = $map->terrain3dOrbitTargetX;
    $res->terrain3dOrbitTargetY = $map->terrain3dOrbitTargetY;
    $res->terrain3dOrbitTargetZ = $map->terrain3dOrbitTargetZ;
    $res->satLat = $map->satLat;
    $res->satLng = $map->satLng;
    $res->satZoom = $map->satZoom;
    $response->getBody()->write(json_encode($res));
    return $response;
})->setName("getCompetitionMap");

/**
 * @SWG\Get(
 *     path="/api/v1/Competitions/{competitionId}/Map/file",
 *     description="Get the map image file for a competition. Requires competition edit access.",
 *     operationId="getCompetitionMapFile",
 *     @SWG\Parameter(
 *         description="ID of the Competition",
 *         format="int64", in="path", name="competitionId", required=true, type="integer"
 *     ),
 *     @SWG\Response(response=200, description="Map image file"),
 *     security={ {} }
 * )
 */
$app->get('/api/v1/Competitions/{competitionId}/Map/file', function (Request $request, Response $response) {
    $competitionId = $request->getAttribute('competitionId');

    $err = $this->get('helper')->requireCompetitionViewAccess($response, $competitionId);
    if ($err) return $err;

    $cls = CompetitionMap::class;
    $sql = "SELECT * FROM {$cls::$tableName} WHERE competitionId = :competitionId";
    $map = $this->get('helper')->GetBySql($cls, $sql, ['competitionId' => $competitionId]);

    if (!$map || !$map->storedFileName) {
        return $response->withStatus(404);
    }

    $targetDir = $this->get('config')['upload']['map_upload_directory'];
    $filePath = $targetDir . $map->storedFileName;

    if (!file_exists($filePath)) {
        return $response->withStatus(404);
    }

    $response->getBody()->write(file_get_contents($filePath));
    $contentType = 'image/png';
    if ($map->fileType === 'jpeg' || $map->fileType === 'jpg') {
        $contentType = 'image/jpeg';
    }
    return $response->withHeader('Content-Type', $contentType)
                    ->withHeader('Cache-Control', 'public, max-age=86400');
})->setName("getCompetitionMapFile");

/**
 * @SWG\Post(
 *     path="/api/v1/Competitions/{competitionId}/Map",
 *     description="Upload a map file. Requires competition edit access.",
 *     operationId="postCompetitionMap",
 *     @SWG\Parameter(
 *         description="ID of the Competition",
 *         format="int64", in="path", name="competitionId", required=true, type="integer"
 *     ),
 *     @SWG\Response(response=200, description="Map uploaded"),
 *     security={ {} }
 * )
 */
$app->post('/api/v1/Competitions/{competitionId}/Map', function (Request $request, Response $response) {
    $competitionId = $request->getAttribute('competitionId');

    $err = $this->get('helper')->requireCompetitionEditAccess($response, $competitionId);
    if ($err) return $err;

    $files = $request->getUploadedFiles();
    if (empty($files['mapfile'])) {
        $res = new CommandResponse();
        $res->code = 1;
        $res->message = "No file uploaded";
        $response->getBody()->write(json_encode($res));
        return $response->withStatus(400);
    }

    $uploadedFile = $files['mapfile'];
    if ($uploadedFile->getError() !== UPLOAD_ERR_OK) {
        $res = new CommandResponse();
        $res->code = 2;
        $res->message = "Upload error";
        $response->getBody()->write(json_encode($res));
        return $response->withStatus(400);
    }

    $originalName = $uploadedFile->getClientFilename();
    $ext = strtolower(pathinfo($originalName, PATHINFO_EXTENSION));
    $allowedExts = ['png'];
    if (!in_array($ext, $allowedExts)) {
        $res = new CommandResponse();
        $res->code = 3;
        $res->message = "Unsupported file type. Allowed: PNG";
        $response->getBody()->write(json_encode($res));
        return $response->withStatus(400);
    }

    $targetDir = $this->get('config')['upload']['map_upload_directory'];
    if (!is_dir($targetDir)) {
        mkdir($targetDir, 0755, true);
    }

    $uuid = sprintf('%04x%04x-%04x-%04x-%04x-%04x%04x%04x',
        mt_rand(0, 0xffff), mt_rand(0, 0xffff), mt_rand(0, 0xffff),
        mt_rand(0, 0x0fff) | 0x4000, mt_rand(0, 0x3fff) | 0x8000,
        mt_rand(0, 0xffff), mt_rand(0, 0xffff), mt_rand(0, 0xffff)
    );
    $storedName = $uuid . '.' . $ext;
    $uploadedFile->moveTo($targetDir . $storedName);

    // Delete old map if exists
    $mapCls = CompetitionMap::class;
    $oldSql = "SELECT * FROM {$mapCls::$tableName} WHERE competitionId = :competitionId";
    $oldMap = $this->get('helper')->GetBySql($mapCls, $oldSql, ['competitionId' => $competitionId]);
    if ($oldMap) {
        $oldPath = $targetDir . $oldMap->storedFileName;
        if (file_exists($oldPath)) {
            unlink($oldPath);
        }
        $this->get('helper')->Delete($oldMap->id, $mapCls::$tableName);
    }

    // Insert new map record
    $objectArray = [
        'competitionId' => $competitionId,
        'originalFileName' => $originalName,
        'storedFileName' => $storedName,
        'fileType' => $ext
    ];
    $id = $this->get('helper')->Insert($mapCls, $objectArray, $mapCls::$tableName);

    $res = new CommandResponse();
    $res->code = 0;
    $res->message = "Map uploaded";
    $response->getBody()->write(json_encode($res));
    return $response;
})->setName("postCompetitionMap");

/**
 * @SWG\Patch(
 *     path="/api/v1/Competitions/{competitionId}/Map",
 *     description="Save default view state and calibration (zoom, center, mapScale, mapScaleRatio). Requires competition edit access.",
 *     operationId="patchCompetitionMap",
 *     @SWG\Parameter(
 *         description="ID of the Competition",
 *         format="int64", in="path", name="competitionId", required=true, type="integer"
 *     ),
 *     @SWG\Parameter(
 *         name="body", in="body", required=true,
 *         @SWG\Schema(ref="#/definitions/CompetitionMapViewState"),
 *     ),
 *     @SWG\Response(response=200, description="View state saved"),
 *     security={ {} }
 * )
 */
$app->patch('/api/v1/Competitions/{competitionId}/Map', function (Request $request, Response $response) {
    $competitionId = $request->getAttribute('competitionId');
    $objectArray = json_decode($request->getBody(), true);

    $err = $this->get('helper')->requireCompetitionEditAccess($response, $competitionId);
    if ($err) return $err;

    $mapCls = CompetitionMap::class;
    $oldSql = "SELECT * FROM {$mapCls::$tableName} WHERE competitionId = :competitionId";
    $map = $this->get('helper')->GetBySql($mapCls, $oldSql, ['competitionId' => $competitionId]);

    $updateData = [];
    if (isset($objectArray['zoom'])) $updateData['defaultZoom'] = $objectArray['zoom'];
    if (isset($objectArray['centerX'])) $updateData['defaultCenterX'] = $objectArray['centerX'];
    if (isset($objectArray['centerY'])) $updateData['defaultCenterY'] = $objectArray['centerY'];
    if (isset($objectArray['mapScale'])) $updateData['mapScale'] = $objectArray['mapScale'];
    if (isset($objectArray['mapScaleRatio'])) $updateData['mapScaleRatio'] = $objectArray['mapScaleRatio'];
    if (isset($objectArray['georefP1X'])) $updateData['georefP1X'] = $objectArray['georefP1X'];
    if (isset($objectArray['georefP1Y'])) $updateData['georefP1Y'] = $objectArray['georefP1Y'];
    if (isset($objectArray['georefP1Lat'])) $updateData['georefP1Lat'] = $objectArray['georefP1Lat'];
    if (isset($objectArray['georefP1Lng'])) $updateData['georefP1Lng'] = $objectArray['georefP1Lng'];
    if (isset($objectArray['georefP2X'])) $updateData['georefP2X'] = $objectArray['georefP2X'];
    if (isset($objectArray['georefP2Y'])) $updateData['georefP2Y'] = $objectArray['georefP2Y'];
    if (isset($objectArray['georefP2Lat'])) $updateData['georefP2Lat'] = $objectArray['georefP2Lat'];
    if (isset($objectArray['georefP2Lng'])) $updateData['georefP2Lng'] = $objectArray['georefP2Lng'];
    if (isset($objectArray['terrain3dP1Lat'])) $updateData['terrain3dP1Lat'] = $objectArray['terrain3dP1Lat'];
    if (isset($objectArray['terrain3dP1Lng'])) $updateData['terrain3dP1Lng'] = $objectArray['terrain3dP1Lng'];
    if (isset($objectArray['terrain3dP2Lat'])) $updateData['terrain3dP2Lat'] = $objectArray['terrain3dP2Lat'];
    if (isset($objectArray['terrain3dP2Lng'])) $updateData['terrain3dP2Lng'] = $objectArray['terrain3dP2Lng'];
    if (isset($objectArray['terrain3dGridSize'])) $updateData['terrain3dGridSize'] = $objectArray['terrain3dGridSize'];
    if (isset($objectArray['terrain3dOrbitTheta'])) $updateData['terrain3dOrbitTheta'] = $objectArray['terrain3dOrbitTheta'];
    if (isset($objectArray['terrain3dOrbitPhi'])) $updateData['terrain3dOrbitPhi'] = $objectArray['terrain3dOrbitPhi'];
    if (isset($objectArray['terrain3dOrbitDist'])) $updateData['terrain3dOrbitDist'] = $objectArray['terrain3dOrbitDist'];
    if (isset($objectArray['terrain3dOrbitTargetX'])) $updateData['terrain3dOrbitTargetX'] = $objectArray['terrain3dOrbitTargetX'];
    if (isset($objectArray['terrain3dOrbitTargetY'])) $updateData['terrain3dOrbitTargetY'] = $objectArray['terrain3dOrbitTargetY'];
    if (isset($objectArray['terrain3dOrbitTargetZ'])) $updateData['terrain3dOrbitTargetZ'] = $objectArray['terrain3dOrbitTargetZ'];
    if (isset($objectArray['satLat'])) $updateData['satLat'] = $objectArray['satLat'];
    if (isset($objectArray['satLng'])) $updateData['satLng'] = $objectArray['satLng'];
    if (isset($objectArray['satZoom'])) $updateData['satZoom'] = $objectArray['satZoom'];

    if (!$map) {
        // No map record exists yet — create one (satellite-only / no file uploaded yet)
        $updateData['competitionId'] = $competitionId;
        $this->get('helper')->Insert($mapCls, $updateData, $mapCls::$tableName);
    } else {
        $this->get('helper')->Update($mapCls, $updateData, $mapCls::$tableName, $map->id);
    }

    $res = new CommandResponse();
    $res->code = 0;
    $res->message = "View state saved";
    $response->getBody()->write(json_encode($res));
    return $response;
})->setName("patchCompetitionMap");

/**
 * @SWG\Delete(
 *     path="/api/v1/Competitions/{competitionId}/Map",
 *     description="Delete a competition map. Requires competition edit access.",
 *     operationId="deleteCompetitionMap",
 *     @SWG\Parameter(
 *         description="ID of the Competition",
 *         format="int64", in="path", name="competitionId", required=true, type="integer"
 *     ),
 *     @SWG\Response(response=204, description="deleted"),
 *     security={ {} }
 * )
 */
$app->delete('/api/v1/Competitions/{competitionId}/Map', function (Request $request, Response $response) {
    $competitionId = $request->getAttribute('competitionId');

    $err = $this->get('helper')->requireCompetitionEditAccess($response, $competitionId);
    if ($err) return $err;

    $mapCls = CompetitionMap::class;
    $oldSql = "SELECT * FROM {$mapCls::$tableName} WHERE competitionId = :competitionId";
    $map = $this->get('helper')->GetBySql($mapCls, $oldSql, ['competitionId' => $competitionId]);
    if ($map) {
        $targetDir = $this->get('config')['upload']['map_upload_directory'];
        $filePath = $targetDir . $map->storedFileName;
        if (file_exists($filePath)) {
            unlink($filePath);
        }
        $this->get('helper')->Delete($map->id, $mapCls::$tableName);
    }

    return $response->withStatus(204);
})->setName("deleteCompetitionMap");
# Competitions
/**
 * @SWG\Get(
 *     path="/api/v1/Competitions?sort={sort}&limit={limit}",
 *     description="Returns all Competitions",
 *     operationId="getCompetitions",
 *     produces={"application/json"},
 *     @SWG\Parameter(
 *         description="columns to sort on",
 *         in="path",
 *         name="sort",
 *         required=false,
 *         type="string"
 *     ),
 *     @SWG\Parameter(
 *         description="limit number of results returned",
 *         in="path",
 *         name="limit",
 *         required=false,
 *         format="int64",
 *         type="integer"
 *     ),
 *     @SWG\Response(
 *         response=200,
 *         description="Competitions response",
 *         @SWG\Schema(
 *             type="array",
 *             @SWG\Items(ref="#/definitions/Competition")
 *         ),
 *     ),
 *     @SWG\Response(
 *         response="default",
 *         description="unexpected error",
 *         @SWG\Schema(
 *             ref="#/definitions/ErrorModel"
 *         )
 *     ),
 *     security={
 *       {"api_key": {}}
 *     }
 * )
 */
$app->get('/api/v1/Competitions', function ($request, $response) use ($app) {
    $cls = Competition::class;
    $response->getBody()->write(json_encode($this->get('helper')->GetAll($cls, $cls::$tableName, $request)));
    return $response;
})->setName("getCompetitions");

/**
 * @SWG\Get(
 *     path="/api/v1/Competitions/{competitionId}",
 *     description="Gets a Competition",
 *     operationId="getCompetition",
 *     produces={"application/json"},
 *     @SWG\Parameter(
 *         description="ID of the Competition",
 *         format="int64",
 *         in="path",
 *         name="competitionId",
 *         required=true,
 *         type="integer"
 *     ),
 *     @SWG\Response(
 *         response=200,
 *         description="Competition response",
 *         @SWG\Schema(
 *             ref="#/definitions/Competition"
 *         ),
 *     ),
 *     @SWG\Response(
 *         response="default",
 *         description="unexpected error",
 *         @SWG\Schema(
 *             ref="#/definitions/ErrorModel"
 *         )
 *     ),
 *     security={
 *       {"api_key": {}}
 *     }
 * )
 */
$app->get('/api/v1/Competitions/{competitionId}', function (Request $request, Response $response) {
    $cls = Competition::class;
    $id = $request->getAttribute('competitionId');
    $Competition = $this->get('helper')->Get($cls, $cls::$tableName, $id);
    if ($Competition == false) 
    {
        return $response->withStatus(404);
    }
    $response->getBody()->write(json_encode($Competition));
    return $response;
})->setName("getCompetition");


/**
 * @SWG\Post(
 *     path="/api/v1/Competitions",
 *     description="Adds a new Competition",
 *     operationId="postCompetition",
 *     @SWG\Parameter(
 *         name="Competition",
 *         in="body",
 *         description="Competition to add to the store",
 *         required=true,
 *         @SWG\Schema(ref="#/definitions/NewCompetition"),
 *     ),
 *     produces={"application/json"},
 *     @SWG\Response(
 *         response=200,
 *         description="Competition response",
 *         @SWG\Schema(
 *             ref="#/definitions/Competition"
 *         ),
 *     ),
 *     @SWG\Response(
 *         response="default",
 *         description="unexpected error",
 *         @SWG\Schema(
 *             ref="#/definitions/ErrorModel"
 *         )
 *     ),
 *     security={
 *       {"api_key": {}}
 *     }
 * )
 */
$app->post('/api/v1/Competitions', function (Request $request, Response $response) {
    $cls = Competition::class;
    $objectArray = json_decode($request->getBody(), true);
    
    $objectArrayForSelect = [];
    if (array_key_exists("id", $objectArray)) {
        $objectArrayForSelect['id'] = $objectArray['id'];
        // Verify the current user is the creator or admin
        $existing = $this->get('helper')->GetBySql($cls, "SELECT * FROM {$cls::$tableName} WHERE id = :id", $objectArrayForSelect);
        if ($existing && $existing->createdByUserId != $_SESSION['userId'] && empty($_SESSION['userIsAdmin'])) {
            return $response->withStatus(403);
        }
    } else {
        $objectArrayForSelect['id'] = -1;
        // Set the creator
        $objectArray['createdByUserId'] = $_SESSION['userId'];
    }
    $id = $this->get('helper')->InsertOrUpdate($cls, $objectArray, $cls::$tableName, "SELECT * FROM {$cls::$tableName} WHERE id = :id", $objectArrayForSelect);
  
    $routeContext = RouteContext::fromRequest($request);
    $routeParser = $routeContext->getRouteParser();
    $url = $routeParser->relativeUrlFor('getCompetition', ['competitionId' => $id]);
    return $response->withStatus(303)->withHeader('Location', $url);
})->setName("postCompetition");


/**
 * @SWG\Delete(
 *     path="/api/v1/Competitions/{competitionId}",
 *     description="Delete a Competitions",
 *     operationId="deleteCompetition",
 *     @SWG\Parameter(
 *         description="ID of the Competition",
 *         format="int64",
 *         in="path",
 *         name="competitionId",
 *         required=true,
 *         type="integer"
 *     ),
 *     @SWG\Response(
 *         response=204,
 *         description="deleted",
 *     ),
 *     @SWG\Response(
 *         response="default",
 *         description="unexpected error",
 *         @SWG\Schema(
 *             ref="#/definitions/ErrorModel"
 *         )
 *     ),
 *     security={
 *       {"api_key": {}}
 *     }
 * )
 */
$app->delete('/api/v1/Competitions/{competitionId}', function (Request $request, Response $response) {
    $id = $request->getAttribute('competitionId');
    $cls = Competition::class;
    // Verify the current user is the creator or admin
    $competition = $this->get('helper')->Get($cls, $cls::$tableName, $id);
    if ($competition && $competition->createdByUserId != $_SESSION['userId'] && empty($_SESSION['userIsAdmin'])) {
        return $response->withStatus(403);
    }
    $this->get('helper')->Delete($id, $cls::$tableName);
    return $response->withStatus(204);
})->setName("deleteCompetition");


# CONTROLS
/**
 * @SWG\Get(
 *     path="/api/v1/Controls?competitionId={competitionId}&sort={sort}&limit={limit}",
 *     description="Returns Controls for a competition (requires edit access) or all controls (admin only)",
 *     operationId="getControls",
 *     produces={"application/json"},
 *     @SWG\Parameter(
 *         description="Filter by competitionId (requires edit access to that competition)",
 *         in="path",
 *         name="competitionId",
 *         required=false,
 *         type="string"
 *     ),
 *     @SWG\Response(
 *         response=200,
 *         description="Controls response",
 *         @SWG\Schema(
 *             type="array",
 *             @SWG\Items(ref="#/definitions/Control")
 *         ),
 *     ),
 *     security={
 *       {}
 *     }
 * )
 */
$app->get('/api/v1/Controls', function ($request, $response) use ($app) {
    $cls = Control::class;
    $queryParams = $request->getQueryParams();
    $competitionId = $queryParams['competitionId'] ?? '';
    $sort = $this->get('helper')->getSort($cls, $request);
    $limit = $this->get('helper')->getLimit($request);
    if (trim($competitionId) != '' && ctype_digit($competitionId)) {
        $err = $this->get('helper')->requireCompetitionViewAccess($response, $competitionId);
        if ($err) return $err;
        $sql = "SELECT * FROM {$cls::$tableName} WHERE competitionId = :competitionId " . $sort . " " . $limit;
        $response->getBody()->write(json_encode($this->get('helper')->GetAllBySql($cls, $sql, ['competitionId'=>$competitionId])));
    } else {
        // No competitionId filter: admin only
        if (empty($_SESSION['userIsAdmin'])) {
            return $response->withStatus(403);
        }
        $response->getBody()->write(json_encode($this->get('helper')->GetAll($cls, $cls::$tableName, $request)));
    }
    return $response;
})->setName("getControls");

/**
 * @SWG\Get(
 *     path="/api/v1/Controls/{controlId}",
 *     description="Gets a Control. Requires edit access to the control's competition.",
 *     operationId="getControl",
 *     produces={"application/json"},
 *     @SWG\Parameter(
 *         description="ID of the Control",
 *         format="int64",
 *         in="path",
 *         name="controlId",
 *         required=true,
 *         type="integer"
 *     ),
 *     @SWG\Response(
 *         response=200,
 *         description="Control response",
 *         @SWG\Schema(ref="#/definitions/Control")
 *     ),
 *     security={
 *       {}
 *     }
 * )
 */
$app->get('/api/v1/Controls/{controlId}', function (Request $request, Response $response) {
    $cls = Control::class;
    $id = $request->getAttribute('controlId');
    $control = $this->get('helper')->Get($cls, $cls::$tableName, $id);
    if ($control == false) {
        return $response->withStatus(404);
    }

    $err = $this->get('helper')->requireCompetitionViewAccess($response, $control->competitionId);
    if ($err) return $err;

    $response->getBody()->write(json_encode($control));
    return $response;
})->setName("getControl");

/**
 * @SWG\Post(
 *     path="/api/v1/Controls",
 *     description="Adds or updates a Control. Requires competition access.",
 *     operationId="postControl",
 *     produces={"application/json"},
 *     @SWG\Parameter(
 *         name="control",
 *         in="body",
 *         description="Control to add/update",
 *         required=true,
 *         @SWG\Schema(ref="#/definitions/NewControl"),
 *     ),
 *     @SWG\Response(
 *         response=200,
 *         description="Control response",
 *         @SWG\Schema(ref="#/definitions/Control")
 *     ),
 *     security={
 *       {}
 *     }
 * )
 */
$app->post('/api/v1/Controls', function (Request $request, Response $response) {
    $cls = Control::class;
    $objectArray = json_decode($request->getBody(), true);

    $competitionId = $objectArray['competitionId'];
    $err = $this->get('helper')->requireCompetitionEditAccess($response, $competitionId);
    if ($err) return $err;

    // Check uniqueness of controlNumber+controlType within competition
    if (!array_key_exists("id", $objectArray) || $objectArray['id'] == null) {
        $checkType = isset($objectArray['controlType']) ? $objectArray['controlType'] : 'Control';
        $checkSql = "SELECT * FROM {$cls::$tableName} WHERE competitionId = :competitionId AND controlType = :controlType AND controlNumber = :controlNumber";
        $existing = $this->get('helper')->GetBySql($cls, $checkSql, [
            'competitionId' => $competitionId,
            'controlType' => $checkType,
            'controlNumber' => $objectArray['controlNumber']
        ]);
        if ($existing) {
            $res = new CommandResponse();
            $res->code = 1;
            $res->message = "Control number " . $objectArray['controlNumber'] . " already exists in this competition";
            $response->getBody()->write(json_encode($res));
            return $response->withStatus(400);
        }
    }

    $objectArrayForSelect = [];
    if (array_key_exists("id", $objectArray) && $objectArray['id'] != null) {
        $objectArrayForSelect['id'] = $objectArray['id'];
    } else {
        $objectArrayForSelect['id'] = -1;
    }
    $id = $this->get('helper')->InsertOrUpdate($cls, $objectArray, $cls::$tableName, "SELECT * FROM {$cls::$tableName} WHERE id = :id", $objectArrayForSelect);

    $routeContext = RouteContext::fromRequest($request);
    $routeParser = $routeContext->getRouteParser();
    $url = $routeParser->relativeUrlFor('getControl', ['controlId' => $id]);
    return $response->withStatus(303)->withHeader('Location', $url);
})->setName("postControl");

/**
 * @SWG\Delete(
 *     path="/api/v1/Controls/{controlId}",
 *     description="Delete a Control",
 *     operationId="deleteControl",
 *     @SWG\Parameter(
 *         description="ID of the Control",
 *         format="int64",
 *         in="path",
 *         name="controlId",
 *         required=true,
 *         type="integer"
 *     ),
 *     @SWG\Response(response=204, description="deleted"),
 *     security={
 *       {}
 *     }
 * )
 */
$app->delete('/api/v1/Controls/{controlId}', function (Request $request, Response $response) {
    $id = $request->getAttribute('controlId');
    $cls = Control::class;
    $control = $this->get('helper')->Get($cls, $cls::$tableName, $id);
    if (!$control) {
        return $response->withStatus(404);
    }
    $err = $this->get('helper')->requireCompetitionEditAccess($response, $control->competitionId);
    if ($err) return $err;
    $this->get('helper')->Delete($id, $cls::$tableName);
    return $response->withStatus(204);
})->setName("deleteControl");


# DEVICE CONTROL ASSIGNMENT
/**
 * @SWG\Post(
 *     path="/api/v1/Devices/{BTAddress}/SetControl",
 *     description="Set the controlId for a device",
 *     operationId="postDeviceSetControl",
 *     produces={"application/json"},
 *     @SWG\Parameter(
 *         name="body",
 *         in="body",
 *         description="Control assignment object",
 *         required=true,
 *         @SWG\Schema(
 *             required={"controlId"},
 *             @SWG\Property(property="controlId", type="integer")
 *         ),
 *     ),
 *     @SWG\Parameter(
 *         description="BT Address of device to update",
 *         in="path",
 *         name="BTAddress",
 *         required=true,
 *         type="string"
 *     ),
 *     @SWG\Response(response=200, description="device response"),
 *     security={
 *       {}
 *     }
 * )
 */
$app->post('/api/v1/Devices/{BTAddress}/SetControl', function (Request $request, Response $response) {
    $objectArray = json_decode($request->getBody(), true);
    $BTAddress = $request->getAttribute('BTAddress');
    $cls = Device::class;

    if (!isset($_SESSION['userId'])) {
        return $response->withStatus(401);
    }

    $err = $this->get('helper')->requireDeviceAccess($response, $BTAddress);
    if ($err) return $err;

    // Get the device to check its competition
    $device = $this->get('helper')->GetBySql($cls, "SELECT * FROM {$cls::$tableName} WHERE BTAddress = :BTAddress", ['BTAddress' => $BTAddress]);
    if (!$device) {
        return $response->withStatus(404);
    }

    $controlId = !empty($objectArray['controlId']) ? $objectArray['controlId'] : null;
    $controlType = !empty($objectArray['controlType']) ? $objectArray['controlType'] : null;
    $controlNumber = !empty($objectArray['controlNumber']) ? $objectArray['controlNumber'] : null;

    // Find-or-create control for Repeater/Receiver
    if ($controlType && $controlNumber && in_array($controlType, ['Repeater', 'Receiver'])) {
        $controlCls = Control::class;
        $sql = "SELECT * FROM {$controlCls::$tableName} WHERE competitionId = :competitionId AND controlType = :controlType AND controlNumber = :controlNumber";
        $control = $this->get('helper')->GetBySql($controlCls, $sql, [
            'competitionId' => $device->competitionId,
            'controlType' => $controlType,
            'controlNumber' => $controlNumber
        ]);
        if ($control) {
            $controlId = $control->id;
        } else {
            // Auto-create the Repeater/Receiver control; if old unique index still present, catch and re-query
            try {
                $insertData = [
                    'competitionId' => $device->competitionId,
                    'controlNumber' => $controlNumber,
                    'controlType' => $controlType,
                    'name' => $controlType . ' ' . $controlNumber
                ];
                $controlId = $this->get('helper')->Insert($controlCls, $insertData, $controlCls::$tableName);
            } catch (\PDOException $e) {
                // Duplicate key — control was created by another request or old index prevents insert
                $control = $this->get('helper')->GetBySql($controlCls, $sql, [
                    'competitionId' => $device->competitionId,
                    'controlType' => $controlType,
                    'controlNumber' => $controlNumber
                ]);
                if ($control) $controlId = $control->id;
            }
        }
    }

    // Verify regular control if controlId was given directly
    if ($controlId !== null && !$controlType) {
        $controlCls = Control::class;
        $control = $this->get('helper')->Get($controlCls, $controlCls::$tableName, $controlId);
        if (!$control || $control->competitionId != $device->competitionId) {
            $res = new CommandResponse();
            $res->code = 1;
            $res->message = "Control does not belong to the device's competition";
            $response->getBody()->write(json_encode($res));
            return $response->withStatus(400);
        }
    }

    $updateObjectArray = [];
    $updateObjectArray['BTAddress'] = $BTAddress;
    if ($controlId !== null) {
        $sql = "UPDATE {$cls::$tableName} SET `controlId` = :controlId, `updateTime` = NOW() WHERE BTAddress = :BTAddress";
        $updateObjectArray['controlId'] = $controlId;
    } else {
        $sql = "UPDATE {$cls::$tableName} SET `controlId` = NULL, `updateTime` = NOW() WHERE BTAddress = :BTAddress";
    }
    $this->get('helper')->RunSql($sql, $updateObjectArray);

    $routeContext = RouteContext::fromRequest($request);
    $routeParser = $routeContext->getRouteParser();
    $btAddressUrl = str_replace(':','%3A', $BTAddress);
    $url = $routeParser->relativeUrlFor('getDevice', ['BTAddress' => $btAddressUrl]);
    return $response->withStatus(303)->withHeader('Location', $url);
})->setName("postDeviceSetControl");


# COMPETITION ACCESS
/**
 * @SWG\Get(
 *     path="/api/v1/CompetitionAccess",
 *     description="Returns competition access entries for competitions the current user created or has access to. Admins see all.",
 *     operationId="getCompetitionAccesses",
 *     produces={"application/json"},
 *     @SWG\Response(
 *         response=200,
 *         description="competition access response",
 *         @SWG\Schema(
 *             type="array",
 *             @SWG\Items(ref="#/definitions/CompetitionAccess")
 *         ),
 *     ),
 *     security={
 *       {}
 *     }
 * )
 */
$app->get('/api/v1/CompetitionAccess', function (Request $request, Response $response) {
    $currentUserId = $_SESSION['userId'];
    $isAdmin = !empty($_SESSION['userIsAdmin']);

    try {
        $compAccessCls = CompetitionAccess::class;
        $selectFields = "SELECT ca.id, ca.competitionId, ca.UserId, u.email AS UserEmail, ca.GrantedAt, ca.GrantedByUserId, ca.accessRole, ca.updateTime, ca.createdTime,
                       c.name AS CompetitionName
                FROM {$compAccessCls::$tableName} ca
                JOIN Users u ON ca.UserId = u.id
                JOIN Competitions c ON ca.competitionId = c.id";

        if ($isAdmin) {
            $sql = "$selectFields ORDER BY ca.competitionId, ca.UserId";
            $entries = $this->get('helper')->GetAllBySql($compAccessCls, $sql, []);
        } else {
            // Show entries where user is creator (to manage grants) OR is the grant recipient
            $sql = "$selectFields WHERE ca.competitionId IN (
                    SELECT id FROM Competitions WHERE createdByUserId = :CurrentUserId
                ) OR ca.UserId = :CurrentUserId2
                ORDER BY ca.competitionId, ca.UserId";
            $entries = $this->get('helper')->GetAllBySql($compAccessCls, $sql, [
                'CurrentUserId' => $currentUserId,
                'CurrentUserId2' => $currentUserId
            ]);
        }
    } catch (\PDOException $e) {
        // Table may not exist yet; return empty array
        $entries = [];
    }

    $response->getBody()->write(json_encode($entries));
    return $response;
})->setName("getCompetitionAccesses");

/**
 * @SWG\Get(
 *     path="/api/v1/Competitions/{competitionId}/access",
 *     description="Get current user's access level for a competition",
 *     operationId="getCompetitionAccessLevel",
 *     @SWG\Parameter(
 *         description="ID of the Competition",
 *         format="int64", in="path", name="competitionId", required=true, type="integer"
 *     ),
 *     @SWG\Response(response=200, description="Access level info"),
 *     security={ {} }
 * )
 */
$app->get('/api/v1/Competitions/{competitionId}/access', function (Request $request, Response $response) {
    $competitionId = $request->getAttribute('competitionId');
    $res = new \stdClass();
    $res->isLoggedIn = !empty($_SESSION['userId']);
    $res->isAdmin = !empty($_SESSION['userIsAdmin']);
    $res->hasViewAccess = false;
    $res->hasEditAccess = false;
    $res->isCreator = false;

    if (!$res->isLoggedIn) {
        $response->getBody()->write(json_encode($res));
        return $response;
    }

    // Check creator
    $compCls = Competition::class;
    $competition = $this->get('helper')->Get($compCls, $compCls::$tableName, $competitionId);
    if ($competition && $competition->createdByUserId == $_SESSION['userId']) {
        $res->isCreator = true;
        $res->hasViewAccess = true;
        $res->hasEditAccess = true;
        $response->getBody()->write(json_encode($res));
        return $response;
    }

    // Admin
    if (!empty($_SESSION['userIsAdmin'])) {
        $res->hasViewAccess = true;
        $res->hasEditAccess = true;
        $response->getBody()->write(json_encode($res));
        return $response;
    }

    // Check CompetitionAccesses
    try {
        $compAccessCls = CompetitionAccess::class;
        $sql = "SELECT accessRole FROM {$compAccessCls::$tableName} WHERE competitionId = :competitionId AND UserId = :UserId";
        $access = $this->get('helper')->GetBySql($compAccessCls, $sql, [
            'competitionId' => $competitionId,
            'UserId' => $_SESSION['userId']
        ]);
        if ($access) {
            $res->hasViewAccess = true;
            $res->hasEditAccess = ($access->accessRole === 'edit');
        }
    } catch (\PDOException $e) {}

    $response->getBody()->write(json_encode($res));
    return $response;
})->setName("getCompetitionAccessLevel");


/**
 * @SWG\Post(
 *     path="/api/v1/CompetitionAccess/grant",
 *     description="Grant competition access to a user. Only the competition creator can grant access.",
 *     operationId="postCompetitionAccessGrant",
 *     produces={"application/json"},
 *     @SWG\Parameter(
 *         name="body",
 *         in="body",
 *         description="Grant request",
 *         required=true,
 *         @SWG\Schema(ref="#/definitions/CompetitionAccessGrantRequest"),
 *     ),
 *     @SWG\Response(
 *         response=200,
 *         description="command response",
 *         @SWG\Schema(ref="#/definitions/CommandResponse")
 *     ),
 *     security={
 *       {}
 *     }
 * )
 */
$app->post('/api/v1/CompetitionAccess/grant', function (Request $request, Response $response) {
    $objectArray = json_decode($request->getBody(), true);

    if (!isset($objectArray['competitionId'], $objectArray['UserEmail'])) {
        $res = new CommandResponse();
        $res->code = 1;
        $res->message = "Missing required fields: competitionId, UserEmail";
        $response->getBody()->write(json_encode($res));
        return $response->withStatus(400);
    }

    // Verify the current user is the creator of the competition or admin
    $compCls = Competition::class;
    $competition = $this->get('helper')->Get($compCls, $compCls::$tableName, $objectArray['competitionId']);
    if (!$competition) {
        $res = new CommandResponse();
        $res->code = 2;
        $res->message = "Competition not found";
        $response->getBody()->write(json_encode($res));
        return $response->withStatus(404);
    }
    if ($competition->createdByUserId != $_SESSION['userId'] && empty($_SESSION['userIsAdmin'])) {
        return $response->withStatus(403);
    }

    // Find the user by email
    $userCls = User::class;
    $sql = "SELECT * FROM {$userCls::$tableName} WHERE Email = :Email";
    $user = $this->get('helper')->GetBySql($userCls, $sql, ['Email' => $objectArray['UserEmail']]);
    if ($user == null) {
        $res = new CommandResponse();
        $res->code = 3;
        $res->message = "User not found";
        $response->getBody()->write(json_encode($res));
        return $response->withStatus(404);
    }

    // Check if access already granted
    $compAccessCls = CompetitionAccess::class;
    $checkSql = "SELECT * FROM {$compAccessCls::$tableName} WHERE competitionId = :competitionId AND UserId = :UserId";
    $existing = $this->get('helper')->GetBySql($compAccessCls, $checkSql, [
        'competitionId' => $objectArray['competitionId'],
        'UserId' => $user->id
    ]);
    if ($existing) {
        $res = new CommandResponse();
        $res->code = 0;
        $res->message = "Access already granted";
        $response->getBody()->write(json_encode($res));
        return $response;
    }

    $role = $objectArray['accessRole'] ?? 'edit';
    if (!in_array($role, ['view', 'edit'])) $role = 'view';

    $insertSql = "INSERT INTO {$compAccessCls::$tableName} (competitionId, UserId, GrantedAt, GrantedByUserId, accessRole, createdTime) VALUES (:competitionId, :UserId, NOW(), :GrantedByUserId, :accessRole, NOW())";
    $this->get('helper')->RunSql($insertSql, [
        'competitionId' => $objectArray['competitionId'],
        'UserId' => $user->id,
        'GrantedByUserId' => $_SESSION['userId'],
        'accessRole' => $role
    ]);

    $res = new CommandResponse();
    $res->code = 0;
    $res->message = "Competition access granted";
    $response->getBody()->write(json_encode($res));
    return $response;
})->setName("postCompetitionAccessGrant");

/**
 * @SWG\Post(
 *     path="/api/v1/CompetitionAccess/revoke",
 *     description="Revoke competition access from a user. Only the competition creator can revoke access.",
 *     operationId="postCompetitionAccessRevoke",
 *     produces={"application/json"},
 *     @SWG\Parameter(
 *         name="body",
 *         in="body",
 *         description="Revoke request",
 *         required=true,
 *         @SWG\Schema(ref="#/definitions/CompetitionAccessRevokeRequest"),
 *     ),
 *     @SWG\Response(
 *         response=200,
 *         description="command response",
 *         @SWG\Schema(ref="#/definitions/CommandResponse")
 *     ),
 *     security={
 *       {}
 *     }
 * )
 */
$app->post('/api/v1/CompetitionAccess/revoke', function (Request $request, Response $response) {
    $objectArray = json_decode($request->getBody(), true);

    if (!isset($objectArray['competitionId'], $objectArray['UserId'])) {
        $res = new CommandResponse();
        $res->code = 1;
        $res->message = "Missing required fields: competitionId, UserId";
        $response->getBody()->write(json_encode($res));
        return $response->withStatus(400);
    }

    // Verify the current user is the creator of the competition or admin
    $compCls = Competition::class;
    $competition = $this->get('helper')->Get($compCls, $compCls::$tableName, $objectArray['competitionId']);
    if (!$competition) {
        $res = new CommandResponse();
        $res->code = 2;
        $res->message = "Competition not found";
        $response->getBody()->write(json_encode($res));
        return $response->withStatus(404);
    }
    if ($competition->createdByUserId != $_SESSION['userId'] && empty($_SESSION['userIsAdmin'])) {
        return $response->withStatus(403);
    }

    $compAccessCls = CompetitionAccess::class;
    $deleteSql = "DELETE FROM {$compAccessCls::$tableName} WHERE competitionId = :competitionId AND UserId = :UserId";
    $this->get('helper')->RunSql($deleteSql, [
        'competitionId' => $objectArray['competitionId'],
        'UserId' => $objectArray['UserId']
    ]);

    $res = new CommandResponse();
    $res->code = 0;
    $res->message = "Competition access revoked";
    $response->getBody()->write(json_encode($res));
    return $response;
})->setName("postCompetitionAccessRevoke");




function GUID()
{
    if (function_exists('com_create_guid') === true)
    {
        return trim(com_create_guid(), '{}');
    }

    return sprintf('%04X%04X-%04X-%04X-%04X-%04X%04X%04X', mt_rand(0, 65535), mt_rand(0, 65535), mt_rand(0, 65535), mt_rand(16384, 20479), mt_rand(32768, 49151), mt_rand(0, 65535), mt_rand(0, 65535), mt_rand(0, 65535));
}

/**
 * @SWG\Post(
 *     path="/api/v1/Users/PasswordRecovery",
 *     description="Initiates a password recovery",
 *     operationId="postPasswordRecovery",
 *     @SWG\Parameter(
 *         name="PasswordRecovery",
 *         in="body",
 *         description="Email of the user to recover password for",
 *         required=true,
 *         @SWG\Schema(ref="#/definitions/PasswordRecovery"),
 *     ),
 *     produces={"application/json"},
 *     @SWG\Response(
 *         response=200,
 *         description="PasswordRecovery CommandResponse",
 *         @SWG\Schema(
 *             ref="#/definitions/CommandResponse"
 *         ),
 *     ),
 *     @SWG\Response(
 *         response="default",
 *         description="unexpected error",
 *         @SWG\Schema(
 *             ref="#/definitions/ErrorModel"
 *         )
 *     )
 * )
 */
$app->post('/api/v1/Users/PasswordRecovery', function (Request $request, Response $response) {
    $cls = User::class;
    $objectArray = json_decode($request->getBody(), true);
    
    $objectArrayForSelect = [];
    $email = "";
    if (array_key_exists("email", $objectArray)) {
        $email = $objectArray['email'];
    }
    $objectArrayForSelect['email'] = $email;

	$sqlSelect = "SELECT * FROM {$cls::$tableName} WHERE email = :email";
	$user = $this->get('helper')->GetBySql($cls, $sqlSelect, $objectArrayForSelect);
	
	if ($user != null) {
        $objectArrayForUpdate = [];
        $objectArrayForUpdate['email'] = $email;
        $recGuid = GUID();
        $objectArrayForUpdate['recoveryGuid'] = $recGuid;
        $sqlUpdate = "UPDATE {$cls::$tableName} SET recoveryGuid = :recoveryGuid, recoveryTime = NOW() WHERE email = :email";
        $this->get('helper')->RunSql($sqlUpdate, $objectArrayForUpdate);

        $smtpUsername = $this->get('config')['smtp']['username'];
        $smtpPassword = $this->get('config')['smtp']['password'];
        $smtpFrom = $this->get('config')['smtp']['from'];
        $smtpReplyTo = $this->get('config')['smtp']['replyto'];
        


        $mail = new PHPMailer();
        $mail->isSMTP();
        wirocSetSmtpHost($mail, 'mailcluster.loopia.se');
        $mail->SMTPAuth = true;
        $mail->Username = $smtpUsername; // SMTP username
        $mail->Password = $smtpPassword; // SMTP password
        $mail->SMTPSecure = 'tls';
        $mail->Port = 587;
        // Fail fast instead of hanging the web request if the mail server is unreachable.
        $mail->Timeout = 15;
        $mail->CharSet = 'UTF-8';
        $mail->From = $smtpFrom;;
        $mail->FromName = 'WiRoc Monitor';
        $mail->addAddress($email); // Add a recipient
        $mail->addReplyTo($smtpFrom, 'WiRoc Monitor');
        $mail->Subject = 'Password recovery for monitor.wiroc.se';
        $mail->Body = 'Go to the <a href="https://monitor.wiroc.se/passwordrecovery.html?recoveryGuid=' . $recGuid . '">Password Recovery Page</a> to set a new password. Must be done within 10 minutes of the request.';
        $mail->AltBody = 'Go to the Password Recovery Page: https://monitor.wiroc.se/passwordrecovery.html?recoveryGuid=' . $recGuid . ' to set a new password. Must be done within 10 minutes of the request.';
        if($mail->send()) {
            $res = new CommandResponse();
            $res->code = 0;
            $res->message = "Email sent";
            $response->getBody()->write(json_encode($res));
            return $response;
        } else {
            error_log('PasswordRecovery email failed for ' . $email . ': ' . $mail->ErrorInfo);
            $res = new CommandResponse();
            $res->code = 1;
            $res->message = "Error sending email: " . $mail->ErrorInfo;
            $response->getBody()->write(json_encode($res));
            return $response;
        }
    }
    $res = new CommandResponse();
	$res->code = 2;
	$res->message = "User not found";
    $response->getBody()->write(json_encode($res));
    return $response;
})->setName("postPasswordRecovery");

/**
 * @SWG\Post(
 *     path="/api/v1/Users/SetNewPassword",
 *     description="Sets a new password given a correct and valid recoveryGuid",
 *     operationId="postSetNewPassword",
 *     @SWG\Parameter(
 *         name="SetNewPassword",
 *         in="body",
 *         description="recoveryGuid and password",
 *         required=true,
 *         @SWG\Schema(ref="#/definitions/UserSetPassword"),
 *     ),
 *     produces={"application/json"},
 *     @SWG\Response(
 *         response=200,
 *         description="SetNewPassword CommandResponse",
 *         @SWG\Schema(
 *             ref="#/definitions/CommandResponse"
 *         ),
 *     ),
 *     @SWG\Response(
 *         response="default",
 *         description="unexpected error",
 *         @SWG\Schema(
 *             ref="#/definitions/ErrorModel"
 *         )
 *     )
 * )
 */
$app->post('/api/v1/Users/SetNewPassword', function (Request $request, Response $response) {
    $cls = User::class;
    $objectArray = json_decode($request->getBody(), true);
    
    $objectArrayForSelect = [];
    $objectArrayForUpdate = [];
    $recoveryGuid = "";
    if (array_key_exists("recoveryGuid", $objectArray)) {
        $recoveryGuid = $objectArray['recoveryGuid'];
    }
    $objectArrayForSelect['recoveryGuid'] = $recoveryGuid;
    $objectArrayForUpdate['recoveryGuid'] = $recoveryGuid;
    
    //recoveryGuid
	$sqlSelect = "SELECT * FROM {$cls::$tableName} WHERE recoveryGuid = :recoveryGuid";
	$user = $this->get('helper')->GetBySql($cls, $sqlSelect, $objectArrayForSelect);
	
	if ($user != null) {

        $dateTimeNow = new DateTime();
        $recoveryTime = $user->recoveryTime;
        $dateTimeRecovery = new DateTime($recoveryTime);
        $dateTimeRecovery->modify("+10 minutes");

        if ($dateTimeRecovery > $dateTimeNow) {
            // Within 10 minutes
            $hashedPassword = "";
            if (array_key_exists("password", $objectArray)) {
                $password = $objectArray['password'];

                
                $pepper = $this->get('config')['pepper'];
                $pwd_peppered = hash_hmac("sha256", $objectArray['password'], $pepper);
                $pwd_hashed = password_hash($pwd_peppered, PASSWORD_ARGON2ID);
                $objectArrayForUpdate['hashedPassword'] = $pwd_hashed;

                $sqlUpdate = "UPDATE {$cls::$tableName} SET hashedPassword = :hashedPassword, updateTime = NOW() WHERE recoveryGuid = :recoveryGuid";
                $this->get('helper')->RunSql($sqlUpdate, $objectArrayForUpdate);

                $res = new CommandResponse();
                $res->code = 0;
                $res->message = "Password updated";
                $response->getBody()->write(json_encode($res));
                return $response;
            } else {
                $res = new CommandResponse();
                $res->code = 3;
                $res->message = "Password not supplied";
                $response->getBody()->write(json_encode($res));
                return $response;
            }
            
        } else {
            $res = new CommandResponse();
            $res->code = 1;
            $res->message = "To late, the recovery guid has expired!";
            $response->getBody()->write(json_encode($res));
            return $response;
        }
    }
    $res = new CommandResponse();
	$res->code = 2;
	$res->message = "User not found";
    $response->getBody()->write(json_encode($res));
    return $response;
})->setName("postSetNewPassword");

/**
 * @SWG\Post(
 *     path="/api/v1/Users/DeleteAccount/Request",
 *     description="Requests deletion of the logged in user's own account by sending a confirmation email",
 *     operationId="postDeleteAccountRequest",
 *     produces={"application/json"},
 *     @SWG\Response(
 *         response=200,
 *         description="DeleteAccountRequest CommandResponse",
 *         @SWG\Schema(
 *             ref="#/definitions/CommandResponse"
 *         ),
 *     ),
 *     @SWG\Response(
 *         response="default",
 *         description="unexpected error",
 *         @SWG\Schema(
 *             ref="#/definitions/ErrorModel"
 *         )
 *     ),
 *     security={
 *       {"api_key": {}}
 *     }
 * )
 */
$app->post('/api/v1/Users/DeleteAccount/Request', function (Request $request, Response $response) {
    $cls = User::class;
    $userId = $_SESSION['userId'];

    $sqlSelect = "SELECT * FROM {$cls::$tableName} WHERE id = :id";
    $user = $this->get('helper')->GetBySql($cls, $sqlSelect, ['id' => $userId]);

    if ($user == null) {
        $res = new CommandResponse();
        $res->code = 2;
        $res->message = "User not found";
        $response->getBody()->write(json_encode($res));
        return $response;
    }

    $delGuid = GUID();
    $objectArrayForUpdate = [];
    $objectArrayForUpdate['deletionGuid'] = $delGuid;
    $objectArrayForUpdate['id'] = $userId;
    $sqlUpdate = "UPDATE {$cls::$tableName} SET deletionGuid = :deletionGuid, deletionTime = NOW() WHERE id = :id";
    $this->get('helper')->RunSql($sqlUpdate, $objectArrayForUpdate);

    $smtpUsername = $this->get('config')['smtp']['username'];
    $smtpPassword = $this->get('config')['smtp']['password'];
    $smtpFrom = $this->get('config')['smtp']['from'];
    $smtpReplyTo = $this->get('config')['smtp']['replyto'];
    // Sender used for the account-deletion email; falls back to the default From.
    $smtpFromDeletion = ($this->get('config')['smtp']['fromdeletion'] ?? '') ?: $smtpFrom;
    // ...and authenticate as that same mailbox, with its own password.
    $smtpUsernameDeletion = ($this->get('config')['smtp']['usernamedeletion'] ?? '') ?: $smtpFromDeletion;
    $smtpPasswordDeletion = ($this->get('config')['smtp']['passworddeletion'] ?? '') ?: $smtpPassword;

    $mail = new PHPMailer();
    $mail->isSMTP();
    wirocSetSmtpHost($mail, 'mailcluster.loopia.se');
    $mail->SMTPAuth = true;
    $mail->Username = $smtpUsernameDeletion; // SMTP username
    $mail->Password = $smtpPasswordDeletion; // SMTP password
    $mail->SMTPSecure = 'tls';
    $mail->Port = 587;
    // Fail fast instead of hanging the web request if the mail server is unreachable.
    $mail->Timeout = 15;
    $mail->CharSet = 'UTF-8';
    $mail->From = $smtpFromDeletion;
    $mail->FromName = 'WiRoc Monitor';
    $mail->addAddress($user->email); // Add a recipient
    $mail->addReplyTo($smtpFromDeletion, 'WiRoc Monitor');
    $mail->Subject = 'Delete your account at monitor.wiroc.se';
    $mail->Body = 'Go to the <a href="https://monitor.wiroc.se/deleteaccount.html?deletionGuid=' . $delGuid . '">Delete Account Page</a> to permanently delete your account. You must be logged in. The link must be used within 30 minutes of the request. If you did not request this, you can safely ignore this email.';
    $mail->AltBody = 'Go to the Delete Account Page: https://monitor.wiroc.se/deleteaccount.html?deletionGuid=' . $delGuid . ' to permanently delete your account. You must be logged in. The link must be used within 30 minutes of the request. If you did not request this, you can safely ignore this email.';
    if ($mail->send()) {
        $res = new CommandResponse();
        $res->code = 0;
        $res->message = "Email sent";
        $response->getBody()->write(json_encode($res));
        return $response;
    } else {
        error_log('DeleteAccount confirmation email failed for ' . $user->email . ': ' . $mail->ErrorInfo);
        $res = new CommandResponse();
        $res->code = 1;
        $res->message = "Error sending email: " . $mail->ErrorInfo;
        $response->getBody()->write(json_encode($res));
        return $response;
    }
})->setName("postDeleteAccountRequest");

/**
 * @SWG\Post(
 *     path="/api/v1/Users/DeleteAccount",
 *     description="Deletes the logged in user's own account given a valid deletionGuid received by email",
 *     operationId="postDeleteAccount",
 *     @SWG\Parameter(
 *         name="DeleteAccount",
 *         in="body",
 *         description="deletionGuid received in the confirmation email",
 *         required=true,
 *         @SWG\Schema(ref="#/definitions/DeleteAccount"),
 *     ),
 *     produces={"application/json"},
 *     @SWG\Response(
 *         response=200,
 *         description="DeleteAccount CommandResponse",
 *         @SWG\Schema(
 *             ref="#/definitions/CommandResponse"
 *         ),
 *     ),
 *     @SWG\Response(
 *         response="default",
 *         description="unexpected error",
 *         @SWG\Schema(
 *             ref="#/definitions/ErrorModel"
 *         )
 *     ),
 *     security={
 *       {"api_key": {}}
 *     }
 * )
 */
$app->post('/api/v1/Users/DeleteAccount', function (Request $request, Response $response) {
    $cls = User::class;
    $objectArray = json_decode($request->getBody(), true);

    $deletionGuid = "";
    if (is_array($objectArray) && array_key_exists("deletionGuid", $objectArray)) {
        $deletionGuid = trim($objectArray['deletionGuid']);
    }

    if ($deletionGuid == "") {
        $res = new CommandResponse();
        $res->code = 3;
        $res->message = "No deletion guid supplied";
        $response->getBody()->write(json_encode($res));
        return $response;
    }

    $sqlSelect = "SELECT * FROM {$cls::$tableName} WHERE deletionGuid = :deletionGuid";
    $user = $this->get('helper')->GetBySql($cls, $sqlSelect, ['deletionGuid' => $deletionGuid]);

    // The confirmation link must belong to the currently logged in user.
    if ($user == null || (int)$user->id !== (int)$_SESSION['userId']) {
        $res = new CommandResponse();
        $res->code = 2;
        $res->message = "Invalid confirmation link";
        $response->getBody()->write(json_encode($res));
        return $response;
    }

    $dateTimeNow = new DateTime();
    $dateTimeDeletion = new DateTime($user->deletionTime);
    $dateTimeDeletion->modify("+30 minutes");

    if (!($dateTimeDeletion > $dateTimeNow)) {
        $res = new CommandResponse();
        $res->code = 1;
        $res->message = "The confirmation link has expired, please request a new one";
        $response->getBody()->write(json_encode($res));
        return $response;
    }

    // Remove the user's own access grants so no orphaned access remains.
    $this->get('helper')->DeleteBySql("DELETE FROM DeviceAccesses WHERE UserId = :id", ['id' => $user->id]);
    $this->get('helper')->DeleteBySql("DELETE FROM CompetitionAccesses WHERE UserId = :id", ['id' => $user->id]);
    $this->get('helper')->DeleteBySql("DELETE FROM McpTokens WHERE UserId = :id", ['id' => $user->id]);

    // Delete the account.
    $this->get('helper')->Delete($user->id, $cls::$tableName);

    // Log out the now deleted user.
    $_SESSION['userId'] = null;
    $_SESSION['userEmail'] = null;
    $_SESSION['userIsAdmin'] = null;

    $res = new CommandResponse();
    $res->code = 0;
    $res->message = "Account deleted";
    $response->getBody()->write(json_encode($res));
    return $response;
})->setName("postDeleteAccount");


/**
 * @SWG\Get(
 *     path="/api/v1/LogArchives/Devices",
 *     description="Returns devices that have log archive zip files",
 *     operationId="getLogArchivesDevices",
 *     produces={"application/json"},
 *     @SWG\Response(
 *         response=200,
 *         description="JSON array of devices with log archives"
 *     )
 * )
 */
$app->get('/api/v1/LogArchives/Devices', function (Request $request, Response $response) {
    $logArchiveDir = __DIR__ . '/LogArchives/';
    $devices = [];

    // Scan for BTAddresses from zip filenames
    $btAddressesFromFiles = [];
    if (is_dir($logArchiveDir)) {
        $files = scandir($logArchiveDir);
        foreach ($files as $file) {
            // Match: LogArchive_<BTAddress>_<date part>.zip
            // BTAddress is MAC hex:colons, date starts with digits/dashes
            if (preg_match('/^LogArchive_([0-9A-Fa-f:]+)_(.+)\.zip$/', $file, $matches)) {
                $btAddr = $matches[1];
                $btAddressesFromFiles[$btAddr] = true;
            }
        }
    }

    // Try to enrich with device info from DB
    if (!empty($btAddressesFromFiles)) {
        $btList = array_keys($btAddressesFromFiles);

        try {
            // First try exact match
            $placeholders = implode(',', array_fill(0, count($btList), '?'));
            $sql = "SELECT BTAddress, name, description FROM Devices WHERE BTAddress IN ($placeholders) ORDER BY name";
            $stmt = $this->get('db')->prepare($sql);
            $stmt->execute($btList);
            $dbDevices = $stmt->fetchAll(PDO::FETCH_ASSOC);

            // Index by BTAddress for quick lookup
            $dbIndex = [];
            foreach ($dbDevices as $d) {
                $dbIndex[$d['BTAddress']] = $d;
            }

            // Build result: for each BTAddress found in files, include device info if available
            foreach ($btList as $bt) {
                if (isset($dbIndex[$bt])) {
                    $devices[] = $dbIndex[$bt];
                } else {
                    // Device not in DB yet — include with BTAddress only
                    $devices[] = [
                        'BTAddress' => $bt,
                        'name' => null,
                        'description' => null
                    ];
                }
            }
        } catch (Exception $e) {
            // DB unavailable — return raw BTAddress list
            foreach ($btList as $bt) {
                $devices[] = [
                    'BTAddress' => $bt,
                    'name' => null,
                    'description' => null
                ];
            }
        }
    }

    // Debug: include raw scanning info
    $result = [
        'logArchiveDir' => $logArchiveDir,
        'dirExists' => is_dir($logArchiveDir),
        'dirReadable' => is_readable($logArchiveDir),
        'btAddressesFromFiles' => array_keys($btAddressesFromFiles),
        'devices' => $devices
    ];

    $response->getBody()->write(json_encode($result));
    return $response->withHeader('Content-Type', 'application/json');
})->setName("getLogArchivesDevices");

/**
 * @SWG\Get(
 *     path="/api/v1/LogArchives/Files",
 *     description="Returns zip files for a specific device BTAddress",
 *     operationId="getLogArchivesFiles",
 *     produces={"application/json"},
 *     @SWG\Parameter(name="BTAddress", in="query", required=true, type="string"),
 *     @SWG\Response(response=200, description="JSON array of zip filenames with metadata")
 * )
 */
$app->get('/api/v1/LogArchives/Files', function (Request $request, Response $response) {
    $btAddress = $request->getQueryParams()['BTAddress'] ?? '';
    if (empty($btAddress)) {
        $response->getBody()->write(json_encode([]));
        return $response->withHeader('Content-Type', 'application/json');
    }

    $logArchiveDir = __DIR__ . '/LogArchives/';
    $files = [];

    if (is_dir($logArchiveDir)) {
        $allFiles = scandir($logArchiveDir);
        foreach ($allFiles as $file) {
            $pattern = '/^LogArchive_' . preg_quote($btAddress, '/') . '_(.+)$/';
            if (preg_match($pattern, $file, $matches)) {
                $dateStr = $matches[1];
                $files[] = [
                    'filename' => $file,
                    'dateTime' => $dateStr,
                    'size' => filesize($logArchiveDir . $file)
                ];
            }
        }
    }

    // Sort by date descending
    usort($files, function ($a, $b) {
        return strcmp($b['dateTime'], $a['dateTime']);
    });

    $response->getBody()->write(json_encode($files));
    return $response->withHeader('Content-Type', 'application/json');
})->setName("getLogArchivesFiles");

/**
 * @SWG\Get(
 *     path="/api/v1/LogArchives/Analyze",
 *     description="Analyze a sender zip file and optionally merge with receiver data",
 *     operationId="getLogArchivesAnalyze",
 *     produces={"application/json"},
 *     @SWG\Parameter(name="senderZip", in="query", required=true, type="string"),
 *     @SWG\Parameter(name="receiverZip", in="query", required=false, type="string"),
 *     @SWG\Response(response=200, description="JSON array of analyzed message data")
 * )
 */
$app->get('/api/v1/LogArchives/Analyze', function (Request $request, Response $response) {
    set_time_limit(120);
    $senderZip = $request->getQueryParams()['senderZip'] ?? '';
    $receiverZip = $request->getQueryParams()['receiverZip'] ?? '';
    $repeaterZip = $request->getQueryParams()['repeaterZip'] ?? '';
    $fromDate = $request->getQueryParams()['fromDate'] ?? '';
    $toDate = $request->getQueryParams()['toDate'] ?? '';

    // Build sender WHERE clause from date range + message type filters
    $senderWhere = '';
    $conditions = [];
    if (!empty($fromDate)) {
        $f = preg_replace('/[^0-9\-: ]/', '', $fromDate);
        $conditions[] = "SentDate >= '$f'";
    }
    if (!empty($toDate)) {
        $t = preg_replace('/[^0-9\-: ]/', '', $toDate);
        $conditions[] = "SentDate <= '$t'";
    }

    // MessageType name filter (sender only)
    $msgTypes = $request->getQueryParams()['msgTypes'] ?? '';
    $showStatus = $request->getQueryParams()['showStatus'] ?? '0';
    $allowed = ['SI', 'SRR', 'LORA', 'REPEATER', 'STATUS', 'SITEST'];
    $safeTypes = [];
    if ($showStatus === '1') $safeTypes[] = "'STATUS'";
    if (!empty($msgTypes)) {
        $types = explode(',', $msgTypes);
        foreach ($types as $t) {
            $t = trim($t);
            if ($t !== 'STATUS' && in_array($t, $allowed)) $safeTypes[] = "'$t'";
        }
    }
    if (!empty($safeTypes)) {
        $conditions[] = "MessageTypeName IN (" . implode(',', $safeTypes) . ")";
    }

    $senderWhere = !empty($conditions) ? " WHERE " . implode(' AND ', $conditions) : '';

    if (empty($senderZip)) {
        $res = new CommandResponse();
        $res->code = 1;
        $res->message = "senderZip parameter is required";
        $response->getBody()->write(json_encode($res));
        return $response->withHeader('Content-Type', 'application/json')->withStatus(400);
    }

    // Require logged-in user
    if (empty($_SESSION['userId'])) {
        $res = new CommandResponse();
        $res->code = 2;
        $res->message = "Login required";
        $response->getBody()->write(json_encode($res));
        return $response->withHeader('Content-Type', 'application/json')->withStatus(401);
    }

    $logArchiveDir = __DIR__ . '/LogArchives/';

    // Validate and sanitize filenames - prevent path traversal
    $senderPath = $logArchiveDir . basename($senderZip);
    if (!file_exists($senderPath) || !is_file($senderPath)) {
        $res = new CommandResponse();
        $res->code = 3;
        $res->message = "Sender zip file not found";
        $response->getBody()->write(json_encode($res));
        return $response->withHeader('Content-Type', 'application/json')->withStatus(404);
    }

    $receiverPath = null;
    if (!empty($receiverZip)) {
        $receiverPath = $logArchiveDir . basename($receiverZip);
        if (!file_exists($receiverPath) || !is_file($receiverPath)) {
            $res = new CommandResponse();
            $res->code = 4;
            $res->message = "Receiver zip file not found";
            $response->getBody()->write(json_encode($res));
            return $response->withHeader('Content-Type', 'application/json')->withStatus(404);
        }
    }

    $repeaterPath = null;
    if (!empty($repeaterZip)) {
        $repeaterPath = $logArchiveDir . basename($repeaterZip);
        if (!file_exists($repeaterPath) || !is_file($repeaterPath)) {
            $res = new CommandResponse();
            $res->code = 7;
            $res->message = "Repeater zip file not found";
            $response->getBody()->write(json_encode($res));
            return $response->withHeader('Content-Type', 'application/json')->withStatus(404);
        }
    }

    // Helper: unzip a file and find WiRoc.db inside, return [dbPath, tmpDir]
    $extractDbFromZip = function ($zipPath) {
        $tmpDir = sys_get_temp_dir() . '/wiroc_analyze_' . uniqid();
        mkdir($tmpDir, 0700, true);

        $cmd = '/usr/bin/unzip -o ' . escapeshellarg($zipPath) . ' -d ' . escapeshellarg($tmpDir) . ' 2>&1';
        shell_exec($cmd);

        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($tmpDir, RecursiveDirectoryIterator::SKIP_DOTS)
        );
        foreach ($iterator as $file) {
            if ($file->getFilename() === 'WiRoc.db') {
                return ['dbPath' => $file->getPathname(), 'tmpDir' => $tmpDir];
            }
        }
        // Cleanup on failure
        $items = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($tmpDir, RecursiveDirectoryIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($items as $item) {
            $item->isDir() ? rmdir($item) : unlink($item);
        }
        rmdir($tmpDir);
        return null;
    };

    // Helper: delete a temp directory recursively
    $deleteDir = function ($tmpDir) {
        if (!is_dir($tmpDir)) return;
        $items = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($tmpDir, RecursiveDirectoryIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($items as $item) {
            $item->isDir() ? rmdir($item) : unlink($item);
        }
        rmdir($tmpDir);
    };

    $debug = [];
    $debug['startTime'] = date('H:i:s');

    // Helper: query WiRoc.db via sqlite3 CLI, return parsed JSON
    $queryMessagesFromDb = function ($dbPath, $label, $whereClause) use (&$debug) {
        $sql = "SELECT * FROM (SELECT "
            . "mbd.MessageTypeName, mbd.InstanceName, mbd.MessageSubTypeName, "
            . "mbd.SICardNumber, "
            . "mbd.SportIdentHour, mbd.SportIdentMinute, mbd.SportIdentSecond, "
            . "mbd.SIStationNumber, "
            . "mbd.SICardNumber2, mbd.SportIdentHour2, mbd.SportIdentMinute2, mbd.SportIdentSecond2, mbd.SIStationNumber2, "
            . "mbd.ChecksumOK, substr(mbd.CreatedDate, 1, 19) AS CreatedDate, mbd.RSSIValue, "
            . "hex(mbd.MessageData) AS MessageData, "
            . "substr(msd.SentDate, 1, 19) AS SentDate, substr(msd.SendFailedDate, 1, 19) AS SendFailedDate, substr(msd.AckReceivedDate, 1, 19) AS AckReceivedDate, "
            . "msd.NoOfSendTries, "
            . "NULL AS SubscriberTypeName, NULL AS TransformName, "
            . "'active' AS source, mbd.id AS orig_id, hex(msd.MessageID) AS MessageID "
            . "FROM MessageBoxData mbd "
            . "JOIN MessageSubscriptionData msd ON mbd.id = msd.MessageBoxId "
            . "UNION ALL SELECT "
            . "mbad.MessageTypeName, mbad.InstanceName, mbad.MessageSubTypeName, "
            . "mbad.SICardNumber, "
            . "mbad.SportIdentHour, mbad.SportIdentMinute, mbad.SportIdentSecond, "
            . "mbad.SIStationNumber, "
            . "mbad.SICardNumber2, mbad.SportIdentHour2, mbad.SportIdentMinute2, mbad.SportIdentSecond2, mbad.SIStationNumber2, "
            . "mbad.ChecksumOK, substr(mbad.CreatedDate, 1, 19) AS CreatedDate, mbad.RSSIValue, "
            . "hex(mbad.MessageData) AS MessageData, "
            . "substr(msad.SentDate, 1, 19) AS SentDate, substr(msad.SendFailedDate, 1, 19) AS SendFailedDate, substr(msad.AckReceivedDate, 1, 19) AS AckReceivedDate, "
            . "msad.NoOfSendTries, "
            . "msad.SubscriberTypeName, msad.TransformName, "
            . "'archive' AS source, mbad.OrigId AS orig_id, hex(msad.MessageID) AS MessageID "
            . "FROM MessageBoxArchiveData mbad "
            . "JOIN MessageSubscriptionArchiveData msad ON mbad.OrigId = msad.MessageBoxId "
            . ") AS subq $whereClause ORDER BY SentDate ASC, CreatedDate ASC";

        $debug['sender_whereClause'] = $whereClause;

        $cmd = '/usr/local/bin/sqlite3 -readonly -json ' . escapeshellarg($dbPath) . ' ' . escapeshellarg($sql) . ' 2>&1';
        $output = shell_exec($cmd);

        $debug["{$label}_sql"] = $sql;
        $debug["{$label}_cmd"] = $cmd;
        $debug["{$label}_outputLen"] = strlen($output ?? '');
        $debug["{$label}_outputPreview"] = substr($output ?? '', 0, 300);
        $debug["{$label}_time"] = date('H:i:s');

        if ($output === null || trim($output) === '') {
            $debug["{$label}_result"] = 'empty output';
            return [];
        }
        $rows = json_decode($output, true);
        if (json_last_error() !== JSON_ERROR_NONE) {
            $debug["{$label}_jsonError"] = json_last_error_msg();
            return [];
        }
        if (!is_array($rows)) {
            $debug["{$label}_result"] = 'not an array: ' . gettype($rows);
            return [];
        }
        $debug["{$label}_rowCount"] = count($rows);
        return $rows;
    };

    // Extract and query sender DB
    $senderExtracted = $extractDbFromZip($senderPath);
    if (!$senderExtracted) {
        $res = new CommandResponse();
        $res->code = 5;
        $res->message = "Could not find WiRoc.db in sender zip file";
        $response->getBody()->write(json_encode($res));
        return $response->withHeader('Content-Type', 'application/json')->withStatus(500);
    }

    $messages = $queryMessagesFromDb($senderExtracted['dbPath'], 'sender', $senderWhere);

    // Build a match key from SI data: SICardNumber|HH|MM|SS|SIStationNumber
    $siMatchKey = function ($card, $h, $m, $s, $station) {
        $sh = str_pad($h ?? '0', 2, '0', STR_PAD_LEFT);
        $sm = str_pad($m ?? '0', 2, '0', STR_PAD_LEFT);
        $ss = str_pad($s ?? '0', 2, '0', STR_PAD_LEFT);
        return ($card ?? '') . '|' . $sh . '|' . $sm . '|' . $ss . '|' . ($station ?? '');
    };

    // Build TWO keys for a receiver row: primary and secondary SI data
    $receiverKeys = function ($row) use ($siMatchKey) {
        $keys = [];
        if (($row['MessageTypeName'] ?? '') === 'STATUS') {
            $hex = $row['MessageData'] ?? '';
            if (strlen($hex) >= 12) {
                $keys[] = 'STATUS|' . substr($hex, 2, -8);
            }
            $keys[] = 'STATUS|' . $hex;
        } else {
            // Primary match key
            $keys[] = $siMatchKey($row['SICardNumber'] ?? '', $row['SportIdentHour'] ?? '', $row['SportIdentMinute'] ?? '', $row['SportIdentSecond'] ?? '', $row['SIStationNumber'] ?? '');
            // Secondary match key (receiver's SICardNumber2 etc.)
            $keys[] = $siMatchKey($row['SICardNumber2'] ?? '', $row['SportIdentHour2'] ?? '', $row['SportIdentMinute2'] ?? '', $row['SportIdentSecond2'] ?? '', $row['SIStationNumber2'] ?? '');
        }
        return $keys;
    };

    $receiverLookup = null;
    if ($receiverPath) {
        $recvExtracted = $extractDbFromZip($receiverPath);
        if ($recvExtracted) {
            $recvMessages = $queryMessagesFromDb($recvExtracted['dbPath'], 'receiver', '');
            $receiverLookup = [];
            foreach ($recvMessages as $rm) {
                $keys = $receiverKeys($rm);
                // Only store the fields we actually need (not the entire row with blobs)
                $slim = [
                    'SentDate' => $rm['SentDate'] ?? null,
                    'SendFailedDate' => $rm['SendFailedDate'] ?? null,
                    'AckReceivedDate' => $rm['AckReceivedDate'] ?? null,
                    'NoOfSendTries' => $rm['NoOfSendTries'] ?? null,
                    'SubscriberTypeName' => $rm['SubscriberTypeName'] ?? null,
                    'TransformName' => $rm['TransformName'] ?? null,
                    'OrigId' => $rm['orig_id'] ?? null,
                    'CreatedDate' => $rm['CreatedDate'] ?? null,
                    'MessageData' => $rm['MessageData'] ?? null,
                    'MessageID' => $rm['MessageID'] ?? null,
                    'SICardNumber' => $rm['SICardNumber'] ?? null,
                    'SportIdentHour' => $rm['SportIdentHour'] ?? null,
                    'SportIdentMinute' => $rm['SportIdentMinute'] ?? null,
                    'SportIdentSecond' => $rm['SportIdentSecond'] ?? null,
                    'SIStationNumber' => $rm['SIStationNumber'] ?? null,
                    'SICardNumber2' => $rm['SICardNumber2'] ?? null,
                    'SportIdentHour2' => $rm['SportIdentHour2'] ?? null,
                    'SportIdentMinute2' => $rm['SportIdentMinute2'] ?? null,
                    'SportIdentSecond2' => $rm['SportIdentSecond2'] ?? null,
                    'SIStationNumber2' => $rm['SIStationNumber2'] ?? null
                ];
                foreach ($keys as $k) {
                    if ($k) {
                        if (!isset($receiverLookup[$k]) || count($receiverLookup[$k]) < 1000) {
                            $receiverLookup[$k][] = $slim;
                        }
                    }
                }
            }
            unset($recvMessages);
            $deleteDir($recvExtracted['tmpDir']);
            $recvExtracted = null;
            $debug['recvTotalKeys'] = count($receiverLookup);
            $debug['recvTotalRows'] = array_sum(array_map('count', $receiverLookup));
            $debug['recvSampleKeys'] = array_slice(array_keys($receiverLookup), 0, 10);

            $senderSamples = [];
            foreach ($messages as $msg) {
                $key = $siMatchKey($msg['SICardNumber'] ?? '', $msg['SportIdentHour'] ?? '', $msg['SportIdentMinute'] ?? '', $msg['SportIdentSecond'] ?? '', $msg['SIStationNumber'] ?? '');
                if (count($senderSamples) < 10) {
                    $senderSamples[] = $key . ' [match=' . (isset($receiverLookup[$key]) ? 'yes (' . count($receiverLookup[$key]) . ' rows)' : 'no') . ']';
                }
            }
            $debug['senderSampleKeys'] = $senderSamples;
        }
    }

    // Helper: copy SI fields from match to msg (used for both receiver and repeater)
    $copySIFields = function (&$target, $src, $prefix) {
        $target[$prefix . 'SICardNumber'] = $src['SICardNumber'] ?? null;
        $target[$prefix . 'SportIdentHour'] = $src['SportIdentHour'] ?? null;
        $target[$prefix . 'SportIdentMinute'] = $src['SportIdentMinute'] ?? null;
        $target[$prefix . 'SportIdentSecond'] = $src['SportIdentSecond'] ?? null;
        $target[$prefix . 'SIStationNumber'] = $src['SIStationNumber'] ?? null;
        $target[$prefix . 'SICardNumber2'] = $src['SICardNumber2'] ?? null;
        $target[$prefix . 'SportIdentHour2'] = $src['SportIdentHour2'] ?? null;
        $target[$prefix . 'SportIdentMinute2'] = $src['SportIdentMinute2'] ?? null;
        $target[$prefix . 'SportIdentSecond2'] = $src['SportIdentSecond2'] ?? null;
        $target[$prefix . 'SIStationNumber2'] = $src['SIStationNumber2'] ?? null;
    };

    // Merge first receiver match into sender, keep extras in recvExtra (only for multi-match keys)
    $recvExtra = [];
    $matchCount = 0;
    if ($receiverLookup !== null) {
        foreach ($messages as &$msg) {
            if (($msg['InstanceName'] ?? '') === 'resubmit1') continue;
            // STATUS messages match on MessageData, non-STATUS on SI data
            $key = ($msg['MessageTypeName'] ?? '') === 'STATUS'
                ? ('STATUS|' . $msg['MessageData'])
                : $siMatchKey($msg['SICardNumber'] ?? '', $msg['SportIdentHour'] ?? '', $msg['SportIdentMinute'] ?? '', $msg['SportIdentSecond'] ?? '', $msg['SIStationNumber'] ?? '');
            $matches = $receiverLookup[$key] ?? [];

            if (count($matches) === 0) {
                $msg['recv_SentDate'] = null; $msg['recv_SendFailedDate'] = null;
                $msg['recv_AckReceivedDate'] = null; $msg['recv_NoOfSendTries'] = null;
                $msg['recv_SubscriberTypeName'] = null; $msg['recv_TransformName'] = null;
                $msg['recv_OrigId'] = null; $msg['recv_MessageID'] = null; $msg['recv_CreatedDate'] = null;
                $msg['recv_MessageData'] = null;
                $copySIFields($msg, [], 'recv_');
            } else {
                $matchCount++;
                $msg['recv_SentDate'] = $matches[0]['SentDate'] ?? null;
                $msg['recv_SendFailedDate'] = $matches[0]['SendFailedDate'] ?? null;
                $msg['recv_AckReceivedDate'] = $matches[0]['AckReceivedDate'] ?? null;
                $msg['recv_NoOfSendTries'] = $matches[0]['NoOfSendTries'] ?? null;
                $msg['recv_SubscriberTypeName'] = $matches[0]['SubscriberTypeName'] ?? null;
                $msg['recv_TransformName'] = $matches[0]['TransformName'] ?? null;
                $msg['recv_OrigId'] = $matches[0]['OrigId'] ?? null;
                $msg['recv_MessageID'] = $matches[0]['MessageID'] ?? null;
                $msg['recv_CreatedDate'] = $matches[0]['CreatedDate'] ?? null;
                $msg['recv_MessageData'] = $matches[0]['MessageData'] ?? null;
                $copySIFields($msg, $matches[0], 'recv_');
                if (count($matches) > 1) {
                    $extras = [];
                    for ($i = 1; $i < count($matches); $i++) {
                        $extras[] = [
                            'recv_SentDate' => $matches[$i]['SentDate'] ?? null,
                            'recv_SendFailedDate' => $matches[$i]['SendFailedDate'] ?? null,
                            'recv_AckReceivedDate' => $matches[$i]['AckReceivedDate'] ?? null,
                            'recv_NoOfSendTries' => $matches[$i]['NoOfSendTries'] ?? null,
                            'recv_SubscriberTypeName' => $matches[$i]['SubscriberTypeName'] ?? null,
                            'recv_TransformName' => $matches[$i]['TransformName'] ?? null,
                            'recv_OrigId' => $matches[$i]['OrigId'] ?? null,
                            'recv_MessageID' => $matches[$i]['MessageID'] ?? null,
                            'recv_CreatedDate' => $matches[$i]['CreatedDate'] ?? null,
                            'recv_MessageData' => $matches[$i]['MessageData'] ?? null,
                            'recv_SICardNumber' => $matches[$i]['SICardNumber'] ?? null,
                            'recv_SportIdentHour' => $matches[$i]['SportIdentHour'] ?? null,
                            'recv_SportIdentMinute' => $matches[$i]['SportIdentMinute'] ?? null,
                            'recv_SportIdentSecond' => $matches[$i]['SportIdentSecond'] ?? null,
                            'recv_SIStationNumber' => $matches[$i]['SIStationNumber'] ?? null,
                            'recv_SICardNumber2' => $matches[$i]['SICardNumber2'] ?? null,
                            'recv_SportIdentHour2' => $matches[$i]['SportIdentHour2'] ?? null,
                            'recv_SportIdentMinute2' => $matches[$i]['SportIdentMinute2'] ?? null,
                            'recv_SportIdentSecond2' => $matches[$i]['SportIdentSecond2'] ?? null,
                            'recv_SIStationNumber2' => $matches[$i]['SIStationNumber2'] ?? null
                        ];
                    }
                    $recvExtra[$key] = $extras;
                }
            }
        }
        unset($msg);
        $debug['recvExtraKeys'] = count($recvExtra);
        $debug['matchCount'] = $matchCount;
    }

    // Build repeater lookup (same key structure as receiver)
    $repeaterLookup = null;
    if ($repeaterPath) {
        $repExtracted = $extractDbFromZip($repeaterPath);
        if ($repExtracted) {
            $repMessages = $queryMessagesFromDb($repExtracted['dbPath'], 'repeater', '');
            $repeaterLookup = [];
            foreach ($repMessages as $rm) {
                $keys = $receiverKeys($rm); // same key logic
                $slim = [
                    'SentDate' => $rm['SentDate'] ?? null,
                    'SendFailedDate' => $rm['SendFailedDate'] ?? null,
                    'AckReceivedDate' => $rm['AckReceivedDate'] ?? null,
                    'NoOfSendTries' => $rm['NoOfSendTries'] ?? null,
                    'SubscriberTypeName' => $rm['SubscriberTypeName'] ?? null,
                    'TransformName' => $rm['TransformName'] ?? null,
                    'MessageData' => $rm['MessageData'] ?? null,
                    'OrigId' => $rm['orig_id'] ?? null,
                    'CreatedDate' => $rm['CreatedDate'] ?? null,
                    'MessageID' => $rm['MessageID'] ?? null,
                    'SICardNumber' => $rm['SICardNumber'] ?? null,
                    'SportIdentHour' => $rm['SportIdentHour'] ?? null,
                    'SportIdentMinute' => $rm['SportIdentMinute'] ?? null,
                    'SportIdentSecond' => $rm['SportIdentSecond'] ?? null,
                    'SIStationNumber' => $rm['SIStationNumber'] ?? null,
                    'SICardNumber2' => $rm['SICardNumber2'] ?? null,
                    'SportIdentHour2' => $rm['SportIdentHour2'] ?? null,
                    'SportIdentMinute2' => $rm['SportIdentMinute2'] ?? null,
                    'SportIdentSecond2' => $rm['SportIdentSecond2'] ?? null,
                    'SIStationNumber2' => $rm['SIStationNumber2'] ?? null
                ];
                foreach ($keys as $k) {
                    if ($k && (!isset($repeaterLookup[$k]) || count($repeaterLookup[$k]) < 1000)) {
                        $repeaterLookup[$k][] = $slim;
                    }
                }
            }
            unset($repMessages);
            $deleteDir($repExtracted['tmpDir']);
        }
    }

    // Merge repeater data: same key matching as receiver
    $repExtra = [];
    if ($repeaterLookup !== null) {
        foreach ($messages as &$msg) {
            if (($msg['InstanceName'] ?? '') === 'resubmit1') continue;
            if (($msg['MessageTypeName'] ?? '') === 'STATUS') continue;
            $key = $siMatchKey($msg['SICardNumber'] ?? '', $msg['SportIdentHour'] ?? '', $msg['SportIdentMinute'] ?? '', $msg['SportIdentSecond'] ?? '', $msg['SIStationNumber'] ?? '');
            $matches = $repeaterLookup[$key] ?? [];

            // Sort repeater matches by TransformName order
            $tnOrder = [
                'RepeaterSIMessageToLoraTransform' => 0,
                'RepeaterSIMessageDoubleToLoraTransform' => 1,
                'RepeaterSIMessageToLoraAckTransform' => 2,
                'RepeaterSIMessageDoubleToLoraAckTransform' => 3
            ];
            usort($matches, function ($a, $b) use ($tnOrder) {
                // Sort by SentDate first, then by TransformName priority
                $sa = $a['SentDate'] ?? '';
                $sb = $b['SentDate'] ?? '';
                $cmp = strcmp($sa, $sb);
                if ($cmp !== 0) return $cmp;
                $oa = $tnOrder[$a['TransformName'] ?? ''] ?? 999;
                $ob = $tnOrder[$b['TransformName'] ?? ''] ?? 999;
                return $oa - $ob;
            });

            if (count($matches) === 0) {
                $msg['rep_SentDate'] = null; $msg['rep_SendFailedDate'] = null;
                $msg['rep_AckReceivedDate'] = null; $msg['rep_NoOfSendTries'] = null;
                $msg['rep_SubscriberTypeName'] = null; $msg['rep_TransformName'] = null;
                $msg['rep_MessageData'] = null;
                $msg['rep_OrigId'] = null; $msg['rep_MessageID'] = null; $msg['rep_CreatedDate'] = null;
                $copySIFields($msg, [], 'rep_');
            } else {
                $msg['rep_SentDate'] = $matches[0]['SentDate'] ?? null;
                $msg['rep_SendFailedDate'] = $matches[0]['SendFailedDate'] ?? null;
                $msg['rep_AckReceivedDate'] = $matches[0]['AckReceivedDate'] ?? null;
                $msg['rep_NoOfSendTries'] = $matches[0]['NoOfSendTries'] ?? null;
                $msg['rep_SubscriberTypeName'] = $matches[0]['SubscriberTypeName'] ?? null;
                $msg['rep_TransformName'] = $matches[0]['TransformName'] ?? null;
                $msg['rep_MessageData'] = $matches[0]['MessageData'] ?? null;
                $msg['rep_OrigId'] = $matches[0]['OrigId'] ?? null;
                $msg['rep_MessageID'] = $matches[0]['MessageID'] ?? null;
                $msg['rep_CreatedDate'] = $matches[0]['CreatedDate'] ?? null;
                $copySIFields($msg, $matches[0], 'rep_');
                if (count($matches) > 1) {
                    $extras = [];
                    for ($i = 1; $i < count($matches); $i++) {
                        $extras[] = [
                            'rep_SentDate' => $matches[$i]['SentDate'] ?? null,
                            'rep_SendFailedDate' => $matches[$i]['SendFailedDate'] ?? null,
                            'rep_AckReceivedDate' => $matches[$i]['AckReceivedDate'] ?? null,
                            'rep_NoOfSendTries' => $matches[$i]['NoOfSendTries'] ?? null,
                            'rep_SubscriberTypeName' => $matches[$i]['SubscriberTypeName'] ?? null,
                            'rep_TransformName' => $matches[$i]['TransformName'] ?? null,
                            'rep_MessageData' => $matches[$i]['MessageData'] ?? null,
                            'rep_OrigId' => $matches[$i]['OrigId'] ?? null,
                            'rep_MessageID' => $matches[$i]['MessageID'] ?? null,
                            'rep_CreatedDate' => $matches[$i]['CreatedDate'] ?? null,
                            'rep_SICardNumber' => $matches[$i]['SICardNumber'] ?? null,
                            'rep_SportIdentHour' => $matches[$i]['SportIdentHour'] ?? null,
                            'rep_SportIdentMinute' => $matches[$i]['SportIdentMinute'] ?? null,
                            'rep_SportIdentSecond' => $matches[$i]['SportIdentSecond'] ?? null,
                            'rep_SIStationNumber' => $matches[$i]['SIStationNumber'] ?? null,
                            'rep_SICardNumber2' => $matches[$i]['SICardNumber2'] ?? null,
                            'rep_SportIdentHour2' => $matches[$i]['SportIdentHour2'] ?? null,
                            'rep_SportIdentMinute2' => $matches[$i]['SportIdentMinute2'] ?? null,
                            'rep_SportIdentSecond2' => $matches[$i]['SportIdentSecond2'] ?? null,
                            'rep_SIStationNumber2' => $matches[$i]['SIStationNumber2'] ?? null
                        ];
                    }
                    $repExtra[$key] = $extras;
                }
            }
        }
        unset($msg);
    }

    $deleteDir($senderExtracted['tmpDir']);

    $debug['messageCount'] = count($messages);
    $debug['endTime'] = date('H:i:s');

    $result = [
        'debug' => $debug,
        'messages' => $messages,
        'recvExtra' => $recvExtra,
        'repExtra' => $repExtra
    ];

    $response->getBody()->write(json_encode($result));
    return $response->withHeader('Content-Type', 'application/json');
})->setName("getLogArchivesAnalyze");

/**
 * @SWG\Get(
 *     path="/api/v1/LogArchives/LogFiles",
 *     description="List log files inside a zip archive",
 *     operationId="getLogArchivesLogFiles",
 *     produces={"application/json"},
 *     @SWG\Parameter(name="zip", in="query", required=true, type="string"),
 *     @SWG\Response(response=200, description="JSON array of log filenames")
 * )
 */
$app->get('/api/v1/LogArchives/LogFiles', function (Request $request, Response $response) {
    $zipName = $request->getQueryParams()['zip'] ?? '';
    if (empty($zipName)) {
        $response->getBody()->write(json_encode([]));
        return $response->withHeader('Content-Type', 'application/json');
    }
    $logArchiveDir = __DIR__ . '/LogArchives/';
    $zipPath = $logArchiveDir . basename($zipName);
    if (!file_exists($zipPath)) {
        $response->getBody()->write(json_encode([]));
        return $response->withHeader('Content-Type', 'application/json');
    }
    $zip = new ZipArchive();
    if ($zip->open($zipPath) !== true) {
        $response->getBody()->write(json_encode(['error' => 'Cannot open zip']));
        return $response->withHeader('Content-Type', 'application/json')->withStatus(500);
    }
    $files = [];
    for ($i = 0; $i < $zip->numFiles; $i++) {
        $name = $zip->getNameIndex($i);
        $stat = $zip->statIndex($i);
        // Only log files
        if (strpos(basename($name), 'WiRoc.log') === 0 || strpos(basename($name), 'WiRoc.log') !== false) {
            $files[] = ['filename' => basename($name), 'size' => $stat['size'], 'fullpath' => $name];
        }
    }
    $zip->close();
    usort($files, function ($a, $b) { return strcmp($a['filename'], $b['filename']); });
    $response->getBody()->write(json_encode($files));
    return $response->withHeader('Content-Type', 'application/json');
})->setName("getLogArchivesLogFiles");

/**
 * @SWG\Get(
 *     path="/api/v1/LogArchives/LogContent",
 *     description="Return the content of a specific log file from a zip archive",
 *     operationId="getLogArchivesLogContent",
 *     produces={"application/json"},
 *     @SWG\Parameter(name="zip", in="query", required=true, type="string"),
 *     @SWG\Parameter(name="logfile", in="query", required=true, type="string"),
 *     @SWG\Response(response=200, description="JSON array of log lines")
 * )
 */
$app->get('/api/v1/LogArchives/LogContent', function (Request $request, Response $response) {
    $zipName = $request->getQueryParams()['zip'] ?? '';
    $logFileName = $request->getQueryParams()['logfile'] ?? '';
    if (empty($zipName) || empty($logFileName)) {
        $response->getBody()->write(json_encode([]));
        return $response->withHeader('Content-Type', 'application/json');
    }
    $logArchiveDir = __DIR__ . '/LogArchives/';
    $zipPath = $logArchiveDir . basename($zipName);
    if (!file_exists($zipPath)) {
        $response->getBody()->write(json_encode([]));
        return $response->withHeader('Content-Type', 'application/json');
    }
    $zip = new ZipArchive();
    if ($zip->open($zipPath) !== true) {
        $response->getBody()->write(json_encode(['error' => 'Cannot open zip']));
        return $response->withHeader('Content-Type', 'application/json')->withStatus(500);
    }
    // Find the matching log file inside the zip
    $content = '';
    for ($i = 0; $i < $zip->numFiles; $i++) {
        $name = $zip->getNameIndex($i);
        if (strpos($name, $logFileName) !== false) {
            $content = $zip->getFromIndex($i);
            break;
        }
    }
    $zip->close();

    if (empty($content)) {
        $response->getBody()->write(json_encode([]));
        return $response->withHeader('Content-Type', 'application/json');
    }

    // Parse log lines: "2026-06-06 18:05:52,086 WiRoc        INFO     HardwareAbstraction::Init start"
    $lines = explode("\n", $content);
    $parsed = [];
    foreach ($lines as $line) {
        $line = rtrim($line);
        if (empty($line)) continue;
        // Regex: timestamp, source, loglevel, message
        if (preg_match('/^(\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2},\d{3})\s+(\S.*?)\s{2,}(INFO|DEBUG|WARN(?:ING)?|ERROR|CRITICAL)\s+(.*)$/', $line, $m)) {
            $parsed[] = [
                'LogTime' => $m[1],
                'Source' => trim($m[2]),
                'LogLevel' => $m[3],
                'Message' => $m[4]
            ];
        } else if (preg_match('/^(\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2},\d{3})\s+(.*)$/', $line, $m)) {
            $parsed[] = [
                'LogTime' => $m[1],
                'Source' => '',
                'LogLevel' => '',
                'Message' => $m[2]
            ];
        } else {
            $parsed[] = [
                'LogTime' => '',
                'Source' => '',
                'LogLevel' => '',
                'Message' => $line
            ];
        }
    }
    $response->getBody()->write(json_encode($parsed));
    return $response->withHeader('Content-Type', 'application/json');
})->setName("getLogArchivesLogContent");

/**
 * @SWG\Post(
 *     path="/api/v1/elevation",
 *     description="Proxy elevation requests to OpenElevation API",
 *     operationId="postElevation",
 *     produces={"application/json"},
 *     @SWG\Parameter(
 *         name="body",
 *         in="body",
 *         required=true,
 *         @SWG\Schema(
 *             type="object",
 *             required={"locations"},
 *             @SWG\Property(property="locations", type="array",
 *                 @SWG\Items(type="object",
 *                     @SWG\Property(property="latitude", type="number"),
 *                     @SWG\Property(property="longitude", type="number")
 *                 )
 *             )
 *         )
 *     ),
 *     @SWG\Response(response=200, description="Elevation data from OpenElevation API")
 * )
 */
$app->post('/api/v1/elevation', function (Request $request, Response $response) {
    $body = $request->getBody()->__toString();
    $json = json_decode($body, true);
    if (!$json || !isset($json['locations'])) {
        $response->getBody()->write(json_encode(['error' => 'Invalid request, locations required']));
        return $response->withHeader('Content-Type', 'application/json')->withStatus(400);
    }

    $ch = curl_init('http://home.chenfei.se:80/api/v1/lookup');
    curl_setopt($ch, CURLOPT_POST, true);
    curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode(['locations' => $json['locations']]));
    curl_setopt($ch, CURLOPT_HTTPHEADER, ['Content-Type: application/json']);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_TIMEOUT, 15);
    curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 10);
    curl_setopt($ch, CURLOPT_IPRESOLVE, CURL_IPRESOLVE_V4);
    $result = curl_exec($ch);
    $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $curlError = curl_error($ch);
    $curlErrno = curl_errno($ch);
    curl_close($ch);

    if ($curlError) {
        $response->getBody()->write(json_encode([
            'error' => $curlError,
            'errno' => $curlErrno,
            'upstream' => 'http://home.chenfei.se:80/api/v1/lookup'
        ]));
        return $response->withHeader('Content-Type', 'application/json')->withStatus(502);
    }

    if (empty($result) || $httpCode >= 500) {
        $response->getBody()->write(json_encode([
            'error' => 'Upstream returned ' . $httpCode,
            'upstream_response' => $result,
            'upstream' => 'http://home.chenfei.se:80/api/v1/lookup'
        ]));
        return $response->withHeader('Content-Type', 'application/json')->withStatus(502);
    }

    $response->getBody()->write($result);
    return $response->withHeader('Content-Type', 'application/json')->withStatus($httpCode);
})->setName("postElevation");

/**
 * @SWG\Get(
 *     path="/api/v1/McpTokens",
 *     description="List the MCP access tokens of the logged in user.",
 *     operationId="getMcpTokens",
 *     produces={"application/json"},
 *     @SWG\Response(response=200, description="Tokens (id, name, createdTime, lastUsedTime)"),
 *     security={ {} }
 * )
 */
$app->get('/api/v1/McpTokens', function (Request $request, Response $response) {
    $rows = $this->get('helper')->QueryAll(
        "SELECT id, name, createdTime, lastUsedTime FROM McpTokens WHERE UserId = :UserId ORDER BY id",
        ['UserId' => $_SESSION['userId']]
    );
    $response->getBody()->write(json_encode($rows));
    return $response;
})->setName("getMcpTokens");

/**
 * @SWG\Post(
 *     path="/api/v1/McpTokens",
 *     description="Create an MCP access token for the logged in user. The token is only returned once.",
 *     operationId="postMcpToken",
 *     produces={"application/json"},
 *     @SWG\Response(response=200, description="id, name and the new token"),
 *     security={ {} }
 * )
 */
$app->post('/api/v1/McpTokens', function (Request $request, Response $response) {
    $body = json_decode($request->getBody(), true);
    $name = is_array($body) ? trim((string)($body['name'] ?? '')) : '';
    if ($name === '') $name = 'Claude';
    if (strlen($name) > 50) $name = substr($name, 0, 50);

    $token = 'wiroc_' . bin2hex(random_bytes(24));
    $this->get('helper')->RunSql(
        "INSERT INTO McpTokens (UserId, name, tokenHash, createdTime) VALUES (:UserId, :name, :tokenHash, NOW())",
        ['UserId' => $_SESSION['userId'], 'name' => $name, 'tokenHash' => hash('sha256', $token)]
    );

    $res = new \stdClass();
    $res->id = (int)$this->get('db')->lastInsertId();
    $res->name = $name;
    $res->token = $token;
    $response->getBody()->write(json_encode($res));
    return $response;
})->setName("postMcpToken");

/**
 * @SWG\Delete(
 *     path="/api/v1/McpTokens/{tokenId}",
 *     description="Delete one of the logged in user's MCP access tokens.",
 *     operationId="deleteMcpToken",
 *     produces={"application/json"},
 *     @SWG\Response(response=200, description="command response"),
 *     security={ {} }
 * )
 */
$app->delete('/api/v1/McpTokens/{tokenId}', function (Request $request, Response $response) {
    $this->get('helper')->RunSql(
        "DELETE FROM McpTokens WHERE id = :id AND UserId = :UserId",
        ['id' => $request->getAttribute('tokenId'), 'UserId' => $_SESSION['userId']]
    );
    $res = new CommandResponse();
    $res->code = 0;
    $res->message = "Token deleted";
    $response->getBody()->write(json_encode($res));
    return $response;
})->setName("deleteMcpToken");

$app->run();

