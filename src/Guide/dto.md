# Create DTO (Data Transfer Object)

## Overview

DTO in Ryra has two purposes:
1. **Data Transfer**: carries structured data between layers (Controller → Service, ...)
2. **Validate**: self-check request data using PHP 8 attributes

There are two parent classes:
- [`BaseDTO`](../BaseDTO/BaseDTO.php): Simple DTO, not validated, used for internal data transfer
- [`ValidatedDTO`](../ValidatedDTO/ValidatedDTO.php): DTO has a validation rule declared by attribute, used for request data

Quickly create DTO with the command:

```bash
php ryra gen:dto StoreCustomer --module=customer
```

---

## 1. Basic structure

```php
<?php

namespace Ryra\Modules\{ModuleName}\DTOs;

use Ryra\Core\ValidatedDTO\ValidatedDTO;
use Ryra\Core\ValidatedDTO\Rules\IsRequired;
use Ryra\Core\ValidatedDTO\Rules\IsString;
use Ryra\Core\ValidatedDTO\Rules\IsEmail;

class StoreCustomerDTO extends ValidatedDTO
{
    #[IsRequired]
    #[IsString]
    public $name;

    #[IsRequired]
    #[IsEmail]
    public $email;
}
```

### Remember:
- Inherit [`ValidatedDTO`](../ValidatedDTO/ValidatedDTO.php)
- Property is **public** and does not declare type, type checking is done by rules
- Each property can attach **many rules** at the same time
- When declaring a DTO as a method parameter in the controller, the framework automatically validates it. When created manually, validate runs if passing `$validate = true` or calling [`fromArray($data, true)`](../ValidatedDTO/ValidatedDTO.php)
- Get the value equal to `$dto->property`

---

## 2. List of rules

### 2.1 Required / optional
| Rule | Parameters | Description |
|------|--------|-------------|
| [`IsRequired`](../ValidatedDTO/Rules/IsRequired.php) | `?string $message` | Must have a value and not be empty |
| [`IsOptional`](../ValidatedDTO/Rules/IsOptional.php) | *(none)* | Optional (skip validate if null) |
| [`IsRequiredWhen`](../ValidatedDTO/Rules/IsRequiredWhen.php) | `string\|Closure $field, array $values, ?string $message` | Required only when another field has a value that matches; otherwise null skips the other rules, like `IsOptional` |
| [`IsNotEmpty`](../ValidatedDTO/Rules/IsNotEmpty.php) | `?string $message` | Cannot be empty |

### 2.2 Data types
| Rule | Parameters | Description |
|------|--------|-------------|
| [`IsString`](../ValidatedDTO/Rules/IsString.php) | `?string $message` | Must be the string |
| [`IsInteger`](../ValidatedDTO/Rules/IsInteger.php) | `?string $message, bool $transform = false` | Must be an integer (cast if `transform: true`) |
| [`IsFloat`](../ValidatedDTO/Rules/IsFloat.php) | `?string $message, bool $transform = false` | Must be a real number (self-cast if `transform: true`) |
| [`IsBoolean`](../ValidatedDTO/Rules/IsBoolean.php) | `?string $message, bool $transform = false` | Must be boolean (1/0) |
| [`IsNumeric`](../ValidatedDTO/Rules/IsNumeric.php) | `?string $message` | Must be a number |
| [`IsList`](../ValidatedDTO/Rules/IsList.php) | `?string $ruleOrSchema = null, ?string $message` | Must be a sequential array; You can nest a DTO or rule for each | element
| [`IsMap`](../ValidatedDTO/Rules/IsMap.php) | `?string $dtoClass = null, ?string $message` | Must be a key-value array; can nest DTO |

### 2.3 Format
| Rule | Parameters | Description |
|------|--------|-------------|
| [`IsEmail`](../ValidatedDTO/Rules/IsEmail.php) | `bool $precise = false, ?string $message` | Valid email |
| [`IsDate`](../ValidatedDTO/Rules/IsDate.php) | `string $format = 'Y-m-d', ?string $message, bool $transform = false` | Valid date; automatically converted to a Date object if `transform: true` |
| [`IsDateString`](../ValidatedDTO/Rules/IsDateString.php) | `?string $message` | Date string according to ISO 8601 |
| [`IsRegex`](../ValidatedDTO/Rules/IsRegex.php) | `string $pattern, ?string $message` | Matches the regex expression |
| [`IsNotRegex`](../ValidatedDTO/Rules/IsNotRegex.php) | `string $pattern, ?string $message` | Must NOT match the regex expression |
| [`IsUrl`](../ValidatedDTO/Rules/IsUrl.php) | `?string $message` | Valid URL |
| [`IsUUID`](../ValidatedDTO/Rules/IsUUID.php) | `?int $version = null, ?string $message` | Valid UUID (use `IsUUID::V4`, ... to specify version) |
| [`IsPhone`](../ValidatedDTO/Rules/IsPhone.php) | `?string $region = null, ?string $message` | Valid phone number by region (e.g. `'vn'`) |
| [`IsJson`](../ValidatedDTO/Rules/IsJson.php) | `?string $message, bool $transform = false` | Valid JSON string |
| [`IsIP`](../ValidatedDTO/Rules/IsIP.php) | `?string $message` | Valid IP address (v4 or v6) |
| [`IsIPv4`](../ValidatedDTO/Rules/IsIPv4.php) | `?string $message` | Valid IPv4 address |
| [`IsIPv6`](../ValidatedDTO/Rules/IsIPv6.php) | `?string $message` | Valid IPv6 address |
| [`IsMacAddress`](../ValidatedDTO/Rules/IsMacAddress.php) | `?string $message` | Valid MAC address |
| [`IsLatitude`](../ValidatedDTO/Rules/IsLatitude.php) | `?string $message` | Latitude (-90 to 90) |
| [`IsLongitude`](../ValidatedDTO/Rules/IsLongitude.php) | `?string $message` | Longitude (-180 to 180) |
| [`IsLatLong`](../ValidatedDTO/Rules/IsLatLong.php) | `?string $message` | String of the form "latitude, longitude" |
| [`IsHexadecimal`](../ValidatedDTO/Rules/IsHexadecimal.php) | `?string $message` | Hex string |
| [`IsBase64`](../ValidatedDTO/Rules/IsBase64.php) | `?string $message` | Base64 String |
| [`IsCSSColor`](../ValidatedDTO/Rules/IsCSSColor.php) | `?string $message` | CSS colors (hex/rgb/hsl/colorname) |

### 2.4 String content
| Rule | Parameters | Description |
|------|--------|-------------|
| [`IsAlpha`](../ValidatedDTO/Rules/IsAlpha.php) | `?string $message` | Contains only the letters |
| [`IsAlphaDash`](../ValidatedDTO/Rules/IsAlphaDash.php) | `?string $message` | Letters, numbers, dashes, underlines |
| [`IsAlphaNum`](../ValidatedDTO/Rules/IsAlphaNum.php) | `?string $message` | Contains only letters and numbers |
| [`IsAlphaSpaces`](../ValidatedDTO/Rules/IsAlphaSpaces.php) | `?string $message` | Letters and spaces |
| [`IsLowercase`](../ValidatedDTO/Rules/IsLowercase.php) | `bool $transform = false, ?string $message` | Must be lower case (automatically convert if `transform: true`) |
| [`IsUppercase`](../ValidatedDTO/Rules/IsUppercase.php) | `bool $transform = false, ?string $message` | Must be upper case (automatically convert if `transform: true`) |
| [`IsStartsWith`](../ValidatedDTO/Rules/IsStartsWith.php) | `string\|array $prefix, bool $caseSensitive = true, ?string $message` | Must begin with (one of) the given prefixes |

### 2.5 Comparison / size
| Rule | Parameters | Description |
|------|--------|-------------|
| [`Min`](../ValidatedDTO/Rules/Min.php) | `float $min, ?string $message` | Minimum value / length / number of elements / bytes of an uploaded file |
| [`Max`](../ValidatedDTO/Rules/Max.php) | `float $max, ?string $message` | Maximum value / length / number of elements / bytes of an uploaded file |
| [`Equals`](../ValidatedDTO/Rules/Equals.php) | `string $field, bool $strict = false, ?string $message` | Must be equal to the value of another field |
| [`IsGreaterThan`](../ValidatedDTO/Rules/IsGreaterThan.php) | `string $field, ?string $message` | Must be greater than another field |
| [`IsGreaterThanOrEqual`](../ValidatedDTO/Rules/IsGreaterThanOrEqual.php) | `string $field, ?string $message` | Must be greater than or equal to another field |
| [`IsBefore`](../ValidatedDTO/Rules/IsBefore.php) | `string $time, ?string $message, ?string $format = null` | Must be a date before another field or a date (`2024-12-31`, `now`); set `format` when the fields are not ISO dates, e.g. `d/m/Y` |
| [`IsBeforeOrEqual`](../ValidatedDTO/Rules/IsBeforeOrEqual.php) | `string $time, ?string $message, ?string $format = null` | Same as `IsBefore`, an equal date is also valid |
| [`IsPositive`](../ValidatedDTO/Rules/IsPositive.php) | `?string $message` | Must be a positive number |

### 2.6 Enum
| Rule | Parameters | Description |
|------|--------|-------------|
| [`IsEnum`](../ValidatedDTO/Rules/IsEnum.php) | `string $enum, array $only = [], array $except = [], bool $transform = false` | Must be a valid value of backed enum; automatically converted to enum if `transform: true` |

### 2.7 Database
| Rule | Parameters | Description |
|------|--------|-------------|
| [`IsUnique`](../ValidatedDTO/Rules/IsUnique.php) | `string $tableOrModel, ?string $field = null, ?string $where = null, ?string $connection = null, ?string $message` | Value does not exist in the table (unique) |
| [`Exists`](../ValidatedDTO/Rules/Exists.php) | `string $tableOrModel, string $field = 'id', ?string $where = null, ?string $connection = null, ?string $message` | The value must exist in table |

### 2.8 File
| Rule | Parameters | Description |
|------|--------|-------------|
| [`IsFile`](../ValidatedDTO/Rules/IsFile.php) | `?string $message` | Must be file upload |
| [`IsImage`](../ValidatedDTO/Rules/IsImage.php) | `?string $message` | Must be an image (jpeg/png/bmp/gif/svg/webp) |
| [`IsSize`](../ValidatedDTO/Rules/IsSize.php) | `string\|float $size, ?string $message` | Limit file size / string length / number of array elements |
| [`IsMimeType`](../ValidatedDTO/Rules/IsMimeType.php) | `array $allowMimeTypes, ?string $message` | MIME type must be in the allowed list; detected from the file content, the type sent by the client is ignored |
| [`IsExtension`](../ValidatedDTO/Rules/IsExtension.php) | `array $allowedExtensions, ?string $message` | The file extension must be in the allowed list |
| [`IsUploadedFile`](../ValidatedDTO/Rules/IsUploadedFile.php) | `?int $maxSize, ?int $minSize, array $allowedTypes, ?string $message` | The uploaded file is valid according to the constraints (size in bytes, MIME type detected from the content) |

### 2.9 Special
| Rule | Parameters | Description |
|------|--------|-------------|
| [`IsAccepted`](../ValidatedDTO/Rules/IsAccepted.php) | `?string $message` | Must be yes/on/1/true (used to agree to terms) |
| [`IsPassword`](../ValidatedDTO/Rules/IsPassword.php) | `array $rules` | Password strength (min, max, letters, numbers, mixedCase, symbols, uncompromised) |
| [`IsCustom`](../ValidatedDTO/Rules/IsCustom.php) | `string $method, string $message` | Validate customizations using static methods in DTO |
| [`IsDistinct`](../ValidatedDTO/Rules/IsDistinct.php) | `bool $strict = false, bool $ignoreCase = false, ?string $message` | Elements in the array cannot overlap |
| [`Bail`](../ValidatedDTO/Rules/Bail.php) | *(none)* | Stop validating this field as soon as you encounter the first error |
| [`Transform`](../ValidatedDTO/Rules/Transform.php) | `string $method` | Transform values ​​using static methods in DTO; can be repeated, runs in order |

---

## 3. For example

### 3.1 Required + data type

```php
class LoginDTO extends ValidatedDTO
{
    #[IsRequired]
    #[IsEmail]
    public $email;

    #[IsRequired]
    #[IsString]
    public $password;
}
```

### 3.2 Option + Enum + Date

```php
class CreateCustomerDTO extends ValidatedDTO
{
    #[IsRequired] #[IsString] public $full_name;
    #[IsRequired] #[IsEmail] public $email;
    #[IsRequired] #[IsString] public $phone;
    #[IsOptional] #[IsEnum(CustomerGender::class)] public $gender;
    #[IsOptional] #[IsDate('Y-m-d')] public $dob;
    #[IsOptional] #[IsInteger] public $country_id;
}
```

### 3.3 Check for duplicates in the database

```php
class StoreCustomerDTO extends ValidatedDTO
{
    #[IsRequired] #[IsString] public $full_name;
    #[IsRequired] #[IsEmail] #[IsUnique(Customer::class, 'email')] public $email;
    #[IsRequired] #[IsString] public $phone;
    #[IsOptional] #[IsString] #[IsUnique(Customer::class, 'id_number')] public $id_number;
}
```

### 3.4 Existence check

```php
class AssignCountryDTO extends ValidatedDTO
{
    #[IsRequired]
    #[Exists(Country::class, 'code')]
    public $country_code;
}
```

### 3.5 Regex

```php
class LoginDTO extends ValidatedDTO
{
    #[IsRequired] #[IsEmail] public $email;
    #[IsRequired]
    #[IsRegex("/^(?=.*[a-z])(?=.*[A-Z]).{8,}$/", "Password must be 8+ chars with upper and lower.")]
    public $password;
}
```

### 3.6 Validate customization

```php
class RegisterCustomerDTO extends ValidatedDTO
{
    #[IsRequired] #[IsEmail]
    #[IsCustom('checkEmailRegisted', 'The email has been registered.')]
    public $email;

    public static function checkEmailRegisted(mixed &$value): bool
    {
        return !App::service(CustomerServiceInterface::class)->checkExistEmail($value);
    }
}
```

### 3.7 Password strength

```php
class CompleteRegisterDTO extends ValidatedDTO
{
    #[IsRequired]
    #[IsPassword([
        'min' => ['min' => 8, 'message' => 'Min 8 characters.'],
        'max' => ['max' => 16, 'message' => 'Max 16 characters.'],
        'letters' => ['message' => 'Must contain a letter.'],
        'numbers' => ['message' => 'Must contain a number.'],
        'mixedCase' => ['message' => 'Must have upper and lower case.'],
        'symbols' => ['message' => 'Must contain a symbol.'],
    ])]
    public $password;

    #[IsRequired] #[Equals('password')] public $confirm_password;
}
```

### 3.8 Unique with custom where conditions (on update)

```php
class UpdateCustomerDTO extends ValidatedDTO
{
    #[IsOptional] #[IsString]
    #[IsUnique(tableOrModel: Customer::class, field: 'full_name', where: 'whereUniqueCustomer')]
    public $full_name;

    #[IsRequired] #[IsEmail]
    #[IsUnique(tableOrModel: Customer::class, field: 'email', where: 'whereEmail')]
    public $email;

    public static function whereUniqueCustomer($query, $value, $values): void
    {
        if (isset($values['id'])) $query->where('id', $values['id'], '!=');
    }

    public static function whereEmail($query, $value, $values): void
    {
        if (isset($values['email'])) $query->where('email', $values['email'], '!=');
    }
}
```

### 3.9 Nested DTOs (IsList + class DTO)

```php
class CountryDTO extends ValidatedDTO
{
    #[IsOptional]
    #[IsList(SyncCountry::class)]
    public $countries;
}

class SyncCountry extends ValidatedDTO
{
    #[IsRequired] #[IsString] public $name;
    #[IsRequired] #[IsString] public $slug;
    #[IsRequired] #[IsInteger] public $code;
    #[IsRequired] #[IsEnum(Language::class)] public $lang_id;
}
```

### 3.10 Nested DTOs (IsMap + class DTO)

```php
class OrderDTO extends ValidatedDTO
{
    #[IsRequired]
    #[IsMap(AddressDTO::class)]
    public $shipping_address;
}

class AddressDTO extends ValidatedDTO
{
    #[IsRequired] #[IsString] public $street;
    #[IsRequired] #[IsString] public $city;
    #[IsRequired] #[IsString] public $country;
}
```

### 3.11 IsList + rule for each element

```php
class TagDTO extends ValidatedDTO
{
    #[IsRequired]
    #[IsList(IsString::class)]  // each element must be a string
    public $tags;
}
```

### 3.12 Transform

```php
class ExampleDTO extends ValidatedDTO
{
    #[IsRequired]
    #[Transform('slugify')]
    public $title;

    public static function slugify(mixed $value): string
    {
        return strtolower(str_replace(' ', '-', $value));
    }
}
```

### 3.13 Bail (stop at first error)

```php
class RegisterDTO extends ValidatedDTO
{
    #[IsRequired] #[Bail] #[IsEmail] #[IsUnique(Customer::class, 'email')]
    public $email;
}
```

### 3.14 Automatic type conversion (Integer/Float/Date/Enum)

```php
class ProductDTO extends ValidatedDTO
{
    #[IsRequired] #[IsInteger(transform: true)] public $quantity;  // force yourself to int
    #[IsRequired] #[IsFloat(transform: true)]   public $price;     // force yourself to float
}

class EventDTO extends ValidatedDTO
{
    #[IsRequired] #[IsDate(format: 'Y-m-d', transform: true)] public $event_date;  // automatically converted to a Date object
}

class CustomerDTO extends ValidatedDTO
{
    #[IsRequired] #[IsEnum(CustomerType::class, transform: true)] public $type;  // automatically converted to enum
}
```

### 3.15 IsRequiredWhen

```php
class ContactDTO extends ValidatedDTO
{
    #[IsRequired] #[IsString] public $contact_method;
    #[IsRequiredWhen('contact_method', ['email'])] #[IsEmail] public $email;
    #[IsRequiredWhen('contact_method', ['phone'])] #[IsString] public $phone;
}
```

### 3.16 UUID + Phone

```php
class ResendRegistrationDTO extends ValidatedDTO
{
    #[IsRequired] #[IsString] #[IsUUID(IsUUID::V4)] public $token;
}

class UpdateProfile extends ValidatedDTO
{
    #[IsRequired] #[IsPhone('vn')] public $phone;
    #[IsRequired] #[IsPhone('vn')] public $zalo_phone;
}
```

### 3.17 Min/Max

```php
class ProductDTO extends ValidatedDTO
{
    #[IsRequired] #[IsString] #[Min(10)] #[Max(255)] public $name;
    #[IsRequired] #[Min(0)] #[Max(1000000)] public $price;
}
```

### 3.18 IsGreaterThan / IsGreaterThanOrEqual

```php
class DateRangeDTO extends ValidatedDTO
{
    #[IsRequired] #[IsInteger] public $start_date;
    #[IsRequired] #[IsInteger] #[IsGreaterThan('start_date')] public $end_date;
    #[IsRequired] #[IsInteger] #[IsGreaterThanOrEqual('start_date')] public $min_guests;
}
```

### 3.19 IsDistinct + IsAccepted

```php
class SelectionDTO extends ValidatedDTO
{
    #[IsRequired] #[IsList] #[IsDistinct(strict: true)] public $selected_ids;
}

class TermsDTO extends ValidatedDTO
{
    #[IsRequired] #[IsAccepted] public $agree_terms;
}
```

---

## 4. Used in Controllers

The most commonly used way is to declare the DTO as a parameter of the method. The framework automatically validates and automatically returns errors if the data is wrong:

```php
#[Post(uri: '/')]
public function store(StoreCustomerDTO $dto): JsonResponse
{
    return Response::json(['data' => $dto->toArray()], 201);
}
```

Errors of nested DTOs use the full path of the field as the key:

```json
{
    "errors": {
        "name": ["The name is required"],
        "address.street": ["The street is required"],
        "items.1.label": ["The label is required"]
    }
}
```

If you want to handle validation errors yourself, create a DTO manually:

```php
class CustomerController extends Controller
{
    public function store(Request $request): Response
    {
        try {
            $dto = new StoreCustomerDTO($request->all(), validate: true);
            // or: $dto = StoreCustomerDTO::fromArray($request->all(), validate: true);

            $data = $dto->toArray();
            $subset = $dto->only(['name', 'email']);
            $without = $dto->except(['password']);

            return Response::json(['data' => $data]);
        } catch (ValidationException $e) {
            return Response::json([
                'message' => $e->getMessage(),
                'errors' => $e->getErrors()
            ], $e->getStatusCode());
        }
    }
}
```

---

## 5. BaseDTO (no validation)

To transfer data internally without validation, use [`BaseDTO`](../BaseDTO/BaseDTO.php):

```php
class InvoiceDTO extends BaseDTO
{
    public int $booking_id;
    public InvoiceStatusEnum $status;
    public float $total_amount;
    public Date $accounting_date;
}
```

Methods: [`toArray()`](../BaseDTO/BaseDTO.php#L55), [`toJson()`](../BaseDTO/BaseDTO.php#L65), [`only()`](../BaseDTO/BaseDTO.php#L25), [`except()`](../BaseDTO/BaseDTO.php#L30), [`fromArray()`](../BaseDTO/BaseDTO.php#L35), [`fromJson()`](../BaseDTO/BaseDTO.php#L40), [`all()`](../BaseDTO/BaseDTO.php#L50), [`toModel()`](../BaseDTO/BaseDTO.php#L70). Implement `IteratorAggregate`, `Arrayable`, `JsonSerializable`.

---

## 6. Quick lookup

| Group | Rule |
|----------|-------|
| **Required / optional** | [`IsRequired`](../ValidatedDTO/Rules/IsRequired.php), [`IsOptional`](../ValidatedDTO/Rules/IsOptional.php), [`IsRequiredWhen`](../ValidatedDTO/Rules/IsRequiredWhen.php), [`IsNotEmpty`](../ValidatedDTO/Rules/IsNotEmpty.php) |
| **Data type** | [`IsString`](../ValidatedDTO/Rules/IsString.php), [`IsInteger`](../ValidatedDTO/Rules/IsInteger.php), [`IsFloat`](../ValidatedDTO/Rules/IsFloat.php), [`IsBoolean`](../ValidatedDTO/Rules/IsBoolean.php), [`IsNumeric`](../ValidatedDTO/Rules/IsNumeric.php), [`IsList`](../ValidatedDTO/Rules/IsList.php), [`IsMap`](../ValidatedDTO/Rules/IsMap.php) |
| **Format** | [`IsEmail`](../ValidatedDTO/Rules/IsEmail.php), [`IsDate`](../ValidatedDTO/Rules/IsDate.php), [`IsDateString`](../ValidatedDTO/Rules/IsDateString.php), [`IsRegex`](../ValidatedDTO/Rules/IsRegex.php), [`IsNotRegex`](../ValidatedDTO/Rules/IsNotRegex.php), [`IsUrl`](../ValidatedDTO/Rules/IsUrl.php), [`IsUUID`](../ValidatedDTO/Rules/IsUUID.php), [`IsPhone`](../ValidatedDTO/Rules/IsPhone.php), [`IsJson`](../ValidatedDTO/Rules/IsJson.php), [`IsIP`](../ValidatedDTO/Rules/IsIP.php), [`IsIPv4`](../ValidatedDTO/Rules/IsIPv4.php), [`IsIPv6`](../ValidatedDTO/Rules/IsIPv6.php), [`IsMacAddress`](../ValidatedDTO/Rules/IsMacAddress.php), [`IsLatitude`](../ValidatedDTO/Rules/IsLatitude.php), [`IsLongitude`](../ValidatedDTO/Rules/IsLongitude.php), [`IsLatLong`](../ValidatedDTO/Rules/IsLatLong.php), [`IsHexadecimal`](../ValidatedDTO/Rules/IsHexadecimal.php), [`IsBase64`](../ValidatedDTO/Rules/IsBase64.php), [`IsCSSColor`](../ValidatedDTO/Rules/IsCSSColor.php) |
| **String** | [`IsAlpha`](../ValidatedDTO/Rules/IsAlpha.php), [`IsAlphaDash`](../ValidatedDTO/Rules/IsAlphaDash.php), [`IsAlphaNum`](../ValidatedDTO/Rules/IsAlphaNum.php), [`IsAlphaSpaces`](../ValidatedDTO/Rules/IsAlphaSpaces.php), [`IsLowercase`](../ValidatedDTO/Rules/IsLowercase.php), [`IsUppercase`](../ValidatedDTO/Rules/IsUppercase.php), [`IsStartsWith`](../ValidatedDTO/Rules/IsStartsWith.php) |
| **Compare** | [`Min`](../ValidatedDTO/Rules/Min.php), [`Max`](../ValidatedDTO/Rules/Max.php), [`Equals`](../ValidatedDTO/Rules/Equals.php), [`IsGreaterThan`](../ValidatedDTO/Rules/IsGreaterThan.php), [`IsGreaterThanOrEqual`](../ValidatedDTO/Rules/IsGreaterThanOrEqual.php), [`IsPositive`](../ValidatedDTO/Rules/IsPositive.php) |
| **Enum** | [`IsEnum`](../ValidatedDTO/Rules/IsEnum.php) |
| **Database** | [`IsUnique`](../ValidatedDTO/Rules/IsUnique.php), [`Exists`](../ValidatedDTO/Rules/Exists.php) |
| **File** | [`IsFile`](../ValidatedDTO/Rules/IsFile.php), [`IsImage`](../ValidatedDTO/Rules/IsImage.php), [`IsSize`](../ValidatedDTO/Rules/IsSize.php), [`IsMimeType`](../ValidatedDTO/Rules/IsMimeType.php), [`IsExtension`](../ValidatedDTO/Rules/IsExtension.php), [`IsUploadedFile`](../ValidatedDTO/Rules/IsUploadedFile.php) |
| **Special** | [`IsAccepted`](../ValidatedDTO/Rules/IsAccepted.php), [`IsPassword`](../ValidatedDTO/Rules/IsPassword.php), [`IsCustom`](../ValidatedDTO/Rules/IsCustom.php), [`IsDistinct`](../ValidatedDTO/Rules/IsDistinct.php), [`Bail`](../ValidatedDTO/Rules/Bail.php), [`Transform`](../ValidatedDTO/Rules/Transform.php) |
