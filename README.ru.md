# Процессор изображений GD

Реализация контракта [componenta/image-processing](https://github.com/componenta/image-processing) для обработки полных байтов статических растровых изображений. Обрезка, масштабирование, преобразование и кодирование выполняются за один проход декодирования и кодирования. Входные форматы — JPEG, PNG, WebP, AVIF, BMP; выходные — JPEG, PNG, WebP, AVIF при наличии соответствующих нативных кодеков.

## Установка

`composer require componenta/gd-image-processor`

PHP 8.4 и новее, расширения GD и EXIF. Пакет общих контрактов устанавливается как зависимость.

## Использование

```php
use Componenta\Image\Gd\GdEncodingOptions;
use Componenta\Image\Gd\GdProcessor;
use Componenta\Image\Processing\ImageGeometryOptions;
use Componenta\Image\Processing\ImageProcessingOptions;
use Componenta\Image\Processing\ImageResize;

$processor = new GdProcessor();

$result = $processor->process($bytes, new ImageProcessingOptions(
    encoding: new GdEncodingOptions('image/webp', quality: 82),
    allowedSourceMimeTypes: ['image/jpeg', 'image/png'],
    geometry: new ImageGeometryOptions(resize: ImageResize::fit(1200, 1200)),
));
```

## Публичный API

### GdProcessor

Реализует `Componenta\Image\Processing\ImageProcessorInterface`.

`supports(string $sourceMimeType, string $targetMimeType): bool` проверяет доступность пары форматов, включая отключённые функции PHP. Известные псевдонимы входного MIME-типа нормализуются, выходной MIME-тип должен быть каноническим. Метод не читает байты и не проверяет дополнительные операции.

`process(string $raw, ImageProcessingOptions $options, ImageProcessingLimits $limits = new ImageProcessingLimits()): string` проверяет разрешённые форматы, структуру и ограничения, учитывает ориентацию, выполняет геометрические операции, кодирует и проверяет результат. Возвращает полные байты изображения. Неподдерживаемые форматы, чужие настройки кодирования и ожидаемые ошибки обработки приводят к `Componenta\Image\Processing\Exception\ImageProcessingException`.

### GdEncodingOptions

Неизменяемые настройки кодирования реализуют `ImageEncodingOptionsInterface`. Если вместо объекта настроек передать строку MIME-типа, применяются настройки GD по умолчанию.

| Аргумент | Назначение |
|---|---|
| targetMimeType | Канонический MIME-тип JPEG, PNG, WebP или AVIF |
| quality | Качество с потерями 0–100; по умолчанию JPEG 82, WebP/AVIF 80 |
| compressionLevel | Сжатие PNG 0–9; по умолчанию 6, только PNG |
| avifSpeed | null (нативное значение) или 0–10; только AVIF |
| lossless | true — WebP без потерь, несовместим с quality |
| jpegBackground | RgbColor, по умолчанию белый; только JPEG |

Недопустимые аргументы приводят к InvalidArgumentException. Общие настройки, геометрия, цвета и ограничения описаны в документации [image-processing](https://github.com/componenta/image-processing). Классы GD находятся в `Componenta\Image\Gd`; внутренние классы не входят в публичный API.

## Ограничения

Только статические изображения. GD перекодирует пиксели; сохранение метаданных, ICC-профилей, HDR и глубины цвета не гарантируется. PNG в PNG отклоняет 16-битный ввод; 16-битный PNG без цветового ключа конвертируется со снижением точности; 16-битный цветовой ключ не поддерживается. GD может округлять прозрачность, в том числе в WebP без потерь (без потерь относительно подготовленного растра GD, а не исходного контейнера). Прозрачность 32-битного BMP не гарантируется. Геометрические операции могут переводить индексированные изображения и цветовые ключи в полноцветный альфа-канал. При выводе JPEG прозрачность смешивается с белым или выбранным фоном. Повторные EXIF и неоднозначная ориентация IFD0 отклоняются. Неподдерживаемые преобразования основного изображения AVIF и неоднозначные блоки прозрачности WebP отклоняются.

Ограничения байтов и геометрии не ограничивают всю нативную память и время работы. Для недоверенных файлов необходимы независимые ограничения процесса и изоляция. Для долгоживущих процессов используйте сборку GD с [исправлением утечки памяти AVIF](https://github.com/libgd/libgd/pull/832) или ограничивайте время жизни процесса.

Классы Internal не относятся к публичному API. Чтение файлов и потоков и политика сохранения оригинала по размеру относятся к потребителям.

## Разработка

`composer check` — Pest и PHPStan; `composer bench` — PHPBench. CI рассчитан на PHP 8.4 и 8.5.

Лицензия MIT.

Повторные и расположенные в недопустимом порядке блоки палитры и прозрачности PNG, а также прерванная последовательность блоков IDAT отклоняются до декодирования.

Команды BMP RLE4/RLE8 проверяются по границам данных, палитры и растра; обязателен маркер конца изображения. Для разреженного BMP с пропущенными пикселями при выводе PNG используется RGB, чтобы сохранить фоновый цвет.

Индексированные BMP с заголовками Windows V4/V5 и RLE BMP с отрицательной высотой отклоняются: поддерживаемые реализации GD не гарантируют правильное чтение палитры или порядка строк. Для несжатых BMP до декодирования проверяются границы строк и допустимость индексов палитры.
