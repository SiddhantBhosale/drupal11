# Custom REST Resource

A Drupal 11 module that provides custom REST resources for exposing content data.

## Features

- REST API endpoint for Test content type
- Single item endpoint: `/api/test/{id}`
- Collection endpoint: `/api/test`
- Proper cache handling
- Access control integration
- Drupal 11 coding standards compliant

## Installation

1. Place this module in `web/modules/custom/custom_rest_resource`
2. Enable the module: `drush en custom_rest_resource -y`
3. Clear cache: `drush cr`

## API Endpoints

### Get Single Test Content
```
GET /api/test/{id}
```

**Response:**
```json
{
  "id": 1,
  "title": "Test Content Title",
  "created": 1699401600,
  "changed": 1699401600,
  "author": {
    "id": 1,
    "name": "admin"
  },
  "published": true,
  "body": {
    "value": "<p>Body content</p>",
    "summary": "Summary text",
    "format": "basic_html"
  }
}
```

### Get All Test Content (Collection)
```
GET /api/test
```

**Response:**
```json
{
  "data": [
    {
      "id": 1,
      "title": "Test Content 1",
      ...
    },
    {
      "id": 2,
      "title": "Test Content 2",
      ...
    }
  ],
  "count": 2
}
```

## Configuration

The resource automatically handles:
- Authentication (if configured)
- Access control (respects node permissions)
- Caching (cache tags and contexts)
- Response formats (JSON, XML, HAL)

## Customization

To add more fields from your Test content type, edit:
`src/Plugin/rest/resource/TestContentResource.php`

In the `buildNodeData()` method, add your custom fields:

```php
if ($node->hasField('field_your_field') && !$node->get('field_your_field')->isEmpty()) {
  $data['your_field'] = $node->get('field_your_field')->value;
}
```

## Requirements

- Drupal 10 or 11
- REST module enabled
- Serialization module enabled
- Test content type must exist

## License

GPL-2.0+
