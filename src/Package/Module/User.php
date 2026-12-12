<?php
namespace Package\Raxon\Account\Module;

use DateTime;
use Defuse\Crypto\Crypto;
use Defuse\Crypto\Exception\BadFormatException;
use Defuse\Crypto\Exception\EnvironmentIsBrokenException;
use Defuse\Crypto\Exception\WrongKeyOrModifiedCiphertextException;
use Defuse\Crypto\Key;
use Exception;
use ErrorException;
use Package\Raxon\Account\Exception\AuthorizationException;
use Raxon\App;
use Raxon\Exception\UrlEmptyException;
use Raxon\Exception\FileWriteException;
use Raxon\Exception\ObjectException;
use Raxon\Module\Core;
use Raxon\Module\File;
use Raxon\Module\Handler;
use Raxon\Node\Module\Node;

class User
{
    const BLOCK_EMAIL_COUNT = 5;
    const BLOCK_PASSWORD_COUNT = 5;

    const BLOCK_DURATION = 60 * 15;

    const TOKEN_DEFUSE_ROUND = 3;
    const REFRESH_TOKEN_DEFUSE_ROUND = 3;

    const ROLE_ADMIN = 'ROLE_ADMIN';
    const ROLE_USER = 'ROLE_USER';
    const ROLE_BACKLOG = 'ROLE_BACKLOG';
    const ROLE_SYSTEM = 'ROLE_SYSTEM';
    const ROLE_DOCUMENTER = 'ROLE_DOCUMENTER';
    const ROLE_TESTER = 'ROLE_TESTER';

    const ROLES_ALLOWED = [
        User::ROLE_ADMIN,
        User::ROLE_USER,
        User::ROLE_BACKLOG,
        User::ROLE_SYSTEM,
        User::ROLE_DOCUMENTER,
        User::ROLE_TESTER
    ];

    /**
     * @throws ErrorException
     * @throws ObjectException
     * @throws FileWriteException
     * @throws Exception
     */
    public static function create(App $object, object $input): bool | array
    {
        $url =  $object->config('project.dir.node') . 'Data/' . 'Account.User' . $object->config('extension.json');
        if(!File::exist($url)){
            //only first user can be created here.
            $node = new Node($object);
            $class = 'Account.Role';
            $role = $node->record($class, $node->role_system(), [
                'where' => [
                    [
                        'attribute' => 'name',
                        'value' => 'ROLE_ADMIN',
                        'operator' => '==='
                    ],
                ]
            ]);
            if(
                property_exists($input, 'password') &&
                property_exists($input, 'password_repeat')
            ){
                if($input->password !== $input->password_repeat){
                    throw new Exception('Passwords do not match');
                }
            }
            if(
                is_array($role) &&
                array_key_exists('node', $role) &&
                is_object($role['node']) &&
                property_exists($role['node'], 'uuid')
            ){
                $time = microtime(true);
                $insert = [
                    'email' => $input->email,
                    'password' => password_hash($input->password, PASSWORD_DEFAULT),
                    'role' => [
                        $role['node']->uuid
                    ],
                    'is' => (object)[
                        'active' => 0, //cannot activate immediately
                        'loggedIn' => null,
                        'created' => $time,
                        'updated' => $time,
                        'deleted' => null
                    ]
                ];
                $class = 'Account.User';
                $response = $node->create($class, $node->role_system(), $insert);
                $time = microtime(true);
                $patch = [
                    'uuid' => $response['node']->uuid,
                    'is' => (object) [
                        'active' => 1,
                        'updated' => $time
                    ]
                ];
                $response = $node->patch($class, $node->role_system(), $patch);
                if(
                    array_key_exists('node', $response) &&
                    is_object($response['node']) &&
                    property_exists($response['node'], 'password')
                ){
                    $response['node']->password = '[redacted]';
                }
                return $response;}
        }
        return false;
    }

    /**
     * @throws ErrorException
     * @throws ObjectException
     * @throws FileWriteException
     * @throws Exception
     */
    public static function login(App $object, object $input): object
    {
        if(!property_exists($input, 'email')){
            throw new ErrorException('E-mail is required.');
        }
        if(!property_exists($input, 'password')){
            throw new ErrorException('Password is required.');
        }
        //no server info available only in current
        $input->ip = (object)[
            'address' => $_SERVER['REMOTE_ADDR'] ?? '0.0.0.0'
        ];
        if(User::is_blocked($object, $input, $user, $logger) === false){
            //maybe add an outputfilter
            //password should become [redacted]
            $verify = password_verify($input->password, $user->password);
            if($verify === false){
                $status = 401;
                Handler::header('Status: ' . $status, $status, true);
                $input->status = UserLogger::STATUS_INVALID_EMAIL_PASSWORD;
                //write is in the log
                $logger = UserLogger::log($object, $input);
                throw new ErrorException('Invalid e-mail-password.');
            } else {
                $input->status = UserLogger::STATUS_SUCCESS;
                $logger = UserLogger::log($object, $input);
            }

            //might need an outputfilter
            $user->password = '[redacted]';
            $user->ip = $input->ip ?? '0.0.0.0';
            $user->token = User::get_token($object, $user);
            $user->refresh_token = User::get_refresh_token($object, $user);
            //write to node in is_blocked

            return (object) [
                'node' => $user,
            ];
        }
        throw new Exception('User Blocked is blocked until: ' . $logger->is->blocked->until . ' with ip address: ' . $logger->ip->address);
    }

    /**
     * @throws FileWriteException
     * @throws ObjectException
     * @throws Exception
     */
    private static function get_token(App $object, object $user): string
    {
        $configuration = Jwt::configuration($object);
        $options = [];
        $options['user'] = $user;
        $token = Jwt::get($object, $configuration, $options);
        $string = $token->toString();
        $url = $object->config('project.dir.data') . 'Account/Jwt.json';
        $cache = $object->data(App::CACHE);
        $config = $cache->get(sha1($url));
        $crypt_url = $config->get('token.crypt_url') ?? null; //future
        if($crypt_url !== null){
            //if you want you can logout everyone from the system by changing the content of crypt_url
            $key = Core::key($crypt_url);
            for($i = 0; $i < User::TOKEN_DEFUSE_ROUND; $i++){
                $string = Crypto::encrypt($string, $key);
            }
            $string = gzencode($string, 9);
            $string = base64_encode($string);
             //around: 1800 chars fits in the 4KB cookie
//            $crypt_compressed = gzencode($crypt_string, 9); //around 1000 chars //json cant handle this data
            return $string;
            //return steps
            /*
            $crypt_decompressed = gzdecode($crypt_compressed);
            $decrypt_string = Crypto::decrypt($crypt_decompressed, $key); //around: 1800 chars fits in the 4KB cookie
            d($decrypt_string);
            */
        } else {
            throw new Exception('property token.crypt_url not set in data/Account/Jwt.json.');
        }
    }

    /**
     * @throws FileWriteException
     * @throws ObjectException
     * @throws Exception
     */
    private static function get_refresh_token(App $object, object $user): string
    {
        $options = [];
        $options['user'] = $user;
        $options['refresh'] = true;
        $configuration = Jwt::configuration($object, $options);
        $token = Jwt::refresh_get($object, $configuration, $options);
        $string = $token->toString();
        $url = $object->config('project.dir.data') . 'Account/Jwt.json';
        $cache = $object->data(App::CACHE);
        $config = $cache->get(sha1($url));

        $crypt_url = $config->get('refresh.token.crypt_url') ?? null;
        if($crypt_url) {
            //if you want you can logout everyone from the system by changing the content of crypt_url
            $key = Core::key($crypt_url);
            for ($i = 0; $i < User::REFRESH_TOKEN_DEFUSE_ROUND; $i++) {
                $string = Crypto::encrypt($string, $key);
            }
            $string = gzencode($string, 9);
            $string = base64_encode($string);
            //around: 1800 chars fits in the 4KB cookie
//            $crypt_compressed = gzencode($crypt_string, 9); //around 1000 chars //json cant handle this data
            return $string;
        } else {
            throw new Exception('property token.crypt_url not set in data/Account/Jwt.json on refresh.token.crypt_url not set in data/Account/Jwt.json.');;
        }
    }

    /**
     * @throws ErrorException
     * @throws ObjectException
     * @throws Exception
     */
    public static function is_blocked(App $object, object $options, null|object &$user=null, null|object &$logger=null): bool
    {
        if(!property_exists($options, 'email')){
            throw new ErrorException('Option email is required.');
        }
        $time = microtime(true);
        $node = new Node($object);
        $class = 'Account.User';
        $record = $node->record(
            $class,
            $node->role_system(),
            [
                'where' => [
                    [
                        'attribute' => 'email',
                        'value' => $object->request('email'),
                        'operator' => '===',
                    ]
                ],
                'relation' => true
            ]
        );
        if(array_key_exists('REMOTE_ADDR', $_SERVER)){
            $ip = $_SERVER['REMOTE_ADDR'];
        } else {
            $ip = '0.0.0.0';
        }
        $input = (object) [
            'email' => $object->request('email'),
            'status' => UserLogger::STATUS_INVALID_EMAIL_PASSWORD,
            'ip' => $ip,
        ];
        if($record === null){
            $status = 401;
            Handler::header('Status: ' . $status, $status, true);
            $log = UserLogger::log($object, $input);
            return false;
        } else {
            //sorted by e-mail ip / status
            $count = UserLogger::count($object, $input);
            if($count >= User::BLOCK_PASSWORD_COUNT){
                $input->status = UserLogger::STATUS_BLOCKED;
                $log = UserLogger::log($object, $input);
                return true;
            }
            if(
                is_array($record) &&
                is_object($record['node'])
            ){
                $key = Core::uuid() . '-' . Core::uuid();
                $patch = (object) [
                    'uuid' => $record['node']->uuid,
                    'is' => (object) [
                        'logged_in' => $time,
                        'logged_in_date' => new DateTime('@' . $time),
                    ],
                    'key' => $key
                ];
                $response = $node->patch($class, $node->role_system(), $patch);
                $record['node']->is->logged_in = $time;
                $record['node']->is->logged_in_date = new DateTime('@' . $time);
                $record['node']->key = $key;
                $user = $record['node'];
            }
            return false;
        }
    }

    /**
     * @throws FileWriteException
     * @throws ObjectException
     * @throws ErrorException
     */
    /*
    public static function token(App $object, $email=''): string
    {
        //get the user from the node list System.User with email=email
        $configuration = Jwt::configuration($object);
        $class = 'Account.User';
        $node = new Node($object);
        $record = $node->record(
            $class,
            $node->role_system(),
            [
                'where' => [
                    [
                        'value' => $email,
                        'attribute' => 'email',
                        'operator' => '==='
                    ],
                    [
                        'value' => 1,
                        'attribute' => 'is.active',
                        'operator' => '>='
                    ]
                ],
                'relation' => true
            ]
        );
        if(!$record || !array_key_exists('node', $record)){
            throw new ErrorException('User not found.');
        }

        $options = [];
        $options['user'] = $record['node'];
        $token = Jwt::get($object, $configuration, $options);
        $token = $token->toString();
        return $token;
    }
    */

    /**
     * @throws ObjectException
     * @throws AuthorizationException
     * @throws FileWriteException
     * @throws Exception
     */
    public static function current(App $object): array
    {
        $options = (object) [
            'token' => ''
        ];
        if($object->request('authorization')){
            $options->token = $object->request('authorization');
        }
        elseif($object->data(App::REQUEST_HEADER . '.' . 'Authorization')){
            $options->token = $object->data(App::REQUEST_HEADER . '.' . 'Authorization');
        }
        elseif(array_key_exists('HTTP_AUTHORIZATION', $_SERVER)){
            $options->token = $_SERVER['HTTP_AUTHORIZATION'];
        }
        elseif(array_key_exists('REDIRECT_HTTP_AUTHORIZATION', $_SERVER)){
            $options->token = $_SERVER['REDIRECT_HTTP_AUTHORIZATION'];
        }
        if(array_key_exists('HTTP_ORIGIN"', $_SERVER)){
            $options->{'frontend-host'} = $_SERVER['HTTP_ORIGIN"'];
        }
        elseif(array_key_exists('HTTP_REFERER', $_SERVER)){
            $options->{'frontend-host'} = $_SERVER['HTTP_REFERER'];
        }
        $user = User::get_by_authorization($object, $options);;
        $data = [];
        $data['node'] = $user;
        return $data;
    }

    /**
     * @throws ObjectException
     * @throws AuthorizationException
     * @throws FileWriteException
     * @throws Exception
     */
    public static function refresh_token(App $object): array
    {
        $options = (object) [
            'token' => ''
        ];
        if($object->request('authorization')){
            $options->token = $object->request('authorization');
        }
        elseif($object->data(App::REQUEST_HEADER . '.' . 'Authorization')){
            $options->token = $object->data(App::REQUEST_HEADER . '.' . 'Authorization');
        }
        elseif(array_key_exists('HTTP_AUTHORIZATION', $_SERVER)){
            $options->token = $_SERVER['HTTP_AUTHORIZATION'];
        }
        elseif(array_key_exists('REDIRECT_HTTP_AUTHORIZATION', $_SERVER)){
            $options->token = $_SERVER['REDIRECT_HTTP_AUTHORIZATION'];
        }
        if(array_key_exists('HTTP_ORIGIN"', $_SERVER)){
            $options->{'frontend-host'} = $_SERVER['HTTP_ORIGIN"'];
        }
        elseif(array_key_exists('HTTP_REFERER', $_SERVER)){
            $options->{'frontend-host'} = $_SERVER['HTTP_REFERER'];
        }
        $options->authorization = $options->token;
        $options->refresh = true;
        $user = User::get_by_authorization($object, $options);;
        $data = [];
        $data['node'] = $user;
        return $data;
    }

    /**
     * @throws AuthorizationException
     * @throws Exception
     */
    public static function get_by_key(App $object, object|null $options=null): null|object
    {
        $item = $object->config('user');
        if($item){
            return $item;
        }
        if(!property_exists($options, 'key')){
            //might  be authorization error
            return null;
        }
        $key = $options->key;
        $class = 'Account.User';
        $node = new Node($object);
        $active_value = 1;
        $active_operator = '>=';
        if(
            property_exists($options, 'active') &&
            property_exists($options->active, 'operator')
        ){
            $active_operator = $options->active->operator;
        }
        if(
            property_exists($options, 'active') &&
            property_exists($options->active, 'value')
        ){
            $active_value = $options->active->value;
        }
        $response = $node->record(
            $class,
            $node->role_system(),
            [
                'where' => [
                    [
                        'attribute' => 'key',
                        'value' => $key,
                        'operator' => '==='
                    ]
                ],
                'relation' => true,
            ]
        );
        if(!$response){
            return null;
        }
        $item = $response['node'] ?? null;
        if(
            property_exists($item->is, 'active')
        ) {
            switch($active_operator){
                case '===' :
                    if($item->is->active !== $active_value){
                        $status = 401;
                        Handler::header('Status: ' . $status, $status, true);
                        throw new AuthorizationException('Account is not active.');
                    }
                case '>=':
                case '>==':
                    if($item->is->active < $active_value){
                        $status = 401;
                        Handler::header('Status: ' . $status, $status, true);
                        throw new AuthorizationException('Account is not active.');
                    }
                default:
                    //nothing
            }
            //nothing
        } else {
            $status = 401;
            Handler::header('Status: ' . $status, $status, true);
            throw new AuthorizationException('Account is not active.');
        }
        if(
            !property_exists($item->is, 'deleted')
        ){
            //nothing
        }
        elseif(
            property_exists($item->is, 'deleted') &&
            $item->is->deleted !== null
        ) {
            $status = 401;
            Handler::header('Status: ' . $status, $status, true);
            throw new AuthorizationException('Account is deleted.');
        }
        if(!property_exists($item, 'role') || empty($item->role)) {
            $status = 401;
            Handler::header('Status: ' . $status, $status, true);
            throw new AuthorizationException('Account has no roles.');
        }
        if($item) {
            $item->password = '[redacted]';
            $item->is->logged_in = microtime(true);
            $item->is->logged_in_date = new DateTime('@' . $item->is->logged_in);
            //no token available
            //no refresh token available
            $object->config('user', $item);
            return $item;
        }
        return null;
    }

    /**
     * @throws AuthorizationException
     * @throws Exception
     */
    public static function get_by_uuid(App $object, object|null $options=null): null|object
    {
        $item = $object->config('user');
        if($item){
            return $item;
        } else {
            if(!property_exists($options, 'uuid')){
                return null;
            }
            $active_value = 1;
            if(
                property_exists($options, 'active') &&
                property_exists($options->active, 'value')
            ){
                $active_value = $options->active->value ?? 1;
            }
            $active_operator = '>=';
            if(
                property_exists($options, 'active') &&
                property_exists($options->active, 'operator')
            ){
                $active_operator = $options->active->operator;
            }
            $uuid = $options->uuid;
//            $uuid = $object->request('user.uuid');
            if(!$uuid){
                return null;
            }
            $class = 'Account.User';
            $node = new Node($object);
            $user = $node->record(
                $class,
                $node->role_system(),
                [
                    'where' => [
                        [
                            'attribute' => 'uuid',
                            'value' => $uuid,
                            'operator' => '==='
                        ]
                    ],
                    'relation' => true
                ]
            );
            if(!$uuid){
                return null;
            }
            $class = 'Account.User';
            $node = new Node($object);
            $user = $node->record(
                $class,
                $node->role_system(),
                [
                    'where' => [
                        [
                            'attribute' => 'uuid',
                            'value' => $uuid,
                            'operator' => '==='
                        ]
                    ],
                    'relation' => true
                ]
            );
            $item = $user['node'] ?? null;
            if(!$item){
                return null;
            }
            if(!property_exists($item, 'is')){
                $status = 401;
                Handler::header('Status: ' . $status, $status, true);
                throw new AuthorizationException('Account missing is statements.');
            }
            if(
                property_exists($item->is, 'active')
            ) {
                switch($active_operator){
                    case '===' :
                        if($item->is->active !== $active_value){
                            $status = 401;
                            Handler::header('Status: ' . $status, $status, true);
                            throw new AuthorizationException('Account is not active.');
                        }
                    case '>=':
                    case '>==':
                        if($item->is->active < $active_value){
                            $status = 401;
                            Handler::header('Status: ' . $status, $status, true);
                            throw new AuthorizationException('Account is not active.');
                        }
                    default:
                        //nothing
                }
                //nothing
            } else {
                $status = 401;
                Handler::header('Status: ' . $status, $status, true);
                throw new AuthorizationException('Account is not active.');
            }
            if(
                !property_exists($item->is, 'deleted')
            ){
                //nothing
            }
            elseif(
                property_exists($item->is, 'deleted') &&
                $item->is->deleted !== null
            ) {
                $status = 401;
                Handler::header('Status: ' . $status, $status, true);
                throw new AuthorizationException('Account is deleted.');
            }
            if(
                property_exists($item, 'role') &&
                is_array($item->role) &&
                array_key_exists(0, $item->role) &&
                is_object($item->role[0]) &&
                property_exists($item->role[0], '#class') &&
                property_exists($item->role[0], 'permission') &&
                is_array($item->role[0]->permission) &&
                array_key_exists(0, $item->role[0]->permission)
            ) {
                //nothing
            } else {
                $status = 401;
                Handler::header('Status: ' . $status, $status, true);
                throw new AuthorizationException('Account has no roles.');
            }
            $item->password = '[redacted]';
            $item->is->logged_in = microtime(true);
            $item->is->logged_in_date = new DateTime('@' . $item->is->logged_in);
            $item->token = User::get_token($object, $item);
            $item->refresh_token = User::get_refresh_token($object, $item);
            $object->config('user', $item);
            return $item;
        }
        /*
        if($item){
            if(empty($item->getIsActive())){
                $status = 401;
                Handler::header('Status: ' . $status, $status, true);
                throw new AuthorizationException('Account is not active.');
            }
            if(!empty($item->getIsDeleted())){
                $status = 401;
                Handler::header('Status: ' . $status, $status, true);
                throw new AuthorizationException('Account is deleted.');
            }
            if(empty($item->getRole())){
                $status = 401;
                Handler::header('Status: ' . $status, $status, true);
                throw new AuthorizationException('Account has no roles.');
            }
            $item->setIsLoggedIn(new DateTime());
            $em->persist($item);
            $em->flush();
            $object->config('user', $item);
            return $item;
        }
        */
        return null;
    }

    /**
     * @throws ObjectException
     * @throws AuthorizationException
     * @throws FileWriteException
     * @throws UrlEmptyException
     * @throws Exception
     */
    public static function get_by_authorization(App $object, object|null $options=null): null|object
    {
        $item = $object->config('user');
        if($item){
            return $item;
        }
        if(property_exists($options, 'token')){
            $options->authorization = $options->token;
        }
        if(!property_exists($options, 'authorization')){
            return null;
        }
        $is_refresh_token = false;
        if(
            property_exists($options, 'refresh') &&
            $options->refresh === true
        ){
            $is_refresh_token = true;
        }
        if(!property_exists($options, 'frontend-host')){
            throw new Exception('-option frontend-host is required.');
        }
        $token = substr($options->authorization , 7);
        $url = $object->config('project.dir.data') . 'Account/Jwt.json';
        $config = $object->parse_read($url, sha1($url));
        if($is_refresh_token){
            $crypt_url = $config->get('refresh.token.crypt_url') ?? null;
        } else {
            $crypt_url = $config->get('token.crypt_url') ?? null;
        }
        if(
            $crypt_url &&
            File::exist($crypt_url)
        ) {
            //if you want you can logout everyone from the system by changing the content of crypt_url
            $key = Core::key($crypt_url);
            $token = User::decrypt_crypt_token($object, $token, $key);
        }
        if(
            !$token ||
            $token === 'null'
        ){
            $input = (object) [
                'ip' => (object)[
                    'address' => $_SERVER['REMOTE_ADDR'] ?? '0.0.0.0'
                ],
                'token' => $token ?? null,
                'status' => 'You don\'t have permission to access this resource. (Error: Token is not provided.)'
            ];
            $logger = TokenLogger::log($object, $input);
            throw new AuthorizationException('Please provide a valid token...');
        }
        if($is_refresh_token){
//            $token_unencrypted = Jwt::decryptRefreshToken($object, $token);
            $token_unencrypted = Jwt::decrypt_refresh_token($object, $token);
        } else {
//            $token_unencrypted = Jwt::decryptToken($object, $token);
            $token_unencrypted = Jwt::decrypt_token($object, $token);
        }
        $claims = $token_unencrypted->claims();
        if($claims->has('user')) {
            $user_claim = (object) $claims->get('user');
            if(!property_exists($user_claim, 'uuid')){
                return null;
            }
            $uuid = $user_claim->uuid;
            $active_value = 1;
            $active_operator = '>=';
            if(
                property_exists($options, 'active') &&
                property_exists($options->active, 'operator')
            ){
                $active_operator = $options->active->operator;
            }
            if(
                property_exists($options, 'active') &&
                property_exists($options->active, 'value')
            ){
                $active_value = $options->active->value;
            }
            if(!$uuid){
                return null;
            }
            $class = 'Account.User';
            $node = new Node($object);
            $user = $node->record(
                $class,
                $node->role_system(),
                [
                    'where' => [
                        [
                            'attribute' => 'uuid',
                            'value' => $uuid,
                            'operator' => '==='
                        ]
                    ],
                    'relation' => true
                ]
            );
            $item = $user['node'];
            if(!property_exists($item, 'is')){
                $status = 401;
                Handler::header('Status: ' . $status, $status, true);
                throw new AuthorizationException('Account missing is statements.');
            }
            if(
                property_exists($item->is, 'active')
            ) {
                switch($active_operator){
                    case '===' :
                        if($item->is->active !== $active_value){
                            $status = 401;
                            Handler::header('Status: ' . $status, $status, true);
                            throw new AuthorizationException('Account is not active.');
                        }
                    case '>=':
                    case '>==':
                        if($item->is->active < $active_value){
                            $status = 401;
                            Handler::header('Status: ' . $status, $status, true);
                            throw new AuthorizationException('Account is not active.');
                        }
                    default:
                        //nothing
                }
                //nothing
            } else {
                $status = 401;
                Handler::header('Status: ' . $status, $status, true);
                throw new AuthorizationException('Account is not active.');
            }
            if(
                !property_exists($item->is, 'deleted')
            ){
                //nothing
            }
            elseif(
                property_exists($item->is, 'deleted') &&
                $item->is->deleted !== null
            ) {
                $status = 401;
                Handler::header('Status: ' . $status, $status, true);
                throw new AuthorizationException('Account is deleted.');
            }
            if(
                property_exists($item, 'role') &&
                is_array($item->role) &&
                array_key_exists(0, $item->role) &&
                is_object($item->role[0]) &&
                property_exists($item->role[0], '#class') &&
                property_exists($item->role[0], 'permission') &&
                is_array($item->role[0]->permission) &&
                array_key_exists(0, $item->role[0]->permission)
            ) {
                //nothing
            } else {
                $status = 401;
                Handler::header('Status: ' . $status, $status, true);
                throw new AuthorizationException('Account has no roles.');
            }
            $item->password = '[redacted]';
            $item->is->logged_in = microtime(true);
            $item->is->logged_in_date = new DateTime('@' . $item->is->logged_in);
            if($is_refresh_token){
                $item->token = User::get_token($object, $item);
            } else {
                $item->token = $token;
            }
            $item->refresh_token = User::get_refresh_token($object, $item);
            $object->config('user', $item);
            return $item;
        }
        return null;
    }

    /**
     * @throws AuthorizationException
     */
    public static function decrypt_crypt_token($object, $token, $key){
        if (strlen($token) >= 1 && $token !== 'null') {
            try {
                $token = base64_decode($token); // around 5900 still doesn't fit in the 4KB cookie so its in localstorage which should be subdomain level specific and around 5 MB
                $token = gzdecode($token);
                for ($i = 0; $i < User::TOKEN_DEFUSE_ROUND; $i++) {
                    $token = Crypto::decrypt($token, $key); //around: 7650 chars doesn't fit in the 4KB cookie
                }
            } catch (Exception|ErrorException $e) {
                $input = (object)[
                    'ip' => (object)[
                        'address' => $_SERVER['REMOTE_ADDR'] ?? '0.0.0.0'
                    ],
                    'token' => $token,
                    'status' => 'You don\'t have permission to access this resource. (Error: ' . $e->getMessage() . ' Line: ' . $e->getLine() . ' File:' . $e->getFile() . ')'
                ];
                try {
                    $logger = TokenLogger::log($object, $input);
                }
                catch (Exception|ErrorException $e) {

                }
                //need frontend-host as header
                throw new AuthorizationException($input->status);
            }
        }
        return $token;
    }

    /**
     * @throws ObjectException
     * @throws Exception
     */
    public static function list(App $object, array $roles_allowed=[]): array
    {
        $list = [];
        $node = new Node($object);
        $class = 'Account.User';
        $role_system = $node->role_system();
        $limit = 100;
        $count = $node->count($class, $role_system);
        $page_count = 1;
        if($limit > 0){
            $page_count = ceil($count / $limit);
        }
        $sort = $object->request('sort');
        if(empty($sort)){
            $sort = [
                'uuid' => 'ASC'
            ];
        }
        $filter = $object->request('filter');
        if(empty($filter)){
            $filter = [];
        }
        elseif(!is_array($filter)){
            throw new Exception('Filter must be an array.');
        }
        for($page = 1; $page <= $page_count; $page++){
            $response = $node->list($class, $role_system, [
                "relation" => true,
                'sort' => $sort,
                'filter' => $filter,
                'limit' =>  $limit,
                'page' => $page
            ]);
            if(
                $response !== null &&
                is_array($response) &&
                array_key_exists('list', $response)
            ){
                foreach($response['list'] as $nr => $user){
                    foreach($user->role as $user_role){
                        if(in_array($user_role->name, $roles_allowed, true)){
                            $user->password = '[redacted]';
                            $list[] = $user;
                        }
                        /*
                        if(in_array($user_role->name, self::ROLES_ALLOWED, true)){
                            $user->password = '[redacted]';
                            $list[] = $user;
                        }
                        */
                    }
                }
            }
        }
        return $list;
    }

}