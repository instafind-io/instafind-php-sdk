<?php

declare(strict_types=1);

namespace Instafind\Sdk\Tests\Unit\Widget;

use Instafind\Sdk\Widget\PageQuery;
use PHPUnit\Framework\TestCase;

final class PageQueryTest extends TestCase
{
    public function testKeepsEveryValueOfARepeatedName(): void
    {
        // As the widget writes two brands and a price range.
        $query = PageQuery::fromString('q=shoes&brand=Asics&brand=Nike&price=10-50');

        self::assertSame(['Asics', 'Nike'], $query->values('brand'));
        self::assertSame(['10-50'], $query->values('price'));
        self::assertSame('shoes', $query->first('q'));
        self::assertSame(['q' => ['shoes'], 'brand' => ['Asics', 'Nike'], 'price' => ['10-50']], $query->all());
    }

    public function testDecodesFormEncodingAndALeadingQuestionMark(): void
    {
        $query = PageQuery::fromString('?labels=%CE%A7%CE%BF%CF%84+%CE%A0%CF%81%CE%BF%CF%84%CE%AC%CF%83%CE%B5%CE%B9%CF%82&labels=1%2B1');

        self::assertSame(['Χοτ Προτάσεις', '1+1'], $query->values('labels'));
    }

    public function testReadsPhpArrayNamesAsTheSameName(): void
    {
        $query = PageQuery::fromString('brand%5B%5D=Asics&brand[]=Nike&brand[0]=Puma&brand=Adidas');

        self::assertSame(['Asics', 'Nike', 'Puma', 'Adidas'], $query->values('brand'));
    }

    public function testDropsEmptyValuesRepeatsAndNamelessPairs(): void
    {
        $query = PageQuery::fromString('q=&brand=Nike&brand=Nike&=x&&flag&brand=Asics');

        self::assertSame(['brand' => ['Nike', 'Asics']], $query->all());
        self::assertFalse($query->has('q'));
        self::assertNull($query->first('q'));
        self::assertSame([], $query->values('flag'));
    }

    public function testDropsNamesAndValuesThatAreNotUtf8(): void
    {
        $query = PageQuery::fromString('brand=%FF&%FE=x&q=ok');

        self::assertSame(['q' => ['ok']], $query->all());
    }

    public function testReadsAtMostTheMaximumNumberOfPairs(): void
    {
        $pairs = [];
        for ($i = 0; $i <= PageQuery::MAX_PAIRS; $i++) {
            $pairs[] = 'v=' . $i;
        }

        $query = PageQuery::fromString(implode('&', $pairs));

        self::assertCount(PageQuery::MAX_PAIRS, $query->values('v'));
    }

    public function testWritesARepeatedNameForEachValue(): void
    {
        $query = PageQuery::fromArray(['q' => 'νερό', 'labels' => ['Χοτ Προτάσεις', 'Vegan'], 'page' => 2]);

        self::assertSame(
            'q=%CE%BD%CE%B5%CF%81%CF%8C&labels=%CE%A7%CE%BF%CF%84+%CE%A0%CF%81%CE%BF%CF%84%CE%AC%CF%83%CE%B5%CE%B9%CF%82&labels=Vegan&page=2',
            $query->toString(),
        );
    }

    public function testReadsBackWhatItWrites(): void
    {
        $address = 'q=%CE%BD%CE%B5%CF%81%CF%8C&labels=%CE%A7%CE%BF%CF%84+%CE%A0%CF%81%CE%BF%CF%84%CE%AC%CF%83%CE%B5%CE%B9%CF%82&labels=Vegan&price=1-12&ignore_detected=brand%3AAVA';

        $query = PageQuery::fromString($address);

        self::assertSame($address, $query->toString());
        self::assertSame($query->all(), PageQuery::fromString($query->toString())->all());
    }

    public function testWithReplacesAndAppendsAndWithoutRemoves(): void
    {
        $query = PageQuery::fromString('q=shoes&brand=Asics&brand=Nike&page=3');

        $next = $query->with('sort', 'price')->with('order', 'asc')->without('page')->with('brand', ['Puma']);

        self::assertSame('q=shoes&sort=price&order=asc&brand=Puma', $next->toString());
        self::assertSame('q=shoes&brand=Asics&brand=Nike&page=3', $query->toString());
        self::assertSame('q=shoes', $next->with('sort', [])->without('order', 'brand')->toString());
        self::assertSame('', PageQuery::fromString('')->toString());
    }

    public function testWritesBackANameOfDigitsOnly(): void
    {
        // Bots and broken links send `0=x`; PHP keys it as an int.
        $query = PageQuery::fromString('q=x&0=y');

        self::assertSame([0 => ['y']], $query->without('q')->all());
        self::assertSame(['y'], $query->values('0'));
        self::assertSame('q=x&0=y', $query->toString());
        self::assertSame('q=x', $query->without('0')->toString());
    }
}
