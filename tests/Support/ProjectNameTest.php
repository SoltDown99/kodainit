<?php

namespace KodaInit\Tests\Support;

use KodaInit\Support\ProjectName;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ProjectNameTest extends TestCase
{
    #[DataProvider('validNames')]
    public function testAcceptsValidNames(string $name): void
    {
        $this->assertNull(ProjectName::validate($name));
    }

    public static function validNames(): iterable
    {
        yield 'lowercase'           => ['blog'];
        yield 'with dash'           => ['my-app'];
        yield 'with underscore'     => ['my_app'];
        yield 'starts with a digit' => ['2fa-demo'];
        yield 'max length'          => [str_repeat('a', ProjectName::MAX_LENGTH)];
    }

    #[DataProvider('invalidNames')]
    public function testRejectsInvalidNames(string $name, string $reason): void
    {
        $error = ProjectName::validate($name);

        $this->assertNotNull($error);
        $this->assertStringContainsString($reason, $error);
    }

    public static function invalidNames(): iterable
    {
        yield 'empty'             => ['', 'cannot be empty'];
        yield 'too long'          => [str_repeat('a', ProjectName::MAX_LENGTH + 1), 'longer than 64'];
        yield 'unix path'         => ['projects/blog', 'not a path'];
        yield 'windows path'      => ['projects\\blog', 'not a path'];
        yield 'relative path'     => ['../blog', 'not a path'];
        yield 'uppercase'         => ['MyApp', 'lowercase'];
        yield 'space'             => ['my app', 'lowercase'];
        yield 'starts with dash'  => ['-app', 'starting with a letter or digit'];
        yield 'starts with under' => ['_app', 'starting with a letter or digit'];
        yield 'dot'               => ['my.app', 'lowercase'];
        yield 'accent'            => ['café', 'lowercase'];
    }

    #[DataProvider('suggestions')]
    public function testSuggestsAValidName(string $name, ?string $expected): void
    {
        $suggestion = ProjectName::suggest($name);

        $this->assertSame($expected, $suggestion);

        if ($suggestion !== null) {
            $this->assertNull(ProjectName::validate($suggestion));
        }
    }

    public static function suggestions(): iterable
    {
        yield 'spaces and case'       => ['My App', 'my-app'];
        yield 'accents transliterated' => ['Ñandú Café', 'nandu-cafe'];
        yield 'last path segment'     => ['projects/My Blog', 'my-blog'];
        yield 'windows path'          => ['C:\\Users\\me\\Blog', 'blog'];
        yield 'collapses separators'  => ['my  --  app', 'my-app'];
        yield 'trims edges'           => ['--app__', 'app'];
        yield 'dots'                  => ['my.app.v2', 'my-app-v2'];
        yield 'truncated to max'      => [str_repeat('A', 70), str_repeat('a', ProjectName::MAX_LENGTH)];
        yield 'nothing usable'        => ['!!!', null];
        yield 'already valid'         => ['blog', null];
    }
}
