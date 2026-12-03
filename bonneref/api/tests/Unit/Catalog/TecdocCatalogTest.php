<?php

declare(strict_types=1);

namespace App\Tests\Unit\Catalog;

use App\ApiResource\Article;
use App\ApiResource\Car;
use App\ApiResource\Make;
use App\ApiResource\Model;
use App\ApiResource\PartCategory;
use App\Catalog\ArticleCriterion;
use App\Catalog\ArticleCross;
use App\Catalog\CarType;
use App\Catalog\TecdocCatalog;
use App\Tests\Support\Locales;
use App\Tests\Support\RecordingLogger;
use App\Tests\Support\TecdocFixtureDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class TecdocCatalogTest extends TestCase
{
    private string $dir;
    private TecdocCatalog $catalog;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir().'/tecdoc-'.bin2hex(random_bytes(4));
        mkdir($this->dir);
        TecdocFixtureDatabase::create($this->dir.'/catalog.sqlite');

        $this->catalog = new TecdocCatalog($this->dir.'/catalog.sqlite', locale: Locales::context());
    }

    protected function tearDown(): void
    {
        array_map(unlink(...), glob($this->dir.'/*') ?: []);
        rmdir($this->dir);
    }

    #[DataProvider('unreadablePaths')]
    public function testAnUnreadableCatalogPathFailsClearly(string $path): void
    {
        $logger = new RecordingLogger();

        try {
            (new TecdocCatalog($path, logger: $logger, locale: Locales::context()))->makes(CarType::PassengerCar);
            $this->fail('An unreadable catalogue must throw.');
        } catch (\RuntimeException $e) {
            $this->assertStringNotContainsString('TECDOC_CATALOG_PATH', $e->getMessage(), 'the message can reach a client');
        }

        $this->assertStringContainsString('TECDOC_CATALOG_PATH', $logger->dump());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function unreadablePaths(): iterable
    {
        yield 'empty' => [''];
        yield 'missing file' => ['/nonexistent/catalog.sqlite'];
    }

    public function testMakesAreThePassengerCarManufacturersByName(): void
    {
        $names = array_map(static fn (Make $make): string => $make->name, $this->catalog->makes(CarType::PassengerCar));

        $this->assertSame(['ABARTH', 'CITROËN', 'FORD', 'IVECO', 'JAGUAR', 'LAND ROVER', 'MAZDA', 'ROVER', 'SAAB', 'VOLVO'], $names);
    }

    public function testMakesAreFilteredBySearch(): void
    {
        $this->assertEquals([new Make(72, 'MAZDA')], $this->catalog->makes(CarType::PassengerCar, 'azd'));
    }

    public function testModelsPreferTheFrenchNameAndCarryYearMonths(): void
    {
        $this->assertEquals(
            [
                new Model(82, 'XEDOS 6 (CA)', '1992-01', '1999-10'),
                new Model(4887, '6 Hatchback (GG)', '2002-08', '2008-12'),
                new Model(6987, '6 A trois volumes (GH)', '2007-08', '2013-12'),
            ],
            $this->catalog->models(72, CarType::PassengerCar),
        );
    }

    public function testCarsCarryTheFieldsTheConsumersRead(): void
    {
        $cars = $this->catalog->cars(72, 4887, CarType::PassengerCar);

        $this->assertSame([16680, 16681, 16682, 16683, 16844, 18827, 19107, 45440, 45441, 52834, 58123, 58124, 108677], array_map(static fn (Car $car): int => $car->id, $cars));
        $byId = array_column(array_map(static fn (Car $car): array => ['id' => $car->id, 'car' => $car], $cars), 'car', 'id');
        $this->assertEquals(
            new Car(19107, '2.0 (LFF7)', 'MAZDA 6 Hatchback (GG) 2.0 (LFF7)', '3/5 portes', 'Essence', 1999, 108, 147, '2005-03', '2007-08'),
            $byId[19107],
        );
        $this->assertEquals(
            new Car(16683, '2.0 DI (RF5C)', 'MAZDA 6 Hatchback (GG) 2.0 DI (RF5C)', '3/5 portes', 'Diesel', 1998, 100, 136, '2002-08', '2007-08'),
            $byId[16683],
        );
    }

    public function testCarFieldsAreStrictlyTyped(): void
    {
        $car = array_values(array_filter(
            $this->catalog->cars(72, 4887, CarType::PassengerCar),
            static fn (Car $car): bool => 19107 === $car->id,
        ))[0];

        $this->assertSame(
            ['id' => 'int', 'name' => 'string', 'fullName' => 'string', 'body' => 'string', 'engineType' => 'string', 'capacityCc' => 'int', 'powerKw' => 'int', 'powerPs' => 'int', 'yearFrom' => 'string', 'yearTo' => 'string'],
            array_map(get_debug_type(...), get_object_vars($car)),
        );
    }

    public function testPartCategoriesAreTheCarsLinkedNodesAndTheirAncestors(): void
    {
        $this->assertEquals(
            [
                new PartCategory(100005, null, 1, 'Filtre', 'Filtre', false),
                new PartCategory(100012, null, 1, 'Direction', 'Direction', false),
                new PartCategory(100259, 100005, 2, 'Filtre à huile', 'Filtre > Filtre à huile', true),
                new PartCategory(100198, 100012, 2, 'Rotules', 'Direction > Rotules', true),
            ],
            $this->catalog->partCategories(19107, CarType::PassengerCar, false),
        );
    }

    public function testPartCategoriesLeafOnlyAndSearch(): void
    {
        $leaves = $this->catalog->partCategories(19107, CarType::PassengerCar);
        $this->assertSame([100259, 100198], array_map(static fn (PartCategory $c): int => $c->id, $leaves));

        $found = $this->catalog->partCategories(19107, CarType::PassengerCar, true, 'huile');
        $this->assertSame([100259], array_map(static fn (PartCategory $c): int => $c->id, $found));
    }

    public function testPartCategoriesOfACarWithoutLinksAreEmpty(): void
    {
        $this->assertSame([], $this->catalog->partCategories(16680, CarType::PassengerCar, false));
    }

    public function testCategoryNameIsTheFrenchLeafOfTheCarsTree(): void
    {
        $this->assertSame('Filtre à huile', $this->catalog->categoryName(19107, 100259, CarType::PassengerCar));
        $this->assertNull($this->catalog->categoryName(19107, 100017, CarType::PassengerCar));
    }

    public function testCommercialVehicleMakesAreTheOnesWithCommercialTypes(): void
    {
        $this->assertEquals(
            [new Make(36, 'FORD'), new Make(55, 'IVECO'), new Make(120, 'VOLVO')],
            $this->catalog->makes(CarType::CommercialVehicle),
        );
        $this->assertEquals([new Make(55, 'IVECO')], $this->catalog->makes(CarType::CommercialVehicle, 'ivec'));
    }

    public function testCommercialVehicleModelsAreTheCommercialOnes(): void
    {
        $this->assertEquals(
            [new Model(3421, 'EuroCargo I-III', '1991-01', '2015-09')],
            $this->catalog->models(55, CarType::CommercialVehicle),
        );
    }

    public function testCommercialVehicleCarsComeFromCvTypeWithTheirEngineCodes(): void
    {
        $cars = $this->catalog->cars(55, 3421, CarType::CommercialVehicle);

        $this->assertSame([1446, 1451], array_map(static fn (Car $car): int => $car->id, $cars));
        $this->assertEquals(
            new Car(1446, '60 E 10 (LFF7)', 'IVECO EuroCargo I-III 60 E 10 (LFF7)', null, null, 3908, 75, 102, '1991-01', '2015-09'),
            $cars[0],
        );
        $this->assertSame('60 E 12', $cars[1]->name);
    }

    public function testCommercialVehicleCategoriesComeFromTreeTwoThroughCvTypeGenart(): void
    {
        $this->assertEquals(
            [
                new PartCategory(200026, null, 1, 'Moteur', 'Moteur', false),
                new PartCategory(200033, 200026, 2, 'Lubrification', 'Moteur > Lubrification', false),
                new PartCategory(200136, 200033, 3, 'Filtre à huile', 'Moteur > Lubrification > Filtre à huile', true),
            ],
            $this->catalog->partCategories(1446, CarType::CommercialVehicle, false),
        );
        $this->assertSame('Filtre à huile', $this->catalog->categoryName(1446, 200136, CarType::CommercialVehicle));
        $this->assertSame('Lubrification', $this->catalog->categoryName(1446, 200033, CarType::CommercialVehicle), 'an inner node of the car\'s tree is named too');
        $this->assertNull($this->catalog->categoryName(1446, 100259, CarType::CommercialVehicle), 'a node of the other tree is not the car\'s');
    }

    public function testACommercialCarIdIsOnlyLookedUpAmongCommercialTypes(): void
    {
        $this->assertSame([], $this->catalog->partCategories(19107, CarType::CommercialVehicle, false));
        $this->assertSame([], $this->catalog->articles(19107, 100259, CarType::CommercialVehicle));
    }

    public function testMotorbikeMakesAreTheOnesWithMotorbikeTypes(): void
    {
        $this->assertEquals([new Make(4081, 'BMW MOTORCYCLES')], $this->catalog->makes(CarType::Motorbike));
        $this->assertEquals([], $this->catalog->makes(CarType::Motorbike, 'mazda'));
        $this->assertNotContains(4081, array_map(static fn (Make $make): int => $make->id, $this->catalog->makes(CarType::PassengerCar)));
    }

    public function testMotorbikeModelsAreTheMotorbikeOnes(): void
    {
        $this->assertEquals(
            [new Model(12108, 'F', '1993-01', null), new Model(12112, 'S', '2009-01', null)],
            $this->catalog->models(4081, CarType::Motorbike),
        );
        $this->assertSame([], $this->catalog->models(4081, CarType::PassengerCar), 'the bike models also carry the passenger flag in the extract');
    }

    public function testMotorbikeCarsComeFromMcType(): void
    {
        $cars = $this->catalog->cars(4081, 12108, CarType::Motorbike);

        $this->assertSame([101222, 101223], array_map(static fn (Car $car): int => $car->id, $cars));
        $this->assertEquals(
            new Car(101222, 'F 800 GS Adventure (K75)', 'BMW MOTORCYCLES F 800 GS Adventure (K75)', null, null, 798, 63, 86, '2012-05', null),
            $cars[0],
        );
    }

    public function testAMotorbikeIsIdentifiedByItsMakeAndName(): void
    {
        $this->assertSame('BMW MOTORCYCLES', $this->catalog->carMake(101222, CarType::Motorbike));
        $this->assertSame(
            ['make' => 'BMW MOTORCYCLES', 'model' => 'F', 'engine' => 'F 800 GS Adventure (K75)'],
            $this->catalog->carIdentity(101222, CarType::Motorbike),
        );
        $this->assertNull($this->catalog->carMake(101222, CarType::PassengerCar));
    }

    public function testTheCarTypeIsWhereTheCatalogFilesTheKtype(): void
    {
        $this->assertSame(CarType::PassengerCar, $this->catalog->carTypeOf(34247, 9523, CarType::CommercialVehicle));
        $this->assertSame(CarType::CommercialVehicle, $this->catalog->carTypeOf(1446, null, CarType::PassengerCar));
        $this->assertSame(CarType::Motorbike, $this->catalog->carTypeOf(101222, null, CarType::PassengerCar));
        $this->assertNull($this->catalog->carTypeOf(999999999, null, CarType::PassengerCar));
    }

    public function testAKtypeFiledUnderTwoTypesIsSettledByItsModel(): void
    {
        $pdo = new \PDO('sqlite:'.$this->dir.'/catalog.sqlite');
        $pdo->exec("INSERT INTO cv_type VALUES (34247, 3421, '60 E 13', 1991, 1, 2015, 9, 116, 0, 85, 0, 3908, 600, 3, 1, 0, 1324)");

        $this->assertSame(CarType::PassengerCar, $this->catalog->carTypeOf(34247, 9523, CarType::CommercialVehicle));
        $this->assertSame(CarType::CommercialVehicle, $this->catalog->carTypeOf(34247, 3421, CarType::PassengerCar));
        $this->assertSame(CarType::CommercialVehicle, $this->catalog->carTypeOf(34247, null, CarType::CommercialVehicle));
        $this->assertSame(CarType::PassengerCar, $this->catalog->carTypeOf(34247, 1, CarType::PassengerCar));
    }

    public function testMotorbikeCategoriesComeFromThePassengerTreeThroughMcTypeGenart(): void
    {
        $this->assertEquals(
            [
                new PartCategory(100005, null, 1, 'Filtre', 'Filtre', false),
                new PartCategory(100259, 100005, 2, 'Filtre à huile', 'Filtre > Filtre à huile', true),
            ],
            $this->catalog->partCategories(101222, CarType::Motorbike, false),
        );
        $this->assertSame('Filtre à huile', $this->catalog->categoryName(101222, 100259, CarType::Motorbike));
        $this->assertNull($this->catalog->categoryName(101222, 200136, CarType::Motorbike), 'a node of the commercial tree is not the bike\'s');
        $this->assertSame([], $this->catalog->partCategories(101223, CarType::Motorbike, false), 'a bike without links has no categories');
    }

    public function testMotorbikeCategoriesHideTheMotoNodesThePassengerNodesAlreadyCover(): void
    {
        TecdocFixtureDatabase::create($this->dir.'/moto.sqlite', withMotoSubtree: true);
        $catalog = new TecdocCatalog($this->dir.'/moto.sqlite', locale: Locales::context());

        $this->assertSame(
            ['Filtre', 'Filtre > Filtre à huile', 'Moto', 'Moto > Kit chaîne'],
            array_map(static fn (PartCategory $c): string => $c->path, $catalog->partCategories(101222, CarType::Motorbike, false)),
            'the oil filter is listed once; the Moto node with a generic article found nowhere else stays',
        );
        $this->assertSame(
            ['Filtre > Filtre à huile', 'Moto > Kit chaîne'],
            array_map(static fn (PartCategory $c): string => $c->path, $catalog->partCategories(101222, CarType::Motorbike)),
        );
        $this->assertContains(
            'Moto > Filtre > Filtre à huile',
            array_map(static fn (PartCategory $c): string => $c->path, $catalog->partCategories(19107, CarType::PassengerCar)),
            'passenger cars keep the whole tree',
        );
    }

    public function testMotorbikeArticlesComeFromArticleMcType(): void
    {
        $articles = $this->catalog->articles(101222, 100259, CarType::Motorbike);

        $this->assertSame([78351], array_map(static fn (Article $article): int => $article->id, $articles));
        $this->assertSame('MANN-FILTER', $articles[0]->brand);
        $this->assertSame([], $this->catalog->articles(101223, 100259, CarType::Motorbike));
        $this->assertSame([], $this->catalog->articles(101222, 100259, CarType::PassengerCar), 'a bike id is only looked up among the bike types');
    }

    public function testArticlesOfACarAndACategoryCarryTheConsumedFields(): void
    {
        $articles = $this->catalog->articles(19107, 100259, CarType::PassengerCar);

        $this->assertEquals(
            [
                new Article(407986, '0 451 103 363', 'BOSCH', 'Filtre à huile', 7, 30),
                new Article(1014343, 'PH9566', 'FRAM', 'Filtre à huile', 7, 59),
                new Article(3160312, 'OC 1182', 'MAHLE', 'Filtre à huile', 7, 287),
                new Article(78351, 'W 712/73', 'MANN-FILTER', 'Filtre à huile', 7, 4),
                new Article(5785770, 'JAPFO-394S', 'PEMEBLA', 'Filtre à huile', 7, 0),
                new Article(786358, 'LS357', 'PURFLUX', 'Filtre à huile', 7, 38),
                new Article(259479, '586083', 'VALEO', 'Filtre à huile', 7, 21),
            ],
            $articles,
        );
    }

    public function testArticlesOfACategoryTheCarDoesNotLinkAreEmpty(): void
    {
        $this->assertSame([], $this->catalog->articles(19107, 100005, CarType::PassengerCar));
        $this->assertSame([], $this->catalog->articles(16680, 100259, CarType::PassengerCar));
    }

    public function testCommercialVehicleArticlesComeFromArticleCvType(): void
    {
        $articles = $this->catalog->articles(1446, 200136, CarType::CommercialVehicle);

        $this->assertSame([78351], array_map(static fn (Article $article): int => $article->id, $articles));
        $this->assertSame('MANN-FILTER', $articles[0]->brand);
    }

    public function testArticleCriteriaAreTheAttributesWithTheirCriterionIdAndUnit(): void
    {
        $this->assertEquals(
            [
                new ArticleCriterion("Référence de l'outil spécialisé recommandé", 'LS 7', 1361, canonicalName: "Référence de l'outil spécialisé recommandé", code: 'LS 7'),
                new ArticleCriterion('Hauteur [mm]', '93', 209, unit: 'mm', canonicalName: 'Hauteur [mm]', code: '93'),
                new ArticleCriterion('Filetage', '3/4-16 UNF', 289, canonicalName: 'Filetage', code: '3/4-16 UNF'),
                new ArticleCriterion('Diamètre extérieur [mm]', '76', 497, unit: 'mm', canonicalName: 'Diamètre extérieur [mm]', code: '76'),
                new ArticleCriterion('Diamètre extérieur 2 [mm]', '71', 979, unit: 'mm', canonicalName: 'Diamètre extérieur 2 [mm]', code: '71'),
                new ArticleCriterion('Diamètre intérieur 2 [mm]', '62', 996, unit: 'mm', canonicalName: 'Diamètre intérieur 2 [mm]', code: '62'),
                new ArticleCriterion("Pression d'ouverture clapet de dérivation [bar]", '1', 1069, unit: 'bar', canonicalName: "Pression d'ouverture clapet de dérivation [bar]", code: '1'),
            ],
            $this->catalog->articleCriteria(78351),
        );
    }

    public function testFractionalMeasuresKeepAFrenchDecimalComma(): void
    {
        $values = array_column(
            array_map(static fn (ArticleCriterion $c): array => ['name' => $c->name, 'value' => $c->value], $this->catalog->articleCriteria(407986)),
            'value',
            'name',
        );

        $this->assertSame('93,5', $values['Hauteur [mm]']);
    }

    public function testArticleCriteriaAddTheUnionOfTheLinkQualifiersJoined(): void
    {
        $criteria = $this->catalog->articleCriteria(407986);

        $this->assertContainsEquals(new ArticleCriterion('Nº de châssis à partir de', '176451', 25, canonicalName: 'Nº de châssis à partir de', code: '176451'), $criteria);
        $this->assertContainsEquals(new ArticleCriterion('Code moteur', 'LF', 33, canonicalName: 'Code moteur', code: 'LF'), $criteria);
        $this->assertContainsEquals(new ArticleCriterion('Année à partir de', '200504', 20, canonicalName: 'Année à partir de', code: '200504'), $this->catalog->articleCriteria(259479));
    }

    public function testArticleCriteriaByIdsBatchesByArticleId(): void
    {
        $criteria = $this->catalog->articleCriteriaByIds([78351, 407986]);

        $this->assertSame([78351, 407986], array_keys($criteria));
        $this->assertEquals($this->catalog->articleCriteria(78351), $criteria[78351]);
        $this->assertEquals($this->catalog->articleCriteria(407986), $criteria[407986]);
        $this->assertSame([], $this->catalog->articleCriteriaByIds([]));
    }

    public function testAnUnknownArticleHasNoCriteriaNorCrosses(): void
    {
        $this->assertSame([], $this->catalog->articleCriteria(1));
        $this->assertSame([], $this->catalog->articleCrosses(1));
    }

    public function testArticleCrossesAreTheOeAndComparisonNumbersWithResolvedArticleIds(): void
    {
        $crosses = $this->catalog->articleCrosses(78351);

        $this->assertCount(54, $crosses);
        $this->assertEquals(new ArticleCross('MAZDA', 'LF05-14-302A', null, ''), $crosses[0]);
        $this->assertContainsEquals(new ArticleCross('VALEO', '586083', 259479, 'Filtre à huile'), $crosses);
        $this->assertContainsEquals(new ArticleCross('BOSCH', '0 451 103 363', 407986, 'Filtre à huile'), $crosses);
        $this->assertContainsEquals(new ArticleCross('PURFLUX', 'LS357', 786358, 'Filtre à huile'), $crosses);
        $this->assertContainsEquals(new ArticleCross('MAHLE FILTER', 'OC 466', null, ''), $crosses);
    }

    public function testArticleCrossesEndWithTheArticlesCitingTheSameOeNumbers(): void
    {
        $crosses = $this->catalog->articleCrosses(78351);

        $this->assertEquals(new ArticleCross('MAHLE', 'OC 1182', 3160312, 'Filtre à huile'), $crosses[52]);
        $this->assertEquals(new ArticleCross('PEMEBLA', 'JAPFO-394S', 5785770, 'Filtre à huile'), $crosses[53]);
        $this->assertCount(1, array_filter($crosses, static fn (ArticleCross $cross): bool => 78351 === $cross->artId));
    }

    public function testAnOeListedUnderTheLongManufacturerNameResolvesThroughTheSupplierShortName(): void
    {
        $pdo = new \PDO('sqlite:'.$this->dir.'/catalog.sqlite');
        $pdo->exec("INSERT INTO manufacturer VALUES (99990, 99990, 'MAHLE', 'MAHLE FILTER', 0, 0, 0, 0, 1, 0, 0)");
        $pdo->exec("INSERT INTO article_oe_number VALUES (78351, 9999, 99990, 'OC 1182', 0, NULL, NULL)");
        $pdo = null;

        $crosses = (new TecdocCatalog($this->dir.'/catalog.sqlite', locale: Locales::context()))->articleCrosses(78351);

        $this->assertContainsEquals(new ArticleCross('MAHLE FILTER', 'OC 1182', 3160312, 'Filtre à huile'), $crosses);
    }
}
