<?php

namespace Pinelabs\PinePGGateway\Model;

use Magento\Sales\Api\Data\TransactionInterface;
use Magento\Framework\Session\Config;
use Magento\Sales\Api\OrderRepositoryInterface;
use Magento\Bundle\Model\Product\Type as BundleProductType;
use Pinelabs\PinePGGateway\Logger\Logger;
use Magento\Store\Model\StoreManagerInterface;

/**
 * Pay In Store payment method model
 */
class PinePGPaymentMethod extends \Magento\Payment\Model\Method\AbstractMethod
{

    /**
     * Payment code
     *
     * @var string
     */
	const PAYMENT_PINE_PG_CODE = 'pinepgpaymentmethod';
    protected $_code = self::PAYMENT_PINE_PG_CODE;
    protected $_isOffline = true;
	private $checkoutSession;
	protected  $logger;
	protected  $pineLogger;
	private $orderRepository;
    private $storeManager;

    /**
     * 
     * @param \Magento\Framework\Model\Context $context
     * @param \Magento\Framework\Registry $registry
     * @param \Magento\Framework\Api\ExtensionAttributesFactory $extensionFactory
     * @param \Magento\Framework\Api\AttributeValueFactory $customAttributeFactory
     * @param \Magento\Payment\Helper\Data $paymentData
     * @param \Magento\Framework\App\Config\ScopeConfigInterface $scopeConfig
     * @param \Magento\Payment\Model\Method\Logger $logger
     * @param \Magento\Framework\UrlInterface $urlBuilder
     * @param \Magento\Framework\Model\ResourceModel\AbstractResource $resource
     * @param \Magento\Framework\Data\Collection\AbstractDb $resourceCollection
     * @param array $data
     */
    public function __construct(
        \Magento\Framework\Model\Context $context,
        \Magento\Framework\Registry $registry,
        \Magento\Framework\Api\ExtensionAttributesFactory $extensionFactory,
        \Magento\Framework\Api\AttributeValueFactory $customAttributeFactory,
        \Magento\Payment\Helper\Data $paymentData,
        \Magento\Framework\App\Config\ScopeConfigInterface $scopeConfig,
        \Pinelabs\PinePGGateway\Helper\PinePG $helper,
        \Magento\Framework\HTTP\ZendClientFactory $httpClientFactory,
        \Magento\Checkout\Model\Session $checkoutSession,
        \Magento\Checkout\Model\Cart $cart,
		\Magento\Directory\Model\Country $countryHelper,
		OrderRepositoryInterface $orderRepository,
		 Logger $pineLogger,
		\Magento\Payment\Model\Method\Logger $paymentLogger,
        StoreManagerInterface $storeManager,

		
    ) {
		$this->pineLogger  = $pineLogger;
        $this->helper = $helper;
        $this->httpClientFactory = $httpClientFactory;
        $this->checkoutSession = $checkoutSession;
        $this->cart = $cart;
		$this->orderRepository = $orderRepository;
		$this->_countryHelper = $countryHelper;
        $this->storeManager = $storeManager;

        parent::__construct(
            $context,
            $registry,
            $extensionFactory,
            $customAttributeFactory,
            $paymentData,
            $scopeConfig,
			$paymentLogger
        );

    }
	
	public function getRedirectUrl() {
        return $this->helper->getUrl($this->getConfigData('redirect_url'));
    }

    public function getReturnUrl() {
        return $this->helper->getUrl($this->getConfigData('return_url'));
    }

    public function getCancelUrl() {
        return $this->helper->getUrl($this->getConfigData('cancel_url'));
    }

    /**
     * Return url according to environment
     * @return string
     */
    public function getCgiUrl() {
        $env = $this->getConfigData('PayEnvironment');
        if ($env === 'LIVE') {
            return $this->getConfigData('production_url');
        }
        return $this->getConfigData('sandbox_url');
    }
	  public function Hex2String($hex){
            $string='';
            for ($i=0; $i < strlen($hex)-1; $i+=2){
                $string .= chr(hexdec($hex[$i].$hex[$i+1]));
            }
            return $string;
        }
		

	 
	  //validate response

    /**
     * Return order item data used to build PinePG purchase details.
     *
     * Bundle parent SKUs can be generated as "parent-child" by Magento. PinePG
     * needs the actual child SKU so that SKU-level bank offers are applied.
     *
     * @param \Magento\Sales\Model\Order $order
     * @return array
     */
    protected function getPurchaseItems($order)
    {
        $purchaseItems = [];

        foreach ($order->getAllVisibleItems() as $item) {
            $qty = (int) $item->getQtyOrdered();
            if ($qty <= 0) {
                continue;
            }

            $productType = strtolower((string) $item->getProductType());
            $bundleProductTypes = [
                BundleProductType::TYPE_CODE,
                'fixedbundle',
                'tightbundle',
                'custombundle',
            ];
            $children = in_array($productType, $bundleProductTypes, true)
                ? $item->getChildrenItems()
                : [];

            $this->pineLogger->info('PinePG order item inspected', [
                'item_id' => $item->getItemId(),
                'parent_item_id' => $item->getParentItemId(),
                'product_type' => $productType,
                'sku' => $item->getSku(),
                'qty_ordered' => $qty,
                'bundle_type_supported' => in_array($productType, $bundleProductTypes, true),
                'child_item_count' => count($children),
            ]);

            if (empty($children)) {
                if (in_array($productType, $bundleProductTypes, true)) {
                    $this->pineLogger->warning('PinePG bundle item has no child order items; parent SKU will be used', [
                        'item_id' => $item->getItemId(),
                        'product_type' => $productType,
                        'sku' => $item->getSku(),
                    ]);
                }

                $purchaseItems[] = [
                    'item_id' => $item->getItemId(),
                    'name' => $item->getName(),
                    'product_type' => $productType,
                    'sku' => $item->getSku(),
                    'qty' => $qty,
                    'price_incl_tax' => (float) $item->getBasePriceInclTax(),
                    'discount_amount' => abs((float) $item->getBaseDiscountAmount()),
                ];
                continue;
            }

            $parentTotal = (float) $item->getBasePriceInclTax() * $qty;
            $parentDiscount = abs((float) $item->getBaseDiscountAmount());
            $childRows = [];
            $childTotal = 0.0;

            foreach ($children as $child) {
                $childQty = (int) $child->getQtyOrdered();
                if ($childQty <= 0) {
                    continue;
                }

                $rowTotal = (float) $child->getBasePriceInclTax() * $childQty;
                $this->pineLogger->info('PinePG bundle child order item found', [
                    'parent_item_id' => $item->getItemId(),
                    'parent_sku' => $item->getSku(),
                    'child_item_id' => $child->getItemId(),
                    'child_parent_item_id' => $child->getParentItemId(),
                    'child_product_type' => $child->getProductType(),
                    'child_sku' => $child->getSku(),
                    'child_qty_ordered' => $childQty,
                    'child_base_unit_price_incl_tax' => (float) $child->getBasePriceInclTax(),
                    'child_base_row_total_incl_tax' => $rowTotal,
                ]);
                $childRows[] = [
                    'item' => $child,
                    'qty' => $childQty,
                    'row_total' => $rowTotal,
                ];
                $childTotal += $rowTotal;
            }

            if (empty($childRows)) {
                $purchaseItems[] = [
                    'item_id' => $item->getItemId(),
                    'name' => $item->getName(),
                    'product_type' => $productType,
                    'sku' => $item->getSku(),
                    'qty' => $qty,
                    'price_incl_tax' => (float) $item->getBasePriceInclTax(),
                    'discount_amount' => $parentDiscount,
                ];
                continue;
            }

            $totalWeight = $childTotal > 0
                ? $childTotal
                : array_sum(array_column($childRows, 'qty'));

            foreach ($childRows as $childRow) {
                $child = $childRow['item'];
                $weight = $childTotal > 0 ? $childRow['row_total'] : $childRow['qty'];
                $ratio = $totalWeight > 0 ? $weight / $totalWeight : 0;
                $allocatedTotal = $parentTotal * $ratio;

                $purchaseItems[] = [
                    'item_id' => $child->getItemId(),
                    'name' => $child->getName(),
                    'product_type' => $child->getProductType(),
                    'sku' => $child->getSku(),
                    'qty' => $childRow['qty'],
                    'price_incl_tax' => $allocatedTotal / $childRow['qty'],
                    'discount_amount' => $parentDiscount * $ratio,
                ];
            }
        }

        return $purchaseItems;
    }

	public function callOrderApi($order)
{
    $this->pineLogger->info(__LINE__ . ' | ' . __FUNCTION__ . ' Complete Order Data: ' . json_encode($order->getData(), JSON_PRETTY_PRINT));
    $storeId=$order->getStoreId();

    $env = $this->getConfigData('PayEnvironment', $storeId);
    $url = ($env === 'LIVE')
        ? 'https://api.pluralpay.in/api/checkout/v1/orders'
        : 'https://pluraluat.v2.pinepg.in/api/checkout/v1/orders';

    $callback_url = $this->getCallbackUrl($storeId);
    $telephone = $order->getBillingAddress()->getTelephone();
    $onlyNumbers = preg_replace('/\D/', '', $telephone) ?: '9999999999';

    $billingAddress = $order->getBillingAddress();
    $shippingAddress = $order->getShippingAddress();
    $billingAddressData = $billingAddress ?: $shippingAddress;

    $formatAddress = function ($address) {
        return [
            'address1' => substr($address->getStreetLine(1), 0, 99),
            'pincode'  => $address->getPostcode(),
            'city'     => $address->getCity(),
            'state'    => $address->getRegion(),
            'country'  => $address->getCountryId()
        ];
    };

    $billingData = $formatAddress($billingAddressData);
    $shippingData = $formatAddress($shippingAddress);

    $grandTotal = intval(round(floatval($order->getBaseGrandTotal()) * 100));
    $shippingAmount = intval(round(floatval($order->getBaseShippingInclTax()) * 100));
    $totalDiscountAmount = abs(intval(round(floatval($order->getBaseDiscountAmount()) * 100)));

    $products = [];
    $totalProductValue = 0;

    // Calculate total price incl. tax for all items (for proportional discount)
    $couponDiscount = abs(floatval($order->getBaseDiscountAmount()));
    $totalItemTaxIncl = 0.0;
    $purchaseItems = $this->getPurchaseItems($order);

    foreach ($purchaseItems as $item) {
        $qty = $item['qty'];
        $priceInclTax = $item['price_incl_tax'];
        $totalItemTaxIncl += ($priceInclTax * $qty);
    }

    foreach ($purchaseItems as $item) {
        $qty = $item['qty'];
        if ($qty <= 0) continue;

        $priceInclTax = $item['price_incl_tax'];
        $itemDiscount = $item['discount_amount'];
        $sku = $item['sku'] ?: 'ITEM_' . $item['item_id'] . '_' . rand(10000, 99999);

        $itemTotal = $priceInclTax * $qty;

        $cartDiscountShare = $totalItemTaxIncl > 0
            ? ($itemTotal / $totalItemTaxIncl) * $couponDiscount
            : 0;

        $totalDiscount = $itemDiscount + $cartDiscountShare;
        $finalItemPrice = ($itemTotal - $totalDiscount) / $qty;
        $finalItemPrice = max(0, $finalItemPrice);

        $finalItemPricePaise = intval(round($finalItemPrice * 100));

        if ($finalItemPricePaise <= 0) {
            $this->pineLogger->info("Skipping product with 0 price after discount: {$item['name']} (SKU: $sku)");
            continue;
        }

        $this->pineLogger->info("Item: {$item['name']}, ProductType: {$item['product_type']}, SKU: $sku, PriceInclTax: $priceInclTax, Qty: $qty, ItemDiscount: $itemDiscount, CartDiscountShare: $cartDiscountShare, FinalPrice: $finalItemPricePaise");

        for ($i = 0; $i < $qty; $i++) {
            $products[] = [
                'product_code' => $sku,
                'product_amount' => [
                    'value' => $finalItemPricePaise,
                    'currency' => 'INR',
                ],
            ];
            $totalProductValue += $finalItemPricePaise;
        }
    }

    // Add shipping as a product
    if ($shippingAmount > 0) {
        $products[] = [
            'product_code' => 'shipping_charge',
            'product_amount' => [
                'value' => $shippingAmount,
                'currency' => 'INR',
            ],
        ];
        $this->pineLogger->info("Shipping added: ₹" . ($shippingAmount / 100));
        $totalProductValue += $shippingAmount;
    }

    // Rounding adjustment if needed
    $roundingAdjustment = $grandTotal - $totalProductValue;
    if ($roundingAdjustment > 0) {
        $products[] = [
            'product_code' => 'rounding_adjustment',
            'product_amount' => [
                'value' => $roundingAdjustment,
                'currency' => 'INR',
            ],
        ];
        $this->pineLogger->info("Adding rounding adjustment: ₹" . ($roundingAdjustment / 100));
        $totalProductValue += $roundingAdjustment;
    }

    // Final validation
    if (abs($grandTotal - $totalProductValue) > 1) {
        $this->pineLogger->error("Amount mismatch! GrandTotal: $grandTotal, Calculated: $totalProductValue");
        throw new \Exception("Amount calculation error - totals don't match");
    }

    // Final Payload
    $payload = [
        'merchant_order_reference' => $order->getIncrementId(),
        'order_amount' => [
            'value' => $grandTotal,
            'currency' => 'INR',
        ],
        'callback_url' => $callback_url,
        'pre_auth' => false,
        'integration_mode' => "REDIRECT",
        "plugin_data" => [
            "plugin_type" => "Magento",
            "plugin_version" => "V3"
        ],
        'purchase_details' => [
            'customer' => [
                'email_id' => $billingAddressData->getEmail(),
                'first_name' => $billingAddressData->getFirstname(),
                'last_name' => $billingAddressData->getLastname(),
                'mobile_number' => $onlyNumbers,
                'billing_address' => $billingData,
                'shipping_address' => $shippingData,
            ],
            'products' => $products,
        ],
    ];

    $payloadJson = json_encode($payload, JSON_PRETTY_PRINT);
    $this->pineLogger->info(__LINE__ . ' | ' . __FUNCTION__ . ' Request Payload: ' . $payloadJson);

    // Make API call
    $headers = [
        'Content-Type: application/json',
        'Merchant-ID: ' . $this->getConfigData("MerchantId", $storeId),
        'Authorization: Bearer ' . $this->getAccessToken($storeId),
    ];

    $curl = curl_init();
    curl_setopt($curl, CURLOPT_SSL_VERIFYPEER, true);
    curl_setopt_array($curl, [
        CURLOPT_URL => $url,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER => $headers,
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => $payloadJson,
    ]);

    try {
        $response = curl_exec($curl);
        if ($response === false) {
            $this->pineLogger->info(__LINE__ . ' | ' . __FUNCTION__ . ' API call failed: ' . curl_error($curl));
            throw new \Exception('cURL Error: ' . curl_error($curl));
        }

        $response = json_decode($response, true);
        if (isset($response['redirect_url']) && $response['response_code'] === 200) {
            $order->setData('plural_order_id', $response['order_id']);
            $this->orderRepository->save($order);
            return $response['redirect_url'];
        } else {
            $this->pineLogger->info(__LINE__ . ' | ' . __FUNCTION__ . ' API failure: ' . json_encode($response));
            throw new \Exception($response['error_message'] ?? ($response['response_message'] ?? 'Unknown error'));
        }
    } catch (\Exception $e) {
        throw new \Exception('API Request Error: ' . $e->getMessage());
    } finally {
        curl_close($curl);
    }
}



	  



	 public function getCallbackUrl($storeId = null) {
    try {
        // Use default store if $storeId not provided
        if (!$storeId) {
            $store = $this->storeManager->getDefaultStoreView();
        } else {
            // Try to get the store; fallback to default if invalid
            try {
                $store = $this->storeManager->getStore($storeId);
            } catch (\Magento\Framework\Exception\NoSuchEntityException $e) {
                $store = $this->storeManager->getDefaultStoreView();
            }
        }

        // Get base URL for the store (includes store code if enabled)
        $baseUrl = $store->getBaseUrl(\Magento\Framework\UrlInterface::URL_TYPE_LINK);

        // Return full callback URL
        return rtrim($baseUrl, '/') . '/pinepg/standard/response';

    } catch (\Exception $e) {
        // If something really fails, return the default store's URL
        $store = $this->storeManager->getDefaultStoreView();
        $baseUrl = $store->getBaseUrl(\Magento\Framework\UrlInterface::URL_TYPE_LINK);
        return rtrim($baseUrl, '/') . '/pinepg/standard/response';
    }
}






	public function callEnquiryApi($orderId, $storeId = null) {
 
		

		$authorization = $this->getAccessToken($storeId);
        $env = $this->getConfigData('PayEnvironment', $storeId);
	
		// Define the URL based on the environment
		$url = ($env === 'LIVE') 
			? "https://api.pluralpay.in/api/pay/v1/orders/$orderId"
			: "https://pluraluat.v2.pinepg.in/api/pay/v1/orders/$orderId";
	
		// Set the request headers
		$headers = [
			"Authorization: Bearer " . trim($authorization),
			"Content-Type: application/json"
		];
	
		// Initialize cURL
		$curl = curl_init();
		curl_setopt_array($curl, [
			CURLOPT_URL => $url,
			CURLOPT_RETURNTRANSFER => true, // Return response as a string
			CURLOPT_HTTPHEADER => $headers, // Set the headers
			CURLOPT_SSL_VERIFYPEER => false // Ignore SSL certificate verification (if needed)
		]);
	
		try {
			// Execute the request and capture the response
			$response = curl_exec($curl);
	
			if ($response === false) {
				$this->pineLogger->info(__LINE__ . ' | '.__FUNCTION__.' Enquiry API Response for V3: '.  curl_error($curl));
				throw new \Exception('cURL Error: ' . curl_error($curl));
			}

			$this->pineLogger->info(__LINE__ . ' | '.__FUNCTION__.' Enquiry API Response for V3: '. $response);
	
			// Decode the JSON response
			$response = json_decode($response, true);
	
			if (isset($response)) {
				return $response; // Return the API response
			} else {
				throw new \Exception('Invalid response from API');
			}
		} catch (\Exception $e) {
			throw new \Exception('Error during API call: ' . $e->getMessage());
		} finally {
			curl_close($curl); // Close the cURL session
		}
	}
	  
	  public function getAccessToken($storeId = null)
	  {
		  

		  $env = $this->getConfigData('PayEnvironment', $storeId);
        if ($env === 'LIVE') {
            $url = 'https://api.pluralpay.in/api/auth/v1/token';
        }else{
			$url = 'https://pluraluat.v2.pinepg.in/api/auth/v1/token';
		}

		  $body = json_encode([
			  'client_id' => $this->getConfigData("MerchantAccessCode",$storeId),
			  'client_secret' => $this->getConfigData("MerchantSecretKey",$storeId),
			  'grant_type' => 'client_credentials',
		  ]);
	  
		  $headers = [
			  'Content-Type: application/json',
		  ];
	  
		  // Initialize cURL
		  $curl = curl_init();
		  curl_setopt($curl, CURLOPT_SSL_VERIFYPEER, true);
		  curl_setopt_array($curl, [
			  CURLOPT_URL => $url,
			  CURLOPT_RETURNTRANSFER => true, // Return response as string
			  CURLOPT_HTTPHEADER => $headers, // Set the headers
			  CURLOPT_POST => true, // HTTP POST method
			  CURLOPT_POSTFIELDS => $body, // Set the POST data
		  ]);
	  
		  try {
			  // Execute the request and capture the response
			  $response = curl_exec($curl);
	  
			  if ($response === false) {
				  throw new \Exception('cURL Error: ' . curl_error($curl));
			  }
	  
			  $response = json_decode($response, true);
	  
			  if (isset($response['access_token'])) {
				  return $response['access_token'];
			  } else {
				  throw new \Exception('Failed to retrieve access token');
			  }
		  } catch (\Exception $e) {
			  throw new \Exception('Error during token retrieval: ' . $e->getMessage());
		  } finally {
			  curl_close($curl); // Close the cURL session
		  }
	  }

	


    public function postProcessing(\Magento\Sales\Model\Order $order, \Magento\Framework\DataObject $payment, $response) { 

		
 
		$payment->setTransactionId($response['order_id']);
        
		$dateTime=date('Y-m-d H:i:s');
		
				
        $payment->addTransaction("order");
        $payment->setIsTransactionClosed(0); 
        $payment->place();
        $order->setStatus('processing');
		// Add a comment to the order
		$order->addStatusHistoryComment('Payment successfull for order <b>Pinelabs Payment Id: </b>'.$response['order_id']. ', <b>Txn Status:</b> '. $response['status']);
        $order->save();
		$this->pineLogger->info(__LINE__ . ' | '.__FUNCTION__.' Save the order after successful response from Pine PG for order id:'.$response['order_id'].'and Pine PG Txn ID:'.$response['order_id'] );
    }

	private function checkCartType($product_info_data,$params,$order)
	{

		if($params['ppc_Carttype'] == 'MultiCart'){

			if($product_info_data){ 

				if($order->getDiscountAmount()){
					$discount_val = abs($order->getDiscountAmount());
					$productTotalAmt_beforeDiscount = $params['ppc_Amount'] + ($discount_val*100);

					$product_info_data = $this->calculation_on_items($product_info_data,$productTotalAmt_beforeDiscount,($discount_val*100));	
				}

				$ppc_MultiCartProductDetails = base64_encode(json_encode($product_info_data));
			
				$params['ppc_MultiCartProductDetails'] = base64_encode(json_encode($product_info_data));
			}
			else 
			{
				$params['ppc_MultiCartProductDetails'] = '';
				unset($params['ppc_MultiCartProductDetails']);
			}

		}
		unset($params['ppc_Carttype']);
		return $params;		
	}

	private function calculation_on_items($items,$total_amt,$discount){ 

		

		$this->pineLogger->info('PineItems - '.json_encode($items).' Ordertotal-amount-before-discount - '.$total_amt. ' Discount - '. $discount);

		foreach($items as $key => $value){
				$single_item_percentage = ($items[$key]->product_amount/$total_amt) * $discount;
				$get_amt = $items[$key]->product_amount - $single_item_percentage;
				$items[$key]->product_amount = $get_amt;
			}
		return $items;
	}
}
