<?php

namespace App\Console\Commands;

use App\Models\Assessment;
use App\Models\AssessmentItem;
use App\Models\CanvasItemMapping;
use App\Models\Course;
use App\Models\CourseLink;
use App\Models\Question;
use App\Models\Topic;
use App\Models\TopicResource;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

/**
 * Idempotently links and populates Ashesi semester courses (CS341 B & C, CS222, CS313,
 * CS330, SOAN311) with topics, Klenam reading-quiz imports, multi-difficulty practice
 * questions, study resources, and Canvas assignment mappings so cloud deployments (Railway)
 * work out of the box without manual seeding.
 */
class SeedAshesiCourses extends Command
{
    protected $signature = 'learnloop:seed-ashesi';

    protected $description = 'Ensure Ashesi Canvas courses, topics, questions, resources, and mappings exist';

    public function handle(): int
    {
        $author = User::whereIn('role', ['admin', 'lecturer'])->orderBy('id')->first()
            ?? User::firstOrCreate(
                ['email' => 'admin@learnloop.test'],
                [
                    'name' => 'Admin',
                    'password' => Hash::make((string) env('DEMO_PASSWORD', bin2hex(random_bytes(16)))),
                ]
            );

        if ($author->role === 'student') {
            $author->forceFill(['role' => 'admin'])->save();
        }

        $klenamDir = database_path('fixtures/klenam');

        foreach ($this->courseSpecs($klenamDir) as $spec) {
            $course = $this->ensureCourse($spec['canvas_course_id'], $spec['name'], $spec['code']);
            $topicIdsByName = [];

            foreach ($spec['topics'] as $tSpec) {
                $topic = Topic::firstOrCreate(
                    ['course_id' => $course->id, 'name' => $tSpec['name']],
                    [
                        'description' => $tSpec['description'],
                        'learning_outcomes' => $tSpec['outcomes'],
                        'status' => 'active',
                    ]
                );
                $topicIdsByName[$topic->name] = $topic->id;

                if ($topic->resources()->count() === 0) {
                    foreach ($tSpec['resources'] as $idx => [$kind, $title, $url, $note]) {
                        TopicResource::create([
                            'topic_id' => $topic->id,
                            'kind' => $kind,
                            'title' => $title,
                            'url' => $url,
                            'note' => $note,
                            'status' => 'published',
                            'source' => 'lecturer',
                            'position' => $idx + 1,
                            'added_by' => $author->id,
                        ]);
                    }
                }

                $existingTexts = Question::where('topic_id', $topic->id)
                    ->pluck('question_text')
                    ->map(fn ($t) => mb_strtolower(trim((string) $t)))
                    ->flip();

                foreach ($tSpec['questions'] as $qData) {
                    $norm = mb_strtolower(trim($qData['question_text']));
                    if ($existingTexts->has($norm)) {
                        continue;
                    }
                    Question::create($qData + [
                        'topic_id' => $topic->id,
                        'status' => 'active',
                        'created_by' => $author->id,
                    ]);
                    $existingTexts[$norm] = true;
                }

                $practice = Assessment::firstOrCreate(
                    [
                        'course_id' => $course->id,
                        'assessment_type' => 'practice',
                        'title' => "{$topic->name} practice",
                    ],
                    [
                        'topic_id' => $topic->id,
                        'status' => 'open',
                        'created_by' => $author->id,
                    ]
                );

                $activeIds = Question::where('topic_id', $topic->id)
                    ->where('status', 'active')
                    ->orderBy('id')
                    ->pluck('id')
                    ->all();
                $currentIds = $practice->items()->pluck('question_id')->all();
                $pos = (int) $practice->items()->max('position');
                foreach ($activeIds as $qid) {
                    if (! in_array($qid, $currentIds, true)) {
                        $pos++;
                        AssessmentItem::create([
                            'assessment_id' => $practice->id,
                            'question_id' => $qid,
                            'position' => $pos,
                        ]);
                    }
                }
            }

            foreach ($spec['mappings'] as [$assignmentId, $topicName, $difficulty, $sourceGroup]) {
                $topicId = $topicIdsByName[$topicName] ?? null;
                if ($topicId === null) {
                    continue;
                }
                $exists = CanvasItemMapping::where('course_id', $course->id)
                    ->where('canvas_assignment_id', $assignmentId)
                    ->where('canvas_criterion_id', '')
                    ->exists();
                if (! $exists) {
                    CanvasItemMapping::create([
                        'course_id' => $course->id,
                        'canvas_assignment_id' => $assignmentId,
                        'canvas_criterion_id' => '',
                        'topic_id' => $topicId,
                        'difficulty' => $difficulty,
                        'source_group' => $sourceGroup,
                        'mapped_by' => $author->id,
                    ]);
                    DB::table('mapping_changes')->insert([
                        'course_id' => $course->id,
                        'canvas_assignment_id' => $assignmentId,
                        'canvas_criterion_id' => '',
                        'old_topic_id' => null,
                        'new_topic_id' => $topicId,
                        'old_difficulty' => null,
                        'new_difficulty' => $difficulty,
                        'old_source_group' => null,
                        'new_source_group' => $sourceGroup,
                        'changed_by' => $author->id,
                        'created_at' => now(),
                    ]);
                }
            }
        }

        $this->info('Ashesi courses, topics, practice sets, study resources, and Canvas mappings are ready.');

        return self::SUCCESS;
    }

    private function ensureCourse(string $canvasCourseId, string $name, string $preferredCode): Course
    {
        $link = CourseLink::with('course')->where('canvas_course_id', $canvasCourseId)->first();
        if ($link?->course !== null) {
            return $link->course;
        }

        $code = Course::where('code', $preferredCode)->exists()
            ? "{$preferredCode}-{$canvasCourseId}"
            : $preferredCode;

        return DB::transaction(function () use ($canvasCourseId, $name, $code) {
            $course = Course::create(['name' => $name, 'code' => $code]);
            CourseLink::create(['course_id' => $course->id, 'canvas_course_id' => $canvasCourseId]);

            return $course;
        });
    }

    /** @return list<array<string, mixed>> */
    private function loadKlenamJson(string $path): array
    {
        if (! is_file($path)) {
            return [];
        }

        $rows = json_decode((string) file_get_contents($path), true);
        if (! is_array($rows)) {
            return [];
        }

        $out = [];
        $letters = ['a', 'b', 'c', 'd', 'e', 'f'];
        foreach ($rows as $row) {
            if (! is_array($row)) {
                continue;
            }
            $text = trim((string) ($row['question'] ?? ''));
            $opts = array_values(array_filter(array_map(fn ($o) => trim((string) $o), (array) ($row['options'] ?? []))));
            $ans = strtolower(trim((string) ($row['answer'] ?? 'a')));
            $idx = strlen($ans) === 1 && ctype_alpha($ans) ? ord($ans) - ord('a') : 0;
            if ($text === '' || count($opts) < 2 || $idx < 0 || $idx >= count($opts)) {
                continue;
            }
            $ids = array_slice($letters, 0, count($opts));
            $out[] = [
                'question_type' => 'mcq',
                'question_text' => $text,
                'difficulty' => in_array($row['difficulty'] ?? 'medium', ['easy', 'medium', 'hard'], true) ? $row['difficulty'] : 'medium',
                'max_marks' => (string) ($row['marks'] ?? 1),
                'answer_data' => [
                    'options' => array_map(fn ($id, $t) => ['id' => $id, 'text' => $t], $ids, $opts),
                    'correct_option_ids' => [$ids[$idx]],
                ],
                'explanation' => $row['explanation'] ?? null,
                'source' => 'klenam',
            ];
        }

        return $out;
    }

    /** @return array<string, mixed> */
    private function q(string $text, array $opts, string $correct, string $diff, int $marks, string $exp): array
    {
        $ids = ['a', 'b', 'c', 'd'];
        $options = [];
        foreach ($opts as $i => $optText) {
            $options[] = ['id' => $ids[$i], 'text' => $optText];
        }

        return [
            'question_type' => 'mcq',
            'question_text' => $text,
            'difficulty' => $diff,
            'max_marks' => (string) $marks,
            'answer_data' => [
                'options' => $options,
                'correct_option_ids' => [strtolower($correct)],
            ],
            'explanation' => $exp,
            'source' => 'lecturer',
        ];
    }

    /** @return list<array<string, mixed>> */
    private function webTechTopics(string $klenamDir): array
    {
        return [
            [
                'name' => 'PHP Basics',
                'description' => 'PHP variables, operators, strings, constants, superglobals, and automatic type conversion.',
                'outcomes' => ['Distinguish assignment and comparison operators in PHP', 'Use string concatenation, variable naming rules, and scope safely'],
                'resources' => [
                    ['video', 'PHP Programming Language Tutorial – Full Course (freeCodeCamp)', 'https://www.youtube.com/watch?v=OK_JCtrrv-c', 'Watch the Variables, Data Types, Strings, and Operators sections first.'],
                    ['reading', 'PHP Language Reference: Variables & Operators (PHP Manual)', 'https://www.php.net/manual/en/langref.php', 'Official reference with examples for variables, types, and operators.'],
                ],
                'questions' => $this->loadKlenamJson($klenamDir.'/php-basics-reading-quiz.json'),
            ],
            [
                'name' => 'PHP Arrays',
                'description' => 'Indexed, associative, and multidimensional arrays, array iteration, and built-in array functions.',
                'outcomes' => ['Create and traverse indexed, associative, and nested PHP arrays', 'Apply core PHP array functions to sort, count, and transform data'],
                'resources' => [
                    ['video', 'PHP Arrays Tutorial – Indexed, Associative & Multidimensional', 'https://www.youtube.com/watch?v=T6s6c1Q9kU8', 'Step-by-step walkthrough of PHP array syntax and iteration.'],
                    ['reading', 'Arrays in PHP (Official PHP Manual)', 'https://www.php.net/manual/en/language.types.array.php', 'Covers `=>` syntax, appending with `[]`, and multidimensional access.'],
                ],
                'questions' => $this->loadKlenamJson($klenamDir.'/lesson-15-php-arrays-reading-quiz.json'),
            ],
            [
                'name' => 'Practical PHP',
                'description' => 'Formatted output with printf/sprintf, date and time handling, file reading/writing, and system calls.',
                'outcomes' => ['Format strings and numbers accurately with printf conversion specifiers', 'Read, write, and lock files safely using fopen, fgets, fread, and fwrite'],
                'resources' => [
                    ['video', 'Working with Files System in PHP – Full Guide', 'https://www.youtube.com/watch?v=Z40F2497c1E', 'Covers reading lines, file modes (`r`, `w`, `a`), and safe file handling.'],
                    ['reading', 'Filesystem Functions & printf Reference (PHP Manual)', 'https://www.php.net/manual/en/ref.filesystem.php', 'Check `fopen` modes, `fgets`, and `printf` format specifiers.'],
                ],
                'questions' => $this->loadKlenamJson($klenamDir.'/lesson-16-practical-php-reading-quiz.json'),
            ],
            [
                'name' => 'Intro to MySQL',
                'description' => 'Relational tables, SQL data types, indexes, primary keys, and querying with SELECT, DISTINCT, WHERE, and ORDER BY.',
                'outcomes' => ['Inspect and design MySQL tables with appropriate column types and indexes', 'Write SELECT queries using DISTINCT, WHERE, LIKE, and LIMIT'],
                'resources' => [
                    ['video', 'MySQL Tutorial for Beginners – Full Course (freeCodeCamp)', 'https://www.youtube.com/watch?v=7S_tz1z_5bA', 'Covers creating databases/tables, SELECT, DISTINCT, WHERE, and indexes.'],
                    ['reading', 'MySQL 8.4 Tutorial (Official MySQL Documentation)', 'https://dev.mysql.com/doc/refman/8.4/en/tutorial.html', 'Hands-on walkthrough of `USE`, `DESCRIBE`, table creation, and queries.'],
                ],
                'questions' => $this->loadKlenamJson($klenamDir.'/lesson-17-intro-to-mysql-reading-quiz.json'),
            ],
            [
                'name' => 'MySQL & PHP Integration',
                'description' => 'Connecting PHP applications to MySQL using PDO/mysqli and prepared statements.',
                'outcomes' => ['Execute parameterized SQL queries from PHP safely', 'Handle query results and database errors'],
                'resources' => [
                    ['video', 'PHP PDO & MySQL Crash Course (Traversy Media)', 'https://www.youtube.com/watch?v=kEW6f7Pilc4', 'Covers PDO connections, prepared statements, and fetching rows.'],
                    ['reading', 'PDO – PHP Data Objects (Official PHP Manual)', 'https://www.php.net/manual/en/book.pdo.php', 'Official reference for prepared statements and parameter binding.'],
                ],
                'questions' => [
                    $this->q('Why should prepared statements be used instead of concatenating user input into SQL strings?', ['They compress database tables', 'They separate SQL structure from data to prevent SQL injection', 'They bypass database authentication', 'They convert MySQL into NoSQL'], 'b', 'medium', 2, 'Prepared statements bind user input as parameters rather than executable SQL syntax.'),
                    $this->q('Which PDO method prepares an SQL statement with placeholders for execution?', ['$pdo->query()', '$pdo->exec()', '$pdo->prepare()', '$pdo->connect()'], 'c', 'easy', 2, '$pdo->prepare() compiles the SQL template before binding values.'),
                    $this->q('Which PDO fetch mode returns each database row as an associative array indexed by column name?', ['PDO::FETCH_NUM', 'PDO::FETCH_ASSOC', 'PDO::FETCH_COLUMN', 'PDO::FETCH_BOUND'], 'b', 'easy', 1, 'PDO::FETCH_ASSOC keys each returned array by column name.'),
                    $this->q('After inserting a row into a table with an `AUTO_INCREMENT` primary key, which PDO method retrieves the newly generated ID?', ['$pdo->lastInsertId()', '$pdo->rowCount()', '$pdo->getAutoKey()', '$pdo->nextId()'], 'a', 'easy', 1, '`$pdo->lastInsertId()` returns the ID of the last inserted row on that connection.'),
                    $this->q('Why should database transactions (`beginTransaction`, `commit`, `rollBack`) wrap multi-step updates like transferring funds?', ['They make SQL case-sensitive', 'They ensure atomicity so either all related queries succeed together or none take effect', 'They skip foreign-key checks', 'They store tables in browser cookies'], 'b', 'hard', 3, 'Transactions guarantee ACID atomicity so partial failures leave data consistent.'),
                    $this->q('What happens if a PHP script interpolates `$_GET["id"]` directly into `"SELECT * FROM users WHERE id = " . $_GET["id"]`?', ['PHP automatically adds prepared-statement bindings', 'An attacker can supply `1 OR 1=1` to perform SQL injection and read unauthorized rows', 'MySQL refuses all SELECT queries', 'The browser blocks the HTTP request'], 'b', 'medium', 2, 'Direct string concatenation lets untrusted input alter the SQL query structure.'),
                ],
            ],
            [
                'name' => 'Sessions, Authentication & Web Security',
                'description' => 'HTTP cookies, PHP sessions, password hashing, XSS, CSRF, and secure authentication.',
                'outcomes' => ['Manage stateful sessions and password hashing securely', 'Defend web apps against XSS and CSRF attacks'],
                'resources' => [
                    ['video', 'Web Security Fundamentals – XSS, CSRF & SQLi Explained', 'https://www.youtube.com/watch?v=ciNHn38EyRc', 'Clear breakdown of common web vulnerabilities and defenses.'],
                    ['reading', 'OWASP Top 10 & Secure Password Storage Cheat Sheet', 'https://cheatsheetseries.owasp.org/', 'Practical checklists for authentication, session management, and XSS prevention.'],
                ],
                'questions' => [
                    $this->q('Which PHP function safely hashes a user password using a strong one-way algorithm?', ['md5()', 'sha1()', 'password_hash()', 'base64_encode()'], 'c', 'easy', 2, 'password_hash() uses bcrypt/Argon2 with automatic salting.'),
                    $this->q('Escaping untrusted output with htmlspecialchars() primarily defends against which attack?', ['Cross-Site Scripting (XSS)', 'SQL Injection', 'ARP Spoofing', 'Port Scanning'], 'a', 'medium', 2, 'Encoding HTML special characters stops injected scripts from executing in the browser.'),
                    $this->q('Which PHP function verifies a plaintext login password against a hash produced by `password_hash()`?', ['password_equals()', 'password_verify()', 'hash_check()', 'md5_verify()'], 'b', 'easy', 1, '`password_verify($password, $hash)` extracts the salt/cost from the hash and compares in constant time.'),
                    $this->q('What does setting the `HttpOnly` flag on a session cookie protect against?', ['SQL injection on the database server', 'Client-side JavaScript (`document.cookie`) stealing the session cookie during an XSS attack', 'Server disk failure', 'DNS domain expiration'], 'b', 'medium', 2, '`HttpOnly` hides the cookie from `document.cookie` in browser scripts.'),
                    $this->q('How does a CSRF (Cross-Site Request Forgery) token protect authenticated state-changing `POST` requests?', ['It compresses form uploads', 'A malicious third-party site cannot read or guess the user’s secret per-session CSRF token required by the server', 'It disables HTTPS certificates', 'It hashes the user’s email address'], 'b', 'hard', 3, 'Because of the Same-Origin Policy, another origin cannot read the victim’s CSRF token even though cookies are sent automatically.'),
                    $this->q('Why must `session_regenerate_id(true)` be called immediately after a user logs in successfully?', ['To prevent session fixation attacks where an attacker pre-set the pre-login session ID', 'To delete the user’s database row', 'To clear CSS stylesheets', 'To switch HTTP to FTP'], 'a', 'hard', 3, 'Rotating the session identifier on privilege change invalidates any pre-login ID known to an attacker.'),
                ],
            ],
            [
                'name' => 'Laravel MVC, Models & REST',
                'description' => 'RESTful routing, controllers, Eloquent models, migrations, and authentication in Laravel.',
                'outcomes' => ['Define routes, controllers, and Eloquent relationships in Laravel', 'Design clean REST endpoints'],
                'resources' => [
                    ['video', 'Laravel From Scratch – Routing, MVC & Eloquent (Laracasts / YouTube)', 'https://www.youtube.com/watch?v=MYyJ4PuL4pY', 'Covers routes, controllers, migrations, Eloquent models, and auth.'],
                    ['reading', 'Laravel 12 Official Documentation – Getting Started & Eloquent', 'https://laravel.com/docs/12.x', 'Read Routing, Controllers, and Eloquent ORM sections.'],
                ],
                'questions' => [
                    $this->q('In Laravel MVC, which layer is responsible for interacting with a database table as PHP objects?', ['Blade View', 'Route Middleware', 'Eloquent Model', 'Vite Manifest'], 'c', 'easy', 2, 'Eloquent models represent database tables and handle queries and relationships.'),
                    $this->q('Which HTTP method is conventionally used in REST to update part of an existing resource?', ['GET', 'PATCH', 'DELETE', 'OPTIONS'], 'b', 'medium', 2, 'PATCH applies partial modifications to a resource.'),
                    $this->q('Which Artisan command runs all pending database migrations in Laravel?', ['php artisan db:drop', 'php artisan migrate', 'php artisan route:list', 'php artisan serve'], 'b', 'easy', 1, '`php artisan migrate` executes pending schema migrations.'),
                    $this->q('What HTTP status code should a REST API return when a newly created resource succeeds on `POST`?', ['201 Created', '204 No Content', '401 Unauthorized', '422 Unprocessable Content'], 'a', 'easy', 1, '`201 Created` indicates that a new resource was created successfully.'),
                    $this->q('In Eloquent, what problem is solved by eager loading (`Course::with("topics")->get()`) instead of querying `$course->topics` inside a loop?', ['The N+1 query problem', 'Cross-Site Scripting', 'Port exhaustion', 'Hash collision'], 'a', 'medium', 2, 'Eager loading fetches related rows in 2 queries total instead of 1 + N queries.'),
                    $this->q('Why does Eloquent guard against Mass Assignment vulnerabilities via `$fillable` (or `$guarded`) on models?', ['To prevent clients from overwriting sensitive columns like `role` or `is_admin` by passing unexpected request fields into `Model::create()`', 'To limit table names to 8 characters', 'To disable JSON serialization', 'To force SQLite in production'], 'a', 'hard', 3, 'Whitelisting `$fillable` attributes ensures untrusted request payloads cannot mutate privileged columns.'),
                ],
            ],
        ];
    }

    /** @return list<array<string, mixed>> */
    private function courseSpecs(string $klenamDir): array
    {
        $wtTopics = $this->webTechTopics($klenamDir);

        return [
            [
                'canvas_course_id' => '3874',
                'name' => 'Web Technologies (Section B)',
                'code' => 'CS341',
                'topics' => $wtTopics,
                'mappings' => [
                    ['78234', 'PHP Basics', 'medium', 'canvas'],
                    ['78236', 'PHP Arrays', 'medium', 'canvas'],
                    ['78238', 'Practical PHP', 'medium', 'canvas'],
                    ['78576', 'Intro to MySQL', 'medium', 'canvas'],
                    ['78596', 'MySQL & PHP Integration', 'medium', 'canvas'],
                    ['78792', 'Sessions, Authentication & Web Security', 'medium', 'canvas'],
                    ['79276', 'Sessions, Authentication & Web Security', 'hard', 'canvas'],
                    ['79270', 'Laravel MVC, Models & REST', 'medium', 'canvas'],
                    ['79385', 'Laravel MVC, Models & REST', 'medium', 'canvas'],
                    ['79388', 'Laravel MVC, Models & REST', 'hard', 'canvas'],
                    ['79531', 'Laravel MVC, Models & REST', 'hard', 'canvas'],
                ],
            ],
            [
                'canvas_course_id' => '3880',
                'name' => 'Web Technologies (Section C)',
                'code' => 'CS341-C',
                'topics' => $wtTopics,
                'mappings' => [
                    ['78233', 'PHP Basics', 'medium', 'canvas'],
                    ['78235', 'PHP Arrays', 'medium', 'canvas'],
                    ['78237', 'Practical PHP', 'medium', 'canvas'],
                    ['78594', 'Intro to MySQL', 'medium', 'canvas'],
                    ['78595', 'MySQL & PHP Integration', 'medium', 'canvas'],
                    ['78794', 'Sessions, Authentication & Web Security', 'medium', 'canvas'],
                    ['79275', 'Sessions, Authentication & Web Security', 'hard', 'canvas'],
                    ['79272', 'Laravel MVC, Models & REST', 'medium', 'canvas'],
                    ['79384', 'Laravel MVC, Models & REST', 'medium', 'canvas'],
                    ['79389', 'Laravel MVC, Models & REST', 'hard', 'canvas'],
                    ['79530', 'Laravel MVC, Models & REST', 'hard', 'canvas'],
                ],
            ],
            [
                'canvas_course_id' => '3852',
                'name' => 'Data Structures & Algorithms',
                'code' => 'CS222',
                'topics' => [
                    [
                        'name' => 'Python Primer & OOP for DSA',
                        'description' => 'Python syntax review, classes, inheritance, encapsulation, and abstract data types.',
                        'outcomes' => ['Design clean object-oriented classes for data structures', 'Apply inheritance and operator overloading in Python'],
                        'resources' => [
                            ['video', 'Data Structures & Algorithms in Python – Full Course (freeCodeCamp)', 'https://www.youtube.com/watch?v=pkYVOmU3MgA', 'Start with the Python refresher and ADT chapters.'],
                            ['reading', 'Python Classes & OOP Tutorial (Official Python Docs)', 'https://docs.python.org/3/tutorial/classes.html', 'Covers `__init__`, methods, and inheritance.'],
                        ],
                        'questions' => [
                            $this->q('What is the main difference between an Abstract Data Type (ADT) and a Data Structure?', ['An ADT specifies operations/behavior while a data structure provides the concrete implementation', 'An ADT only stores integers', 'A data structure has no time complexity', 'They are unrelated concepts'], 'a', 'medium', 2, 'An ADT defines what operations exist; the data structure defines how they are implemented in memory.'),
                            $this->q('In Python OOP, which special method initializes a newly created object instance?', ['__new_class__()', '__init__()', '__start__()', '__main__()'], 'b', 'easy', 2, '__init__ sets up instance attributes on construction.'),
                            $this->q('Which Python keyword defines a subclass that inherits from a parent class?', ['class Child extends Parent:', 'class Child(Parent):', 'class Child : Parent', 'inherit Child from Parent'], 'b', 'easy', 1, 'Python passes parent classes in parentheses: `class Child(Parent):`.'),
                            $this->q('What is the result of `len({1, 2, 2, 3})` in Python?', ['4', '3', '2', 'TypeError'], 'b', 'easy', 1, 'A Python set stores unique elements only, leaving {1, 2, 3} of length 3.'),
                            $this->q('Which dunder method lets custom Python objects respond to the `+` operator?', ['__plus__', '__add__', '__sum__', '__concat__'], 'b', 'medium', 2, '`__add__(self, other)` implements the binary `+` operator.'),
                            $this->q('Why can appending to a dynamic Python `list` achieve O(1) amortized time even though resizing copies all n elements?', ['Python lists never resize in memory', 'Geometric capacity growth (e.g. doubling) makes expensive copies exponentially rare across n appends', 'The OS moves pointers without copying bytes', 'Lists are stored as singly linked lists'], 'b', 'hard', 3, 'Doubling capacity means total copy work over n appends is a geometric series bounded by O(n), or O(1) amortized per append.'),
                        ],
                    ],
                    [
                        'name' => 'Algorithm Analysis & Big-O',
                        'description' => 'Asymptotic notation (Big-O, Omega, Theta), growth rates, and worst-case runtime analysis.',
                        'outcomes' => ['Determine time and space complexity of loops and recursive algorithms', 'Compare asymptotic growth rates'],
                        'resources' => [
                            ['video', 'Big-O Notation – Full Course (freeCodeCamp)', 'https://www.youtube.com/watch?v=Mo4vesaut8g', 'Visual intuition for O(1), O(log n), O(n), O(n log n), and O(n²).'],
                            ['reading', 'Problem Solving with Algorithms and Data Structures – Analysis (Runestone)', 'https://runestone.academy/ns/books/published/pythonds/AlgorithmAnalysis/toctree.html', 'Interactive textbook chapter with self-check questions.'],
                        ],
                        'questions' => [
                            $this->q('What is the worst-case time complexity of binary search on a sorted array of n elements?', ['O(1)', 'O(log n)', 'O(n)', 'O(n log n)'], 'b', 'easy', 2, 'Each comparison halves the remaining search interval.'),
                            $this->q('If an algorithm performs 3n² + 10n + 50 operations, what is its tight Big-O classification?', ['O(n)', 'O(n log n)', 'O(n²)', 'O(2^n)'], 'c', 'medium', 3, 'Lower-order terms and constant factors are dropped as n grows large.'),
                            $this->q('What is the worst-case time complexity of accessing an array element by index `arr[i]`?', ['O(1)', 'O(log n)', 'O(n)', 'O(n²)'], 'a', 'easy', 1, 'Contiguous memory address arithmetic computes `base + i * size` in constant time.'),
                            $this->q('An algorithm with nested loops `for i in range(n): for j in range(n):` performs constant work inside. What is its time complexity?', ['O(n)', 'O(n log n)', 'O(n²)', 'O(2^n)'], 'c', 'easy', 1, 'n iterations times n inner iterations performs n² constant-time steps.'),
                            $this->q('Which growth function grows the SLOWEST as n approaches infinity?', ['n log n', 'n^1.5', 'log²(n)', '2^n'], 'c', 'medium', 2, 'Any power of log(n) grows asymptotically slower than any positive polynomial power of n.'),
                            $this->q('Using the Master Theorem, what is the solution to the recurrence T(n) = 2T(n/2) + O(n)?', ['O(n)', 'O(n log n)', 'O(n²)', 'O(log n)'], 'b', 'hard', 3, 'Here a=2, b=2, so n^(log_b a) = n^1 matches f(n) = Θ(n) (Case 2), giving Θ(n log n).'),
                        ],
                    ],
                    [
                        'name' => 'Linear Structures, Trees & Sorting',
                        'description' => 'Stacks, queues, linked lists, recursion, trees, hash tables, and sorting algorithms.',
                        'outcomes' => ['Choose between arrays, linked lists, stacks, queues, and trees', 'Trace sorting and traversal algorithms'],
                        'resources' => [
                            ['video', 'Stacks, Queues, Linked Lists & Trees Visually Explained (Abdul Bari)', 'https://www.youtube.com/watch?v=RBSGKlAvoiM', 'Step-by-step diagrams of pointer operations and traversals.'],
                            ['reading', 'VisuAlgo – Interactive Data Structure & Sorting Visualizations', 'https://visualgo.net/en', 'Step through linked lists, BSTs, heaps, and sorting interactively.'],
                        ],
                        'questions' => [
                            $this->q('Which data structure follows the Last-In, First-Out (LIFO) principle?', ['Queue', 'Stack', 'Breadth-First Graph', 'Hash Map'], 'b', 'easy', 2, 'A stack pushes and pops from the same top end (LIFO).'),
                            $this->q('Which traversal of a Binary Search Tree visits keys in non-decreasing sorted order?', ['Pre-order', 'Post-order', 'In-order', 'Level-order'], 'c', 'medium', 3, 'In-order visits Left → Node → Right, producing sorted order in a BST.'),
                            $this->q('Which data structure processes elements in First-In, First-Out (FIFO) order?', ['Stack', 'Queue', 'Binary Heap', 'AVL Tree'], 'b', 'easy', 1, 'A queue enqueues at the rear and dequeues from the front (FIFO).'),
                            $this->q('What is the average-case time complexity of Merge Sort on n elements?', ['O(n)', 'O(n log n)', 'O(n²)', 'O(log n)'], 'b', 'medium', 2, 'Merge Sort always divides into log n levels and merges n elements per level in O(n log n).'),
                            $this->q('In a singly linked list with both `head` and `tail` pointers, which operation still takes O(n) worst-case time?', ['Inserting at the head', 'Inserting at the tail', 'Deleting the tail node', 'Reading the head value'], 'c', 'hard', 3, 'Deleting the tail requires updating the predecessor node, which requires traversing from `head` in a singly linked list.'),
                            $this->q('What can happen to search time in an unbalanced Binary Search Tree if already-sorted keys are inserted one by one?', ['It stays O(1)', 'It degrades from O(log n) to O(n)', 'It becomes O(log log n)', 'The tree automatically balances itself'], 'b', 'hard', 3, 'Sorted insertions create a degenerate chain of height n-1, degrading search to O(n).'),
                        ],
                    ],
                ],
                'mappings' => [
                    ['76608', 'Python Primer & OOP for DSA', 'easy', 'canvas'],
                    ['76609', 'Python Primer & OOP for DSA', 'medium', 'canvas'],
                    ['77221', 'Algorithm Analysis & Big-O', 'medium', 'canvas'],
                    ['77923', 'Algorithm Analysis & Big-O', 'medium', 'canvas'],
                    ['78083', 'Linear Structures, Trees & Sorting', 'medium', 'canvas'],
                    ['78185', 'Linear Structures, Trees & Sorting', 'medium', 'canvas'],
                    ['78255', 'Linear Structures, Trees & Sorting', 'medium', 'canvas'],
                    ['78597', 'Linear Structures, Trees & Sorting', 'hard', 'canvas'],
                    ['78299', 'Linear Structures, Trees & Sorting', 'medium', 'canvas'],
                    ['79453', 'Linear Structures, Trees & Sorting', 'hard', 'canvas'],
                ],
            ],
            [
                'canvas_course_id' => '3862',
                'name' => 'Intermediate Computer Programming',
                'code' => 'CS313',
                'topics' => [
                    [
                        'name' => 'OOP Design, Interfaces & Generics',
                        'description' => 'Object-oriented design principles, polymorphism, interfaces, exceptions, and generic collections.',
                        'outcomes' => ['Model domain problems using interfaces, abstract classes, and generics', 'Handle checked and unchecked exceptions cleanly'],
                        'resources' => [
                            ['video', 'Object-Oriented Programming & Design Principles Tutorial', 'https://www.youtube.com/watch?v=pTB0EiLXUC8', 'Concise walkthrough of encapsulation, abstraction, inheritance, and polymorphism.'],
                            ['reading', 'Dev.java – Classes, Objects, Interfaces & Generics Guides', 'https://dev.java/learn/', 'Official tutorials with runnable examples.'],
                        ],
                        'questions' => [
                            $this->q('Why are generics useful when working with collections such as List<T>?', ['They enforce compile-time type safety and avoid manual casting', 'They disable garbage collection', 'They allow private fields to become global', 'They double CPU clock speed'], 'a', 'medium', 2, 'Generics catch type mismatches at compile time rather than failing at runtime.'),
                            $this->q('Which OOP principle allows different subclasses to be treated uniformly through a shared interface?', ['Polymorphism', 'Deadlock', 'Serialization', 'Paging'], 'a', 'easy', 2, 'Polymorphism lets callers invoke interface methods without knowing the concrete class.'),
                            $this->q('Which keyword prevents a class method from being overridden by subclasses in Java?', ['static', 'final', 'volatile', 'transient'], 'b', 'easy', 1, 'A `final` method cannot be overridden by subclasses.'),
                            $this->q('What is the key difference between an interface and an abstract class in Java?', ['A class can implement multiple interfaces but extend only one class', 'Interfaces can have constructors', 'Abstract classes cannot contain any concrete methods', 'Interfaces cannot declare method signatures'], 'a', 'medium', 2, 'Java supports single class inheritance alongside implementing multiple interfaces.'),
                            $this->q('In SOLID object-oriented design, what does the Single Responsibility Principle state?', ['Every program must contain only a single class', 'A class should have only one cohesive reason to change', 'Methods may accept at most one parameter', 'Only one object instance may exist in memory'], 'b', 'medium', 2, 'Cohesive classes focused on one responsibility are easier to test and maintain.'),
                            $this->q('Why does `List<Integer>` NOT count as a subtype of `List<Number>` in Java generics (invariance)?', ['Integers are not Numbers in Java', 'Allowing it would let callers insert a `Double` into a `List<Integer>` via a `List<Number>` reference, breaking type safety', 'Generics are retained only as C macros', 'Java lists are immutable'], 'b', 'hard', 3, 'Generic collections are invariant so heap pollution cannot occur at compile time; bounded wildcards (`? extends Number`) provide read-only covariance.'),
                        ],
                    ],
                    [
                        'name' => 'File I/O, Collections & Concurrency',
                        'description' => 'Streams and file I/O, maps/sets, multithreading, and modular application architecture.',
                        'outcomes' => ['Read and write structured files reliably using streams', 'Coordinate concurrent tasks without race conditions'],
                        'resources' => [
                            ['video', 'Multithreading, Streams & Collections Crash Course', 'https://www.youtube.com/watch?v=r_MbozD32eo', 'Covers threads, synchronization, and stream pipelines.'],
                            ['reading', 'Oracle Java Tutorials – Essential Classes (I/O & Concurrency)', 'https://docs.oracle.com/javase/tutorial/essential/', 'Reference on buffered I/O, exceptions, and thread synchronization.'],
                        ],
                        'questions' => [
                            $this->q('What problem occurs when two threads modify shared state simultaneously without synchronization?', ['Race condition', 'Syntax error', 'Garbage collection pause', 'Stack underflow'], 'a', 'medium', 3, 'Unsynchronized concurrent writes cause non-deterministic race conditions.'),
                            $this->q('Which collection guarantees unique elements with no duplicates?', ['ArrayList', 'Set', 'LinkedList', 'Queue'], 'b', 'easy', 2, 'A Set rejects duplicate elements.'),
                            $this->q('What average-case lookup time does a well-sized `HashMap` provide when hash collisions are rare?', ['O(1)', 'O(log n)', 'O(n)', 'O(n log n)'], 'a', 'easy', 1, 'Hashing maps the key directly to its bucket in O(1) expected time.'),
                            $this->q('Why is Java’s `try-with-resources` block recommended when opening files or sockets?', ['It encrypts file contents automatically', 'It guarantees `AutoCloseable` resources are closed even if an exception is thrown', 'It loads the entire disk into RAM', 'It disables checked exceptions'], 'b', 'medium', 2, 'Resources declared in `try (...)` are automatically closed in reverse order when the block exits.'),
                            $this->q('What condition occurs when Thread A holds Lock 1 while waiting for Lock 2, and Thread B holds Lock 2 while waiting for Lock 1?', ['Livelock recovery', 'Deadlock', 'Priority boosting', 'Context caching'], 'b', 'medium', 2, 'Circular wait on mutually exclusive locks causes deadlock where neither thread can proceed.'),
                            $this->q('If you override `equals()` on a custom class used as a `HashMap` key, what MUST you also override to preserve the Map contract?', ['toString()', 'clone()', 'hashCode()', 'finalize()'], 'c', 'hard', 3, 'Equal objects must produce the same `hashCode()`, otherwise `HashMap` may look in the wrong bucket and fail to find existing keys.'),
                        ],
                    ],
                ],
                'mappings' => [
                    ['76371', 'OOP Design, Interfaces & Generics', 'easy', 'canvas'],
                    ['76992', 'OOP Design, Interfaces & Generics', 'medium', 'canvas'],
                    ['77168', 'OOP Design, Interfaces & Generics', 'medium', 'canvas'],
                    ['77769', 'File I/O, Collections & Concurrency', 'medium', 'canvas'],
                    ['78241', 'File I/O, Collections & Concurrency', 'medium', 'canvas'],
                    ['78870', 'File I/O, Collections & Concurrency', 'hard', 'canvas'],
                    ['79330', 'File I/O, Collections & Concurrency', 'hard', 'canvas'],
                    ['79418', 'File I/O, Collections & Concurrency', 'hard', 'canvas'],
                ],
            ],
            [
                'canvas_course_id' => '3878',
                'name' => 'Hardware & Systems Fundamentals',
                'code' => 'CS330',
                'topics' => [
                    [
                        'name' => 'Digital Logic & Karnaugh Maps',
                        'description' => 'Number systems, Boolean algebra, logic gates, combinational circuits, and K-map simplification.',
                        'outcomes' => ['Simplify Boolean expressions using Karnaugh maps', 'Design combinational logic circuits from truth tables'],
                        'resources' => [
                            ['video', 'Digital Electronics: Logic Gates, Boolean Algebra & K-Maps (Neso Academy)', 'https://www.youtube.com/watch?v=M0mx8S05v60', 'Playlist covering binary representations, logic gates, and Karnaugh maps.'],
                            ['reading', 'All About Circuits – Boolean Algebra & Karnaugh Mapping Textbook', 'https://www.allaboutcircuits.com/textbook/digital/', 'Clear diagrams for SOP/POS forms and K-map grouping rules.'],
                        ],
                        'questions' => [
                            $this->q('In a Karnaugh map, valid group sizes of adjacent 1s must always be:', ['Prime numbers (2, 3, 5, 7)', 'Powers of two (1, 2, 4, 8, ...)', 'Multiples of three', 'Odd numbers only'], 'b', 'easy', 2, 'Grouping 2^k adjacent cells eliminates k variables from the product term.'),
                            $this->q('Which single logic gate is universal (any Boolean function can be built using only that gate)?', ['AND', 'OR', 'NAND', 'XOR'], 'c', 'medium', 2, 'Both NAND and NOR are universal gates.'),
                            $this->q('What is the 8-bit unsigned binary representation of the decimal number 13?', ['00001011', '00001101', '00001110', '00010011'], 'b', 'easy', 1, '8 + 4 + 0 + 1 = 13 → 00001101.'),
                            $this->q('According to De Morgan’s Law, the complement of `(A · B)` is equivalent to:', ['A\' · B\'', 'A\' + B\'', 'A + B', 'A ⊕ B'], 'b', 'medium', 2, 'De Morgan’s theorem states `(A · B)\' = A\' + B\'`.'),
                            $this->q('In an 8-bit two’s complement system, what decimal value does `11111111` represent?', ['255', '-128', '-1', '-127'], 'c', 'medium', 2, 'In two’s complement, all 1s always represents -1.'),
                            $this->q('In a 4-variable Karnaugh map, grouping a block of 4 adjacent 1s (including wrap-around edges) produces a product term with how many literals?', ['4 literals', '3 literals', '2 literals', '1 literal'], 'c', 'hard', 3, 'A group of 2^2 = 4 cells eliminates 2 changing variables, leaving 4 - 2 = 2 literals.'),
                        ],
                    ],
                    [
                        'name' => 'Sequential Circuits & Finite State Machines',
                        'description' => 'Latches, flip-flops, registers, counters, and synchronous finite state machine design.',
                        'outcomes' => ['Distinguish combinational logic from clocked sequential elements', 'Design Moore and Mealy state machines'],
                        'resources' => [
                            ['video', 'Sequential Logic: Latches, Flip-Flops & State Machines (Ben Eater / Neso)', 'https://www.youtube.com/watch?v=KM0DdEaY5sY', 'Builds latches and D flip-flops step by step from gates.'],
                            ['reading', 'CircuitVerse Interactive Digital Logic Book – Sequential Circuits', 'https://learn.circuitverse.org/', 'Interactive simulators for flip-flops, registers, and FSMs.'],
                        ],
                        'questions' => [
                            $this->q('What distinguishes a sequential circuit from a purely combinational circuit?', ['Sequential circuits output depends on both current inputs and stored past state', 'Sequential circuits cannot use AND gates', 'Combinational circuits require a clock signal', 'Sequential circuits only work in hexadecimal'], 'a', 'easy', 2, 'Sequential circuits contain memory elements (latches/flip-flops) that store state.'),
                            $this->q('In a synchronous D flip-flop, when is input D captured into output Q?', ['Continuously at all times', 'On the active clock edge (rising or falling)', 'Only when power is turned off', 'Whenever Q equals 1'], 'b', 'medium', 2, 'Edge-triggered flip-flops sample D on the active clock transition.'),
                            $this->q('How many distinct states can a synchronous counter built from 4 flip-flops represent at most?', ['4', '8', '16', '32'], 'c', 'easy', 1, 'n flip-flops store n bits, representing up to 2^4 = 16 states.'),
                            $this->q('What is the main difference between a Moore state machine and a Mealy state machine?', ['Moore outputs depend only on the current state, whereas Mealy outputs depend on both current state and current inputs', 'Moore machines do not use flip-flops', 'Mealy machines have no inputs', 'Moore machines cannot have transitions'], 'a', 'medium', 2, 'Moore outputs are associated with states; Mealy outputs are associated with transitions (state + input).'),
                            $this->q('What timing violation happens if a flip-flop’s data input changes too close BEFORE the active clock edge?', ['Propagation gain', 'Setup-time violation (risking metastability)', 'Clock gating', 'Bus arbitration'], 'b', 'hard', 3, 'Input data must remain stable for at least the setup time t_su before the active clock edge.'),
                            $this->q('Which sequential building block shifts bits one position per clock pulse for serial-to-parallel conversion?', ['Multiplexer', 'Decoder', 'Shift register', 'Half adder'], 'c', 'easy', 1, 'A shift register cascades flip-flops to shift bits on each clock edge.'),
                        ],
                    ],
                    [
                        'name' => 'MIPS Assembly & Processor Architecture',
                        'description' => 'MIPS instruction formats (R, I, J), registers, memory addressing, branching, and datapath.',
                        'outcomes' => ['Translate C loops and conditionals into MIPS assembly', 'Explain R-type and I-type instruction encoding'],
                        'resources' => [
                            ['video', 'MIPS Assembly Language Programming Full Tutorial', 'https://www.youtube.com/watch?v=u5Foo6mmW0I', 'Covers registers, lw/sw, add/addi, beq/bne, and procedures.'],
                            ['reading', 'MIPS Green Sheet & Instruction Reference (UC Berkeley)', 'https://inst.eecs.berkeley.edu/~cs61c/resources/MIPS_Green_Sheet.pdf', 'Quick reference sheet for MIPS instructions and registers.'],
                        ],
                        'questions' => [
                            $this->q('Which MIPS instruction loads a 32-bit word from memory into a register?', ['sw', 'lw', 'addi', 'beq'], 'b', 'easy', 2, '`lw` (load word) copies a 32-bit word from memory into the destination register.'),
                            $this->q('In MIPS, what value is permanently stored in register $zero ($0)?', ['The stack pointer', 'The return address', 'The constant 0', 'The program counter'], 'c', 'easy', 2, 'Register $zero is hardwired to the value 0.'),
                            $this->q('In MIPS, why is the program counter typically incremented by 4 (`PC + 4`) to reach the next sequential instruction?', ['Each MIPS instruction is 4 bits long', 'Each MIPS instruction is 32 bits (4 bytes) long in byte-addressed memory', 'MIPS skips three instructions every cycle', 'Registers hold 4 bits'], 'b', 'easy', 1, 'MIPS uses fixed 32-bit (4-byte) instructions and byte-addressable memory.'),
                            $this->q('Which MIPS instruction format is used by `addi $t0, $t1, 100` and `lw $t0, 8($sp)`?', ['R-type', 'I-type', 'J-type', 'F-type'], 'b', 'medium', 2, 'Instructions carrying a 16-bit immediate constant or address offset use the I-type format.'),
                            $this->q('Which register holds the return address when `jal` (jump and link) calls a procedure in MIPS?', ['$sp', '$v0', '$ra ($31)', '$a0'], 'c', 'medium', 2, '`jal` saves `PC + 4` into `$ra` (register 31) before jumping to the target label.'),
                            $this->q('In a 5-stage MIPS pipeline (IF, ID, EX, MEM, WB), why does `lw $t0, 0($s0)` immediately followed by `add $t1, $t0, $t2` require a 1-cycle stall even with forwarding?', ['`add` does not use the ALU', 'The loaded word from `lw` is only available at the end of MEM, after the next instruction already needs it at the start of EX', 'The register file cannot read and write in one program', 'Branch prediction flushes data memory'], 'b', 'hard', 3, 'Load-use data hazards require one bubble (stall) before MEM→EX forwarding can supply the loaded value.'),
                        ],
                    ],
                ],
                'mappings' => [
                    ['76512', 'Digital Logic & Karnaugh Maps', 'medium', 'canvas'],
                    ['77158', 'Digital Logic & Karnaugh Maps', 'medium', 'canvas'],
                    ['77072', 'Digital Logic & Karnaugh Maps', 'medium', 'canvas'],
                    ['78499', 'Digital Logic & Karnaugh Maps', 'medium', 'canvas'],
                    ['77492', 'Sequential Circuits & Finite State Machines', 'medium', 'canvas'],
                    ['78006', 'Sequential Circuits & Finite State Machines', 'medium', 'canvas'],
                    ['78527', 'Sequential Circuits & Finite State Machines', 'medium', 'canvas'],
                    ['77901', 'Sequential Circuits & Finite State Machines', 'medium', 'canvas'],
                    ['78242', 'Sequential Circuits & Finite State Machines', 'medium', 'canvas'],
                    ['79092', 'Sequential Circuits & Finite State Machines', 'hard', 'canvas'],
                    ['79383', 'MIPS Assembly & Processor Architecture', 'hard', 'canvas'],
                ],
            ],
            [
                'canvas_course_id' => '3806',
                'name' => 'Leadership Seminar III',
                'code' => 'SOAN311',
                'topics' => [
                    [
                        'name' => 'Economic Systems, Markets & Socialism',
                        'description' => 'Comparative economic organization, market coordination, property rights, and communism in historical perspective.',
                        'outcomes' => ['Compare market and centrally planned approaches to economic coordination', 'Evaluate ethical trade-offs in economic organization'],
                        'resources' => [
                            ['video', 'CORE Econ – Capitalism, Markets, and Economic Systems Overview', 'https://www.youtube.com/watch?v=d0nERTFo-Sk', 'Introductory overview of comparative economic systems and incentives.'],
                            ['reading', 'The Economy 2.0 (CORE Econ Open Textbook – Unit 1: Prosperity & Capitalism)', 'https://www.core-econ.org/project/core-the-economy/', 'Free open-access economics & society textbook.'],
                        ],
                        'questions' => [
                            $this->q('What is a central information challenge faced by centrally planned economies highlighted in comparative economics?', ['Prices no longer aggregate dispersed local knowledge of scarcity and preferences', 'Factories cannot employ more than ten workers', 'Money automatically doubles in value each year', 'International trade becomes automatic'], 'a', 'medium', 2, 'Market prices transmit decentralized signals about relative scarcity and consumer preferences.'),
                            $this->q('In evaluating a "Good Society", why do institutional economists study more than GDP growth alone?', ['Because distribution, capabilities, fairness, and civic freedom also shape human flourishing', 'Because GDP only counts agricultural goods', 'Because inflation is always zero', 'Because institutions never change'], 'a', 'easy', 2, 'Economic organization affects equity, agency, sustainability, and social cohesion alongside output.'),
                            $this->q('What did Adam Smith’s "invisible hand" metaphor illustrate about decentralized market exchange?', ['Governments must set every retail price daily', 'Self-interested exchange under competitive rules and institutions can coordinate socially useful production', 'Monopolies never need regulation', 'Public goods supply themselves without institutions'], 'b', 'easy', 1, 'Under competition and rule of law, price signals align producer incentives with consumer demand.'),
                            $this->q('Why do pure public goods (such as street lighting or national defense) create a free-rider problem in unregulated markets?', ['They are non-excludable and non-rivalrous, so individuals can benefit without paying', 'They wear out after a single consumer uses them', 'Consumers dislike public infrastructure', 'Prices rise to infinity immediately'], 'a', 'medium', 2, 'Non-excludability makes it hard for private firms to charge beneficiaries directly.'),
                            $this->q('In historical studies of 20th-century command economies, what problem frequently resulted from soft budget constraints and output quotas?', ['Firms hoarded inputs and met quantity targets at the expense of quality and innovation', 'Zero industrial employment', 'Hyper-competition among small startups', 'Elimination of scarcity'], 'a', 'hard', 3, 'Physical quotas without price feedback rewarded meeting gross targets rather than consumer value or efficiency.'),
                            $this->q('What is a negative externality in economic organization?', ['A cost imposed on third parties (such as pollution) not reflected in the market price of a transaction', 'Exporting manufactured goods abroad', 'Saving income in a bank account', 'Lowering production costs through training'], 'a', 'easy', 1, 'Unpriced third-party costs cause markets to overproduce activities with negative externalities unless corrected.'),
                        ],
                    ],
                    [
                        'name' => 'Institutions, Governance & African Development',
                        'description' => 'Inclusive vs extractive institutions, state capacity, rule of law, and long-run African economic development.',
                        'outcomes' => ['Distinguish inclusive and extractive economic and political institutions', 'Analyze institutional roots of development challenges in Africa'],
                        'resources' => [
                            ['video', 'Why Nations Fail – Inclusive vs Extractive Institutions Explained', 'https://www.youtube.com/watch?v=jsZDlBU36n0', 'Summarizes how institutions shape incentives, innovation, and development.'],
                            ['reading', 'Our World in Data – Economic Growth, Governance & Institutions', 'https://ourworldindata.org/economic-growth', 'Empirical data and essays on institutions and African development trajectories.'],
                        ],
                        'questions' => [
                            $this->q('In institutional economics (Acemoglu & Robinson), what characterizes "inclusive" economic institutions?', ['Secure property rights, rule of law, and broad participation in economic opportunities', 'Concentrating monopolies in a small elite', 'Eliminating public infrastructure and education', 'Restricting entry into new businesses'], 'a', 'easy', 2, 'Inclusive institutions protect effort/innovation and allow broad citizen participation.'),
                            $this->q('Why can extractive institutions persist even when they reduce overall national prosperity?', ['They enrich and entrench elites who hold political power to block reform', 'Citizens universally prefer lower incomes', 'Geography makes laws impossible to write', 'Technology never crosses borders'], 'a', 'medium', 3, 'Groups benefiting from rent extraction often resist institutional reforms that would dilute their power.'),
                            $this->q('Which of the following is an example of a formal economic institution?', ['Enforceable contract law and independent courts', 'Annual rainfall patterns', 'Mountain elevation', 'Time zones'], 'a', 'easy', 1, 'Institutions are humanly devised rules, laws, and enforcement mechanisms that structure incentives.'),
                            $this->q('How did colonial "indirect rule" and cash-crop marketing boards often shape post-independence institutions in parts of Africa?', ['They built broad participatory tax-and-accountability contracts everywhere', 'They left behind centralized gatekeeper structures designed for resource extraction rather than broad accountability', 'They abolished export trade completely', 'They created universal industrial patent courts'], 'b', 'medium', 2, 'Extractive administrative machinery often persisted across independence transitions.'),
                            $this->q('Why is state capacity (e.g., fiscal administration, infrastructure, and impartial public services) considered complementary to inclusive markets?', ['Markets thrive without roads, courts, or currency', 'Inclusive markets depend on the state to enforce rules impartially and invest in public goods and human capital', 'State capacity means nationalizing every small farm', 'Only weak states experience economic growth'], 'b', 'medium', 2, 'Both predatory states and absent states undermine investment; accountable state capacity underpins inclusive markets.'),
                            $this->q('What is the "resource curse" (paradox of plenty) institutional mechanism in development economics?', ['Natural resources physically shrink GDP arithmetic', 'Concentrated resource rents can weaken tax-bargaining accountability, fuel patronage, and crowd out tradable sectors', 'Minerals have zero global market value', 'Countries with rivers cannot build schools'], 'b', 'hard', 3, 'When state revenue comes from point-source rents rather than broad taxation, incentives for accountable public goods provision often weaken.'),
                        ],
                    ],
                ],
                'mappings' => [
                    ['76648', 'Economic Systems, Markets & Socialism', 'medium', 'canvas'],
                    ['77009', 'Economic Systems, Markets & Socialism', 'medium', 'canvas'],
                    ['77454', 'Economic Systems, Markets & Socialism', 'medium', 'canvas'],
                    ['77687', 'Economic Systems, Markets & Socialism', 'medium', 'canvas'],
                    ['76979', 'Economic Systems, Markets & Socialism', 'medium', 'canvas'],
                    ['77939', 'Institutions, Governance & African Development', 'medium', 'canvas'],
                    ['78196', 'Institutions, Governance & African Development', 'medium', 'canvas'],
                    ['79145', 'Institutions, Governance & African Development', 'medium', 'canvas'],
                    ['78441', 'Institutions, Governance & African Development', 'medium', 'canvas'],
                    ['78442', 'Institutions, Governance & African Development', 'medium', 'canvas'],
                    ['78443', 'Institutions, Governance & African Development', 'medium', 'canvas'],
                    ['78501', 'Institutions, Governance & African Development', 'hard', 'canvas'],
                ],
            ],
        ];
    }
}
